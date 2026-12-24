<?php

use App\Actions\Banking\RecordStatementLine;
use App\Actions\Banking\SaveTransfer;
use App\Actions\Banking\SplitStatementLine;
use App\Actions\Purchasing\FulfillPurchaseOrder;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SavePurchaseOrder;
use App\Actions\Sales\ConvertEstimateToInvoice;
use App\Actions\Sales\ConvertEstimateToSalesOrder;
use App\Actions\Sales\CreateInvoiceFromTimeEntries;
use App\Actions\Sales\FulfillSalesOrder;
use App\Actions\Sales\SaveEstimate;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Actions\Sales\SaveSalesOrder;
use App\Actions\Tax\SaveTaxReturnPayment;
use App\Enums\AccountSubtype;
use App\Enums\BankStatementImportStatus;
use App\Enums\EstimateStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\StatementLineMatchStatus;
use App\Enums\TaxReturnStatus;
use App\Enums\TimeEntryStatus;
use App\Exceptions\Posting\AlreadyPostedException;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Asset;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\ItemCategory;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\RecurringDocument;
use App\Models\RecurringJournalEntry;
use App\Models\SalesOrder;
use App\Models\SalesReceipt;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\TaxReturnPayment;
use App\Models\TimeEntry;
use App\Models\Transfer;
use App\Models\VendorCredit;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\BillPoster;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\EntryNumberGenerator;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\TransferPoster;
use App\Support\Database\OrganizationTurn;
use App\Support\Storage\StorageDisks;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\ShowsLocks;

/*
 * Saves of one organization take turns (OrganizationTurn). Two connections
 * can't race on SQLite, so these pin what the race depends on: that every
 * outermost transaction begins with the lock, what stands aside from it, and
 * what becomes of a save that waited while somebody else used its number or did
 * the same thing to the same record. The race itself was run on MySQL.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);
    actAsCompanyOwner($this->company);

    $account = fn (AccountSubtype $subtype): int => (int) Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail()->id;
    $this->income = $account(AccountSubtype::Income);
    $this->expense = $account(AccountSubtype::Expense);
    $this->bank = $account(AccountSubtype::Bank);
    $this->uf = $account(AccountSubtype::UndepositedFunds);
    $this->savings = (int) tap(Account::query()->findOrFail($this->bank)->replicate()->forceFill(['code' => '1099', 'name' => 'Savings']))->save()->id;
    $this->customer = (int) Contact::create(['display_name' => 'Acme', 'is_customer' => true])->id;
    $this->vendor = (int) Contact::create(['display_name' => 'Supply Co', 'is_vendor' => true])->id;

    $line = fn (int $account): array => [['description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $account]];
    $this->draftInvoice = fn (array $data = []): Invoice => app(SaveInvoice::class)->handle($data + ['contact_id' => $this->customer, 'invoice_date' => '2026-05-20', 'lines' => $line($this->income)]);
    $this->draftBill = fn (array $data = []): Bill => app(SaveBill::class)->handle($data + ['contact_id' => $this->vendor, 'bill_date' => '2026-05-20', 'lines' => $line($this->expense)]);
    $this->draftPayment = fn (array $data = []): CustomerReceipt => app(SaveReceipt::class)->handle($data + ['contact_id' => $this->customer, 'receipt_date' => '2026-05-20', 'deposit_to_account_id' => $this->uf, 'amount_cents' => 5000, 'applications' => []]);
    $this->draftTransfer = fn (): Transfer => app(SaveTransfer::class)->handle(['from_account_id' => $this->bank, 'to_account_id' => $this->savings, 'transfer_date' => '2026-05-20', 'from_amount_cents' => 5000, 'to_amount_cents' => 5000]);
    $this->estimate = fn (): Estimate => tap(app(SaveEstimate::class)->handle(['contact_id' => $this->customer, 'estimate_date' => '2026-05-20', 'lines' => $line($this->income)]), fn (Estimate $estimate) => $estimate->forceFill(['status' => EstimateStatus::Accepted])->save());
    $this->salesOrder = fn (): SalesOrder => tap(app(SaveSalesOrder::class)->handle(['contact_id' => $this->customer, 'order_date' => '2026-05-20', 'lines' => $line($this->income)]), fn (SalesOrder $order) => $order->forceFill(['status' => SalesOrderStatus::Open])->save());
    $this->purchaseOrder = fn (): PurchaseOrder => app(SavePurchaseOrder::class)->handle(['contact_id' => $this->vendor, 'po_date' => '2026-05-20', 'lines' => $line($this->expense)]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/** Every statement that takes a turn, and the organization it is for. */
