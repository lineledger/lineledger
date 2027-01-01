<?php

use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Banking\SaveCheque;
use App\Actions\Banking\SaveDeposit;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\PeriodLockMode;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Posting\TaxPeriodFiledException;
use App\Livewire\DocumentSave;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Attachment;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\SalesReceipt;
use App\Models\StockAdjustment;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\TaxReturnPayment;
use App\Models\Transfer;
use App\Models\VendorCredit;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\VendorCreditPoster;
use App\Services\Webhooks\WebhookEventRecorder;
use App\Support\Storage\StorageDisks;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * What a form writes when it saves a document and posts it is one save
 * (App\Livewire\DocumentSave). Refused at any point, it leaves the database as
 * it was and the form as the person filled it in.
 */

beforeEach(function () {
    // The dates below are in 2026, which has to be the current fiscal year.
    $this->travelTo('2026-07-15 12:00:00');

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
    $this->employee = (int) Contact::create(['display_name' => 'Sam Worker', 'is_employee' => true])->id;
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/** Every row of every table but the ones that hold no records (locks, cache, …). */
function formSavesDatabase(): array
{
    $state = [];

    foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false) as $table) {
        if (! in_array($table, ['api_write_locks', 'cache', 'cache_locks', 'edit_locks', 'jobs', 'migrations', 'sessions', 'sqlite_sequence'], true)) {
            $state[$table] = DB::table($table)->get()->map(fn (object $row): string => (string) json_encode($row))->sort()->values()->all();
        }
    }

    return $state;
}

/** Refuse a post or repost at its very last step, once everything else has been written. */
function formSavesRefuse(): ArrayObject
{
    $refusing = new ArrayObject(['on' => true]);

    AccountingAuditLog::creating(function (AccountingAuditLog $log) use ($refusing): void {
        $action = $log->action instanceof BackedEnum ? (string) $log->action->value : (string) $log->action;

        if ($refusing['on'] && (str_ends_with($action, 'posted') || $action === 'journal_entry.updated')) {
            throw new TaxPeriodFiledException('Refused at the last step.');
        }
    });

    return $refusing;
}

/**
 * The forms that edit a posted document: how one is made, the page it opens on,
 * what the person then changes, and the button they press.
 *
 * @return array<string, array{page: string, param: string, posted: Closure, edit: array<string, mixed>, method: string, total: Closure}>
 */