function watchTurns(): ArrayObject
{
    ShowsLocks::inQueryLog();
    $turns = new ArrayObject;

    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($turns): void {
        if (preg_match('/^select .*from [`"]api_write_locks[`"].*for update/i', $query->sql) === 1) {
            $turns->append((int) $query->bindings[0]);
        }
    });

    return $turns;
}

/** Do something as somebody else would, at the moment the next save gets its turn: while it waited. */
function whileWaitingForATurn(Closure $other): void
{
    ShowsLocks::inQueryLog();
    $waited = false;

    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($other, &$waited): void {
        if (! $waited && preg_match('/^select .*from [`"]api_write_locks[`"].*for update/i', $query->sql) === 1) {
            $waited = true;
            $other();
        }
    });
}

// ---- The turn itself -------------------------------------------------------

it('begins every outermost transaction with the organization\'s lock, before anything else', function () {
    $statements = [];
    ShowsLocks::inQueryLog();
    $base = DB::transactionLevel();
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$statements, $base): void {
        if (DB::transactionLevel() > $base) {
            $statements[] = $query->sql;
        }
    });

    ($this->draftInvoice)();

    expect($statements[0])->toContain('api_write_locks')->toContain('for update')
        ->and(collect($statements)->filter(fn (string $sql): bool => str_contains($sql, 'api_write_locks')))->toHaveCount(1);
});

it('takes the turn of the current organization, once per save, and none when there is no organization', function () {
    $other = Company::factory()->create();
    $turns = watchTurns();

    DB::transaction(fn () => DB::transaction(fn () => Contact::query()->count()));
    app()->instance('current_company', $other);
    DB::transaction(fn () => Contact::query()->count());
    app()->forgetInstance('current_company');
    DB::transaction(fn () => Contact::withoutGlobalScopes()->count());

    expect($turns->getArrayCopy())->toBe([$this->company->id, $other->id])
        ->and(DB::table('api_write_locks')->pluck('company_id')->all())->toContain($this->company->id, $other->id);
});

it('leaves nothing open when what it checks on getting its turn refuses the save', function () {
    $level = DB::transactionLevel();
    OrganizationTurn::check(fn () => throw new RuntimeException('Not any more.'));

    expect(fn () => DB::transaction(fn () => Contact::create(['display_name' => 'Nobody'])))->toThrow(RuntimeException::class, 'Not any more.')
        ->and(DB::transactionLevel())->toBe($level)
        ->and(Contact::query()->where('display_name', 'Nobody')->exists())->toBeFalse();

    // Asked once: the next save is not held to it.
    DB::transaction(fn () => Contact::create(['display_name' => 'Somebody']));
    expect(Contact::query()->where('display_name', 'Somebody')->exists())->toBeTrue();
});

it('takes a turn for each draft the nightly jobs make, which no request has bound an organization for', function (string $command) {
    $schedule = ['frequency' => 'monthly', 'start_date' => '2026-05-20', 'day_of_month' => 20, 'end_type' => 'never', 'next_run_date' => '2026-05-20', 'is_active' => true, 'occurrences_generated' => 0];
    $journal = RecurringJournalEntry::create(['name' => 'Rent accrual'] + $schedule);
    foreach ([[$this->expense, 5000, 0], [$this->bank, 0, 5000]] as [$account, $debit, $credit]) {
        $journal->lines()->create(['company_id' => $this->company->id, 'account_id' => $account, 'debit_cents' => $debit, 'credit_cents' => $credit]);
    }
    RecurringDocument::create(['contact_id' => $this->customer, 'document_type' => 'invoice'] + $schedule)
        ->lines()->create(['company_id' => $this->company->id, 'account_id' => $this->income, 'description' => 'Plan', 'quantity' => '1', 'unit_price_cents' => 5000, 'line_order' => 0]);
    Asset::factory()->create(['in_service_date' => '2026-04-10', 'cost_cents' => 360000, 'salvage_value_cents' => 0, 'useful_life_months' => 36, 'auto_depreciate' => true, 'accumulated_depreciation_account_id' => $this->savings, 'depreciation_expense_account_id' => $this->expense]);

    $this->travelTo('2026-05-20 12:00:00');
    app()->forgetInstance('current_company');
    $turns = watchTurns();
    $before = JournalEntry::withoutGlobalScopes()->count() + Invoice::withoutGlobalScopes()->count();

    $this->artisan($command)->assertSuccessful();

    $made = JournalEntry::withoutGlobalScopes()->count() + Invoice::withoutGlobalScopes()->count() - $before;
    expect($made)->toBeGreaterThan(0)
        ->and($turns->getArrayCopy())->toBe(array_fill(0, $made, $this->company->id))
        ->and(app()->bound('current_company'))->toBeFalse();
})->with(['recurring:generate --sync', 'recurring:generate', 'depreciation:generate --sync', 'depreciation:generate']);

// ---- What stands aside -----------------------------------------------------

it('takes no turn for work that stands aside, and takes one again after it', function () {
    $page = Livewire::test('pages::settings.lists.item-categories', ['company' => $this->company])
        ->set('importFile', UploadedFile::fake()->createWithContent('categories.csv', "name,parent_name,is_active\nImported,,yes\n"));
    $turns = watchTurns();

    $page->call('runImport')->assertHasNoErrors();
    expect(ItemCategory::query()->where('name', 'Imported')->exists())->toBeTrue();

    // Also when the work fails.
    expect(fn () => OrganizationTurn::aside(fn () => DB::transaction(fn () => throw new RuntimeException('Broken.'))))->toThrow(RuntimeException::class, 'Broken.')
        ->and($turns->getArrayCopy())->toBe([]);

    ($this->draftInvoice)();
    expect($turns->getArrayCopy())->toBe([$this->company->id]);
});

it('takes a turn to import a bank statement, before it locks the bank account', function () {
    $import = BankStatementImport::factory()->create(['account_id' => $this->bank, 'status' => BankStatementImportStatus::Ready->value]);
    BankStatementLine::factory()->create([
        'bank_statement_import_id' => $import->id, 'account_id' => $this->bank, 'txn_date' => '2026-05-20', 'amount_cents' => -450,
        'match_status' => StatementLineMatchStatus::Created->value, 'suggested_account_id' => $this->expense,
    ]);
    $page = Livewire::test('pages::banking.import', ['company' => $this->company])->assertSet('importId', $import->id);

    // A post locks journal_entries, and then the accounts its lines are on. An
    // import holding the bank account while it waits for journal_entries would
    // deadlock with it, unless one waits for the other before either begins.
    ShowsLocks::inQueryLog();
    DB::enableQueryLog();
    $page->call('commitImport');
    $locked = collect(DB::getRawQueryLog())->pluck('raw_query')->filter(fn (string $sql): bool => str_contains($sql, 'for update'))
        ->map(fn (string $sql): string => preg_match('/from ["`](\w+)["`]/', $sql, $m) === 1 ? $m[1] : '')->values();

    expect($import->fresh()->isCommitted())->toBeTrue()
        ->and($locked->take(2)->all())->toBe(['api_write_locks', 'accounts'])
        ->and($locked)->toContain('journal_entries');
});

it('takes no turn while files are uploaded, which can take as long as the network does', function () {
    Storage::fake(StorageDisks::attachments());
    $invoice = ($this->draftInvoice)();
    $page = Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $invoice])
        ->set('newAttachments', [UploadedFile::fake()->create('receipt.pdf', 20, 'application/pdf')]);
    $turns = watchTurns();

    $page->call('uploadAttachments')->assertHasNoErrors();

    expect($invoice->attachments()->count())->toBe(1)->and($turns->getArrayCopy())->toBe([]);
});