function formSavesPostedForms(): array
{
    $line = fn (int $account): array => [['description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $account]];
    $post = fn (string $poster, $document) => tap($document, fn ($document) => app($poster)->post($document))->fresh();
    $edit = ['memo' => 'Edited', 'lines.0.unit_price' => '80.00'];
    $total = fn ($document): int => (int) $document->total_cents;
    $amount = fn ($document): int => (int) $document->amount_cents;

    return [
        'invoice' => [
            'page' => 'invoices', 'param' => 'invoice', 'edit' => $edit, 'method' => 'postInvoice', 'total' => $total,
            'posted' => fn (): Invoice => $post(InvoicePoster::class, app(SaveInvoice::class)->handle(['contact_id' => test()->customer, 'invoice_date' => '2026-05-20', 'lines' => $line(test()->income)])),
        ],
        'sales receipt' => [
            'page' => 'sales-receipts', 'param' => 'receipt', 'edit' => $edit, 'method' => 'post', 'total' => $total,
            'posted' => fn (): SalesReceipt => $post(SalesReceiptPoster::class, app(SaveSalesReceipt::class)->handle(['contact_id' => test()->customer, 'receipt_date' => '2026-05-20', 'deposit_to_account_id' => test()->uf, 'lines' => $line(test()->income)])),
        ],
        'credit memo' => [
            'page' => 'credit-memos', 'param' => 'credit_memo', 'edit' => $edit, 'method' => 'postCreditMemo', 'total' => $total,
            'posted' => fn (): CreditMemo => $post(CreditMemoPoster::class, app(SaveCreditMemo::class)->handle(['contact_id' => test()->customer, 'credit_memo_date' => '2026-05-20', 'lines' => $line(test()->income)])),
        ],
        'customer payment' => [
            'page' => 'receipts', 'param' => 'receipt', 'edit' => ['memo' => 'Edited', 'amount' => '80.00'], 'method' => 'save', 'total' => $amount,
            'posted' => fn (): CustomerReceipt => $post(ReceiptPoster::class, app(SaveReceipt::class)->handle(['contact_id' => test()->customer, 'receipt_date' => '2026-05-20', 'deposit_to_account_id' => test()->uf, 'amount_cents' => 5000, 'applications' => []])),
        ],
        'deposit' => [
            'page' => 'deposits', 'param' => 'deposit', 'edit' => ['memo' => 'Edited', 'otherLines.0.amount' => '80.00'], 'method' => 'save', 'total' => $amount,
            'posted' => fn (): Deposit => $post(DepositPoster::class, app(SaveDeposit::class)->handle(['bank_account_id' => test()->bank, 'deposit_date' => '2026-05-20', 'lines' => [['account_id' => test()->income, 'description' => 'Other', 'amount_cents' => 5000]]])),
        ],
        'bill' => [
            'page' => 'bills', 'param' => 'bill', 'edit' => $edit, 'method' => 'postBill', 'total' => $total,
            'posted' => fn (): Bill => $post(BillPoster::class, app(SaveBill::class)->handle(['contact_id' => test()->vendor, 'bill_date' => '2026-05-20', 'lines' => $line(test()->expense)])),
        ],
        'reimbursement' => [
            'page' => 'reimbursements', 'param' => 'bill', 'edit' => $edit, 'method' => 'post', 'total' => $total,
            'posted' => fn (): Bill => $post(BillPoster::class, app(SaveBill::class)->handle(['contact_id' => test()->employee, 'bill_type' => 'reimbursement', 'bill_date' => '2026-05-20', 'lines' => $line(test()->expense)])),
        ],
        'vendor credit' => [
            'page' => 'vendor-credits', 'param' => 'vendor_credit', 'edit' => $edit, 'method' => 'postVendorCredit', 'total' => $total,
            'posted' => fn (): VendorCredit => $post(VendorCreditPoster::class, app(SaveVendorCredit::class)->handle(['contact_id' => test()->vendor, 'vendor_credit_date' => '2026-05-20', 'lines' => $line(test()->expense)])),
        ],
        'bill payment' => [
            'page' => 'bill-payments', 'param' => 'payment', 'edit' => ['memo' => 'Edited', 'applyTable.0.apply' => '80.00'], 'method' => 'save', 'total' => $amount,
            'posted' => function () use ($line, $post): BillPayment {
                $bill = $post(BillPoster::class, app(SaveBill::class)->handle(['contact_id' => test()->vendor, 'bill_date' => '2026-05-20', 'lines' => [['quantity' => '3'] + $line(test()->expense)[0]]]));

                return $post(BillPaymentPoster::class, app(SaveBillPayment::class)->handle(['contact_id' => test()->vendor, 'payment_date' => '2026-05-20', 'paid_from_account_id' => test()->bank, 'amount_cents' => 5000, 'applications' => [['bill_id' => $bill->id, 'amount_cents' => 5000]]]));
            },
        ],
        'cheque' => [
            'page' => 'cheques', 'param' => 'cheque', 'edit' => ['memo' => 'Edited', 'lines.0.amount' => '80.00'], 'method' => 'postCheque', 'total' => $amount,
            'posted' => fn (): Cheque => $post(ChequePoster::class, app(SaveCheque::class)->handle(['bank_account_id' => test()->bank, 'cheque_no' => '101', 'cheque_date' => '2026-05-20', 'payee_contact_id' => test()->vendor, 'payee_name' => 'Supply Co', 'lines' => [['account_id' => test()->expense, 'description' => 'Work', 'amount_cents' => 5000]]])),
        ],
        'journal entry' => [
            'page' => 'journal', 'param' => 'entry', 'edit' => ['memo' => 'Edited', 'lines.0.debit' => '80.00', 'lines.1.credit' => '80.00'], 'method' => 'saveChanges', 'total' => fn ($document): int => $document->totalDebitsCents(),
            'posted' => fn (): JournalEntry => $post(JournalPoster::class, app(SaveJournalEntry::class)->handle(['entry_date' => '2026-05-20', 'lines' => [['account_id' => test()->expense, 'debit_cents' => 5000], ['account_id' => test()->bank, 'credit_cents' => 5000]]])),
        ],
    ];
}

/** Open a form and fill it in. */
function formSavesPage(string $page, array $params, array $fields): Testable
{
    $form = Livewire::test("pages::{$page}", ['company' => test()->company->fresh()] + $params);

    foreach ($fields as $field => $value) {
        $page === 'receipts.form' && $field === 'contact_id' ? $form->call('selectContact', $value) : $form->set($field, $value);
    }

    return $form;
}

it('keeps a posted document and its books as they were when an edit can\'t be posted, and the form as it was filled in', function (string $kind) {
    $form = formSavesPostedForms()[$kind];
    $document = $form['posted']();
    $before = formSavesDatabase();
    $refusing = formSavesRefuse();

    $page = formSavesPage("{$form['page']}.form", [$form['param'] => $document], $form['edit'])->call($form['method']);

    expect($page->errors()->all())->toContain('Refused at the last step.')
        ->and(formSavesDatabase())->toBe($before);

    foreach ($form['edit'] as $field => $value) {
        $page->assertSet($field, $value);
    }

    // The same page saves once what stopped it is out of the way.
    $refusing['on'] = false;
    $page->call($form['method'])->assertHasNoErrors();

    $saved = $document->fresh();
    $entry = $saved instanceof JournalEntry ? $saved : $saved->journalEntry;
    expect($saved->memo)->toBe('Edited')
        ->and($form['total']($saved))->toBe(8000)
        ->and($entry->totalDebitsCents())->toBe(8000);
})->with(array_keys(formSavesPostedForms()));

it('keeps a posted document as it was in a closed period, and saves all of the edit once the period is overridden', function (string $kind) {
    $form = formSavesPostedForms()[$kind];
    $document = $form['posted']();
    $this->company->forceFill(['lock_date' => '2026-05-31', 'lock_mode' => PeriodLockMode::Warn])->save();
    $before = formSavesDatabase();

    $page = formSavesPage("{$form['page']}.form", [$form['param'] => $document], $form['edit'])->call($form['method']);

    expect($page->get('periodLockRetryAction'))->toBe($form['method'])
        ->and(formSavesDatabase())->toBe($before);

    $page->call('confirmPeriodLockOverride')->assertHasNoErrors();

    $saved = $document->fresh();
    $entry = $saved instanceof JournalEntry ? $saved : $saved->journalEntry;
    expect($saved->memo)->toBe('Edited')
        ->and($form['total']($saved))->toBe(8000)
        ->and($entry->totalDebitsCents())->toBe(8000)
        ->and(AccountingAuditLog::query()->where('action', 'period.lock_overridden')->count())->toBe(1);
})->with(array_keys(formSavesPostedForms()));

it('asks for the customer or vendor typed on the form again when the edit is refused', function (string $kind) {
    $form = formSavesPostedForms()[$kind];
    $document = $form['posted']();
    $before = formSavesDatabase();
    $refusing = formSavesRefuse();

    $page = formSavesPage("{$form['page']}.form", [$form['param'] => $document], $form['edit'])
        ->set('contact_query', 'Newcomer Ltd')
        ->call('startNewContact')
        ->call($form['method'])
        ->assertSet('contact_creating', true)
        ->assertSet('new_contact_name', 'Newcomer Ltd');

    expect(formSavesDatabase())->toBe($before);

    $refusing['on'] = false;
    $page->call($form['method'])->assertHasNoErrors();

    $newcomer = Contact::query()->where('display_name', 'Newcomer Ltd')->sole();
    expect((int) $document->fresh()->contact_id)->toBe((int) $newcomer->id);
})->with(['invoice', 'sales receipt', 'credit memo', 'customer payment', 'bill', 'vendor credit']);

it('leaves nothing of a new document that is only ever saved posted', function (string $kind) {
    $form = match ($kind) {
        'customer payment' => ['receipts.form', [], ['contact_id' => $this->customer, 'deposit_to_account_id' => $this->uf, 'amount' => '50.00'], 'save', CustomerReceipt::class],
        'deposit' => ['deposits.form', [], ['bank_account_id' => $this->bank, 'otherLines' => [['account_id' => $this->income, 'contact_id' => null, 'description' => 'Other', 'amount' => '50.00', 'class_id' => null, 'location_id' => null]]], 'save', Deposit::class],
        'cheque' => ['cheques.form', [], ['bank_account_id' => $this->bank, 'cheque_no' => '101', 'payee_contact_id' => $this->vendor, 'payee_name' => 'Supply Co', 'lines.0.account_id' => $this->expense, 'lines.0.amount' => '50.00'], 'postCheque', Cheque::class],
        'bill payment', 'bill payments together' => (function () use ($kind): array {
            app(BillPoster::class)->post(app(SaveBill::class)->handle(['contact_id' => $this->vendor, 'bill_date' => '2026-05-20', 'lines' => [['quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->expense]]]));

            return $kind === 'bill payment'
                ? ['bill-payments.form', [], ['contact_id' => $this->vendor, 'paid_from_account_id' => $this->bank, 'applyTable.0.apply' => '50.00'], 'save', BillPayment::class]
                : ['bill-payments.batch', [], ['paid_from_account_id' => $this->bank, 'rows.0.apply' => '50.00'], 'pay', BillPayment::class];
        })(),
        'stock adjustment' => ['inventory.adjustments', [], ['f_lines' => [['item_id' => Item::factory()->create(['company_id' => $this->company->id, 'track_inventory' => true, 'inventory_asset_account_id' => Account::query()->where('subtype', AccountSubtype::Inventory->value)->value('id'), 'cogs_account_id' => $this->expense])->id, 'qty_change' => '5', 'unit_cost' => '10.00', 'class_id' => null, 'location_id' => null]]], 'save', StockAdjustment::class],
        'tax payment' => ['tax-returns.payment-form', ['tax_return' => TaxReturn::create(['tax_agency_id' => TaxCode::query()->where('code', 'GST')->firstOrFail()->agency_id, 'tax_return_no' => 'TR-Q1', 'period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'status' => TaxReturnStatus::Filed, 'net_cents' => 5000])], ['bank_account_id' => $this->bank, 'net_amount' => '50.00'], 'save', TaxReturnPayment::class],
    };
    [$name, $params, $fields, $method, $model] = $form;

    $page = formSavesPage($name, $params, $fields);
    $before = formSavesDatabase();
    $refusing = formSavesRefuse();

    $page->call($method);
    expect(formSavesDatabase())->toBe($before);

    foreach ($fields as $field => $value) {
        $page->assertSet($field, $value);
    }

    $refusing['on'] = false;
    $page->call($method)->assertHasNoErrors();
    expect($model::query()->sole()->journal_entry_id)->not->toBeNull();
})->with(['customer payment', 'deposit', 'cheque', 'bill payment', 'bill payments together', 'stock adjustment', 'tax payment']);

it('keeps the draft of a new document that can\'t be posted, and posts that one the next time', function (string $kind) {
    $lines = fn (int $account): array => ['lines.0.account_id' => $account, 'lines.0.quantity' => '1', 'lines.0.unit_price' => '50.00'];
    [$name, $fields, $method, $model] = match ($kind) {
        'invoice' => ['invoices.form', ['contact_id' => $this->customer] + $lines($this->income), 'postInvoice', Invoice::class],
        'sales receipt' => ['sales-receipts.form', ['contact_id' => $this->customer, 'deposit_to_account_id' => $this->uf] + $lines($this->income), 'post', SalesReceipt::class],
        'credit memo' => ['credit-memos.form', ['contact_id' => $this->customer] + $lines($this->income), 'postCreditMemo', CreditMemo::class],
        'bill' => ['bills.form', ['contact_id' => $this->vendor] + $lines($this->expense), 'postBill', Bill::class],
        'reimbursement' => ['reimbursements.form', ['contact_id' => $this->employee] + $lines($this->expense), 'post', Bill::class],
        'vendor credit' => ['vendor-credits.form', ['contact_id' => $this->vendor] + $lines($this->expense), 'postVendorCredit', VendorCredit::class],
        'expense' => ['expenses.form', ['payment_account_id' => $this->bank, 'payee_contact_id' => $this->vendor, 'payee_name' => 'Supply Co', 'lines.0.account_id' => $this->expense, 'lines.0.amount' => '50.00'], 'postExpense', Expense::class],
        'transfer' => ['transfers.form', ['from_account_id' => $this->bank, 'to_account_id' => $this->savings, 'from_amount' => '50.00'], 'postTransfer', Transfer::class],
        'journal entry' => ['journal.form', ['lines.0.account_id' => $this->expense, 'lines.0.debit' => '50.00', 'lines.1.account_id' => $this->bank, 'lines.1.credit' => '50.00'], 'postEntry', JournalEntry::class],
    };
    $refusing = formSavesRefuse();

    $page = formSavesPage($name, [], $fields)->call($method);
    expect($page->errors()->all())->toContain('Refused at the last step.');

    $posted = fn ($document): bool => $document instanceof JournalEntry ? $document->isPosted() : $document->journal_entry_id !== null;
    $draft = $model::query()->sole();
    expect($posted($draft))->toBeFalse();

    $refusing['on'] = false;
    $page->call($method)->assertHasNoErrors();
    expect($posted($model::query()->sole()))->toBeTrue()
        ->and($model::query()->sole()->id)->toBe($draft->id);
})->with(['invoice', 'sales receipt', 'credit memo', 'bill', 'reimbursement', 'vendor credit', 'expense', 'transfer', 'journal entry']);

it('does not rewrite a document that was posted after the page read it', function () {
    $draft = app(SaveInvoice::class)->handle(['contact_id' => $this->customer, 'invoice_date' => '2026-05-20', 'lines' => [['quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income]]]);
    $stale = $draft->fresh();
    app(InvoicePoster::class)->post($draft);
    $before = formSavesDatabase();

    $form = new class extends Component
    {
        public string $memo = 'typed';
    };

    expect(fn () => DocumentSave::andPost($form, $stale, fn () => $stale->update(['memo' => 'rewritten']), fn () => app(InvoicePoster::class)->post($stale)))
        ->toThrow(RuntimeException::class, 'already posted')
        ->and(formSavesDatabase())->toBe($before);
});

it('attaches files and tells webhooks about a save only once it is committed', function () {
    Storage::fake(StorageDisks::attachments());
    makeWebhookEndpoint($this->company);
    $bill = formSavesPostedForms()['bill']['posted']();
    app()->forgetInstance(WebhookEventRecorder::class);
    $refusing = formSavesRefuse();

    $page = formSavesPage('bills.form', ['bill' => $bill], ['memo' => 'Edited'])
        ->set('newAttachments', [UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf')])
        ->call('postBill');

    expect($page->get('newAttachments'))->toHaveCount(1)
        ->and(Attachment::query()->count())->toBe(0)
        ->and(Storage::disk(StorageDisks::attachments())->allFiles())->toBe([])
        ->and(app(WebhookEventRecorder::class)->pending())->toBe([]);

    $refusing['on'] = false;
    $page->call('postBill')->assertHasNoErrors();

    expect(Attachment::query()->sole()->attachable_id)->toBe($bill->id)
        ->and(Storage::disk(StorageDisks::attachments())->allFiles())->toHaveCount(1);
});

it('attaches the files of a new document to the draft that is kept', function (string $page, array $fields, string $method, string $model) {
    Storage::fake(StorageDisks::attachments());
    formSavesRefuse();

    formSavesPage($page, [], array_map(fn (mixed $value): mixed => is_string($value) && property_exists($this, $value) || in_array($value, ['vendor', 'expense', 'bank'], true) ? $this->{$value} : $value, $fields))
        ->set('newAttachments', [UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf')])
        ->call($method)
        ->assertHasErrors('lines')
        ->assertSet('newAttachments', []);

    expect(Attachment::query()->sole()->attachable_id)->toBe($model::query()->sole()->id);
})->with([
    'bill' => ['bills.form', ['contact_id' => 'vendor', 'lines.0.account_id' => 'expense', 'lines.0.unit_price' => '50.00'], 'postBill', Bill::class],
    'expense' => ['expenses.form', ['payment_account_id' => 'bank', 'payee_contact_id' => 'vendor', 'payee_name' => 'Supply Co', 'lines.0.account_id' => 'expense', 'lines.0.amount' => '50.00'], 'postExpense', Expense::class],
]);

/*
 * The guard: a page that saves a document and posts it does both through
 * DocumentSave, and every page that edits a posted one is in the list above.
 */
it('saves and posts through DocumentSave on every page that does both', function () {
    $editing = [];

    foreach (File::allFiles(resource_path('views/pages')) as $file) {
        $source = (string) file_get_contents($file->getPathname());
        $posts = '/(?:\$poster|Poster::class\))->(?:re)?post\(|->recomputeAccounts\(/';

        if (preg_match('/Save\w+::class\)->handle\(/', $source) !== 1 || preg_match_all($posts, $source, $found, PREG_OFFSET_CAPTURE) < 1) {
            continue;
        }

        // Where each DocumentSave call begins and ends.
        $calls = [];
        preg_match_all('/DocumentSave::\w+(?=\()/', $source, $starts, PREG_OFFSET_CAPTURE);

        foreach ($starts[0] as [$name, $start]) {
            $depth = 0;
            $end = $start + strlen($name);

            do {
                $depth += ['(' => 1, ')' => -1][$source[$end]] ?? 0;
                $end++;
            } while ($depth > 0 && $end < strlen($source));

            $calls[] = [$start, $end];
        }

        foreach ($found[0] as [$call, $at]) {
            expect(collect($calls)->contains(fn (array $range): bool => $at > $range[0] && $at < $range[1]))
                ->toBeTrue("{$file->getRelativePathname()} calls {$call}…) outside DocumentSave: save and post in one go, or a refusal leaves the document changed and the books not.");
        }

        if (preg_match('/->repost\(|->recomputeAccounts\(/', $source) === 1) {
            $editing[] = basename(dirname($file->getPathname()));
        }
    }

    expect(collect($editing)->sort()->values()->all())
        ->toBe(collect(formSavesPostedForms())->pluck('page')->sort()->values()->all());
});