it('marks every long piece of work that opens a transaction as standing aside', function (string $file) {
    expect((string) file_get_contents(base_path($file)))->toContain('OrganizationTurn::aside(');
})->with([
    'CSV lists' => 'app/Livewire/Concerns/ImportsCsvList.php',
    'chart of accounts' => 'resources/views/pages/accounts/⚡index.blade.php',
    'QuickBooks wizard' => 'resources/views/pages/migration/⚡import.blade.php',
    'full history' => 'app/Jobs/ReplayGeneralLedgerImport.php',
    'uploads' => 'app/Services/AttachmentService.php',
    'undoing it' => 'app/Services/Migration/QuickBooksMigrationService.php',
    'backup' => 'app/Services/Backup/CompanyExporter.php',
    'pay run' => 'app/Services/Payroll/CalculatePayRun.php',
    'upgrade step' => 'app/Services/Currency/ReversalForeignMemoBackfiller.php',
]);

it('suggests a number on a form without a transaction, a lock or a turn', function () {
    ($this->draftInvoice)();
    $turns = watchTurns();
    $locks = [];
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$locks): void {
        str_contains($query->sql, 'for update') && $locks[] = $query->sql;
    });

    expect(app(DocumentNumberGenerator::class)->nextInvoiceNumber($this->company))->toBe('INV-000002')
        ->and(app(EntryNumberGenerator::class)->next($this->company))->toBe('JE-000001');
    Livewire::test('pages::invoices.form', ['company' => $this->company])->assertSet('invoice_no', 'INV-000002');

    expect($turns->getArrayCopy())->toBe([])->and($locks)->toBe([]);

    // In a write they are kept for it, and locked.
    DB::transaction(fn () => app(EntryNumberGenerator::class)->next($this->company));
    expect($locks)->not->toBe([]);
});

// ---- Numbers on forms ------------------------------------------------------

/**
 * A filled-in new-document page, and how to save it.
 *
 * @return array{0: mixed, 1: string, 2: class-string, 3: string} page, method, model, number column
 */
function filledDocumentPage(string $kind): array
{
    $test = test();
    $line = fn (int $account): array => ['lines.0.account_id' => $account, 'lines.0.quantity' => '1', 'lines.0.unit_price' => '50.00'];
    [$name, $fields, $method, $model, $column] = match ($kind) {
        'invoice' => ['invoices.form', ['contact_id' => $test->customer] + $line($test->income), 'postInvoice', Invoice::class, 'invoice_no'],
        'invoice draft' => ['invoices.form', ['contact_id' => $test->customer] + $line($test->income), 'saveDraft', Invoice::class, 'invoice_no'],
        'sales receipt' => ['sales-receipts.form', ['contact_id' => $test->customer, 'deposit_to_account_id' => $test->uf] + $line($test->income), 'post', SalesReceipt::class, 'sales_receipt_no'],
        'credit memo' => ['credit-memos.form', ['contact_id' => $test->customer] + $line($test->income), 'postCreditMemo', CreditMemo::class, 'credit_memo_no'],
        'estimate' => ['estimates.form', ['contact_id' => $test->customer] + $line($test->income), 'save', Estimate::class, 'estimate_no'],
        'sales order' => ['sales-orders.form', ['contact_id' => $test->customer] + $line($test->income), 'save', SalesOrder::class, 'order_no'],
        'bill' => ['bills.form', ['contact_id' => $test->vendor] + $line($test->expense), 'postBill', Bill::class, 'bill_no'],
        'vendor credit' => ['vendor-credits.form', ['contact_id' => $test->vendor] + $line($test->expense), 'postVendorCredit', VendorCredit::class, 'vendor_credit_no'],
        'purchase order' => ['purchase-orders.form', ['contact_id' => $test->vendor] + $line($test->expense), 'save', PurchaseOrder::class, 'po_no'],
        'payment' => ['receipts.form', ['contact' => $test->customer, 'deposit_to_account_id' => $test->uf, 'amount' => '50.00'], 'save', CustomerReceipt::class, 'receipt_no'],
        'journal entry' => ['journal.form', ['lines.0.account_id' => $test->bank, 'lines.0.debit' => '50.00', 'lines.1.account_id' => $test->income, 'lines.1.credit' => '50.00'], 'postEntry', JournalEntry::class, 'entry_no'],
    };

    $page = Livewire::test("pages::{$name}", ['company' => $test->company]);

    foreach ($fields as $field => $value) {
        $field === 'contact' ? $page->call('selectContact', $value) : $page->set($field, $value);
    }

    return [$page, $method, $model, $column];
}

it('saves two documents whose pages were opened at the same moment, under two numbers', function (string $kind) {
    [$mine, $method, $model, $column] = filledDocumentPage($kind);
    [$theirs] = filledDocumentPage($kind);
    $property = $column === 'entry_no' ? 'entryNo' : $column;
    $number = $mine->get($property);
    expect($theirs->get($property))->toBe($number);

    $theirs->call($method)->assertHasNoErrors();
    $mine->call($method)->assertHasNoErrors();

    $saved = $model::query()->orderBy('id')->pluck($column);
    expect($saved)->toHaveCount(2)
        ->and($saved->unique())->toHaveCount(2)
        ->and($saved->first())->toBe($number)
        ->and($saved->last())->toBe(DocumentNumberGenerator::incrementFormat($number));
})->with(['invoice', 'invoice draft', 'sales receipt', 'credit memo', 'estimate', 'sales order', 'bill', 'vendor credit', 'purchase order', 'payment', 'journal entry']);

it('gives a save the next number when somebody took the suggested one while it waited, and posts it once', function () {
    [$page, $method] = filledDocumentPage('invoice');
    whileWaitingForATurn(fn () => app(InvoicePoster::class)->post(($this->draftInvoice)(['invoice_no' => 'INV-000001'])));

    $page->call($method)->assertHasNoErrors();

    $mine = Invoice::query()->orderByDesc('id')->firstOrFail();
    $audited = AccountingAuditLog::query()->where('auditable_type', $mine->getMorphClass())->where('auditable_id', $mine->id)->pluck('action');

    expect(Invoice::query()->orderBy('id')->pluck('invoice_no')->all())->toBe(['INV-000001', 'INV-000002'])
        ->and(JournalEntry::query()->pluck('entry_no')->unique())->toHaveCount(2)
        ->and($mine->journalEntry->isPosted())->toBeTrue()
        ->and($audited->duplicates()->all())->toBe([])
        ->and(Account::query()->findOrFail($this->income)->balance_cents)->toBe(10000);
});

it('keeps the suggested number when it is still free, whatever was numbered since', function () {
    [$page, $method] = filledDocumentPage('bill');
    ($this->draftBill)(['bill_no' => 'ACME-991']);

    $page->call($method)->assertHasNoErrors();

    expect(Bill::query()->orderByDesc('id')->value('bill_no'))->toBe('BILL-000001');
});

it('refuses a typed number that is taken, and never changes it', function (bool $whileWaiting) {
    [$page, $method] = filledDocumentPage('invoice');
    $page->set('invoice_no', 'JOB-77');
    $other = fn () => ($this->draftInvoice)(['invoice_no' => 'JOB-77']);
    $whileWaiting ? whileWaitingForATurn($other) : $other();
    $level = DB::transactionLevel();

    $page->call($method)->assertHasErrors('invoice_no')->assertSet('invoice_no', 'JOB-77');

    // On the one connection there is, the other's is rolled back with this one
    // when it came in the middle.
    expect(Invoice::query()->count())->toBe($whileWaiting ? 0 : 1)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe($level);
})->with(['before the save' => false, 'while it waited' => true]);

it('refuses to give an existing document a number that is taken', function () {
    $draft = ($this->draftInvoice)();
    ($this->draftInvoice)(['invoice_no' => 'JOB-77']);

    Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $draft])
        ->set('invoice_no', 'JOB-77')
        ->call('saveDraft')
        ->assertHasErrors('invoice_no');

    expect($draft->fresh()->invoice_no)->toBe('INV-000001');
});

it('saves one document when Save is clicked twice', function (string $kind) {
    [$page, $method, $model] = filledDocumentPage($kind);

    $page->call($method)->assertHasNoErrors();
    $page->call($method);

    expect($model::query()->count())->toBe(1)
        ->and(JournalEntry::query()->count())->toBeLessThanOrEqual(1);
})->with(['invoice', 'sales receipt', 'credit memo', 'estimate', 'sales order', 'bill', 'vendor credit', 'purchase order', 'payment', 'journal entry']);

it('saves one document when the same request reaches the server twice', function () {
    [$page, $method] = filledDocumentPage('payment');
    $replay = clone $page;

    $page->call($method)->assertHasNoErrors();
    $replay->call($method)->assertHasErrors('receipt_no');

    expect(CustomerReceipt::query()->count())->toBe(1);
});

it('lets a page whose save was refused save again, under the next number if need be', function () {
    $this->company->forceFill(['lock_date' => '2026-05-31'])->save();
    [$page, $method] = filledDocumentPage('payment');
    $page->set('receipt_date', '2026-05-20')->call($method);
    expect(CustomerReceipt::query()->count())->toBe(0);

    ($this->draftPayment)(['receipt_no' => 'REC-000001', 'receipt_date' => '2026-06-02']);
    $page->set('receipt_date', '2026-06-02')->call($method)->assertHasNoErrors();

    expect(CustomerReceipt::query()->orderBy('id')->pluck('receipt_no')->all())->toBe(['REC-000001', 'REC-000002']);
});

it('lets a tax payment that could not be posted be saved again, and leaves nothing of the first try', function () {
    $agency = TaxCode::query()->where('code', 'GST')->firstOrFail()->agency_id;
    $return = TaxReturn::create(['tax_agency_id' => $agency, 'tax_return_no' => 'TR-Q1', 'period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'status' => TaxReturnStatus::Filed, 'net_cents' => 5000]);
    $payment = fn (string $no): array => ['tax_return_id' => $return->id, 'payment_no' => $no, 'payment_date' => '2026-06-02', 'direction' => 'outgoing', 'bank_account_id' => $this->bank, 'net_amount_cents' => 1000];
    $page = Livewire::test('pages::tax-returns.payment-form', ['company' => $this->company, 'tax_return' => $return])->assertSet('payment_no', 'TRP-000001');
    app(SaveTaxReturnPayment::class)->handle($payment('TRP-000001'));

    $this->company->forceFill(['lock_date' => '2026-05-31'])->save();
    $page->set('payment_date', '2026-05-20')->call('save');
    expect(TaxReturnPayment::withTrashed()->count())->toBe(1);

    $page->set('payment_date', '2026-06-02')->call('save')->assertHasNoErrors();
    expect(TaxReturnPayment::query()->orderBy('id')->pluck('payment_no')->all())->toBe(['TRP-000001', 'TRP-000002'])
        ->and(TaxReturnPayment::query()->orderByDesc('id')->firstOrFail()->journal_entry_id)->not->toBeNull();
});

it('shows the number a draft was saved under when the page stays open', function () {
    $this->company->forceFill(['lock_date' => '2026-05-31'])->save();
    [$page] = filledDocumentPage('invoice');
    ($this->draftInvoice)();

    // Saved as a draft, then refused by the closed period.
    $page->set('invoice_date', '2026-05-20')->call('postInvoice')->assertSet('invoice_no', 'INV-000002');

    $page->set('invoice_date', '2026-06-02')->call('postInvoice')->assertHasNoErrors();
    expect(Invoice::query()->orderBy('id')->pluck('invoice_no')->all())->toBe(['INV-000001', 'INV-000002']);
});

it('numbers every form the same way', function () {
    $pages = collect(File::allFiles(resource_path('views/pages')))
        ->filter(fn (SplFileInfo $file): bool => preg_match('/(Document|Entry)NumberGenerator::class\)\s*->next(InvoiceNumber)?\(/', (string) file_get_contents($file->getPathname())) === 1);

    expect($pages)->toHaveCount(16);

    foreach ($pages as $file) {
        expect((string) file_get_contents($file->getPathname()))
            ->toContain('extends NumberedDocumentForm')
            ->toContain('$this->suggestNumber(')
            ->toContain('$this->numberRules()')
            ->toContain('$this->numberToSave()');
    }
});

// ---- The same thing to the same record, twice ------------------------------

it('posts a document once when two people post it, whichever kind it is', function (string $kind, string $model, string $poster) {
    $draft = ($this->{$kind})();
    $mine = $model::query()->findOrFail($draft->id);
    app($poster)->post($model::query()->findOrFail($draft->id));

    // $mine still says draft: it was read before the other's turn.
    expect($mine->journal_entry_id)->toBeNull()
        ->and(fn () => app($poster)->post($mine))->toThrow(AlreadyPostedException::class)
        ->and(JournalEntry::query()->count())->toBe(1);
})->with([
    'invoice' => ['draftInvoice', Invoice::class, InvoicePoster::class],
    'bill' => ['draftBill', Bill::class, BillPoster::class],
    'payment' => ['draftPayment', CustomerReceipt::class, ReceiptPoster::class],
    'transfer' => ['draftTransfer', Transfer::class, TransferPoster::class],
]);

it('does not post a document somebody has deleted in the meantime', function () {
    $mine = ($this->draftInvoice)();
    app(TransactionDeleter::class)->delete(Invoice::query()->findOrFail($mine->id));

    expect(fn () => app(InvoicePoster::class)->post($mine))->toThrow(RuntimeException::class, 'deleted')
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('does a thing that can be done once only once', function (Closure $make, Closure $do, string $result) {
    $record = $make->call($this);
    $mine = $record->newQuery()->findOrFail($record->getKey());
    $theirs = $record->newQuery()->findOrFail($record->getKey());

    $do->call($this, $theirs);
    $made = $result::query()->count();

    expect(fn () => $do->call($this, $mine))->toThrow(RuntimeException::class)
        ->and($result::query()->count())->toBe($made);
})->with([
    'estimate to invoice' => [fn () => ($this->estimate)(), fn (Estimate $e) => app(ConvertEstimateToInvoice::class)->handle($e), Invoice::class],
    'estimate to sales order' => [fn () => ($this->estimate)(), fn (Estimate $e) => app(ConvertEstimateToSalesOrder::class)->handle($e), SalesOrder::class],
    'invoicing a sales order' => [fn () => ($this->salesOrder)(), fn (SalesOrder $o) => app(FulfillSalesOrder::class)->handle($o->loadMissing('lines.invoiceLines.invoice'), [$o->lines->first()->id => 1]), Invoice::class],
    'receiving a purchase order' => [fn () => ($this->purchaseOrder)(), fn (PurchaseOrder $o) => app(FulfillPurchaseOrder::class)->handle($o->loadMissing('lines.billLines.bill'), [$o->lines->first()->id => 1]), Bill::class],
    'billing time' => [
        fn () => TimeEntry::factory()->create(['customer_id' => $this->customer, 'billable' => true, 'status' => TimeEntryStatus::Approved, 'invoice_id' => null, 'billable_rate_cents' => 5000]),
        fn (TimeEntry $t) => app(CreateInvoiceFromTimeEntries::class)->handle(Contact::query()->findOrFail($this->customer), collect([$t])), Invoice::class,
    ],
    'adding a statement line' => [
        fn () => BankStatementLine::factory()->create(['bank_statement_import_id' => BankStatementImport::factory()->create(['account_id' => $this->bank])->id, 'account_id' => $this->bank, 'amount_cents' => -5000]),
        fn (BankStatementLine $l) => app(RecordStatementLine::class)->handle($l, $this->expense), JournalEntry::class,
    ],
    'splitting a statement line' => [
        fn () => BankStatementLine::factory()->create(['bank_statement_import_id' => BankStatementImport::factory()->create(['account_id' => $this->bank])->id, 'account_id' => $this->bank, 'amount_cents' => 5000]),
        fn (BankStatementLine $l) => app(SplitStatementLine::class)->handle($l, [['account_id' => $this->income, 'amount_cents' => 5000]]), JournalEntry::class,
    ],
]);
