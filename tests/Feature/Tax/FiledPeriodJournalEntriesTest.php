<?php

use App\Actions\Accounting\ReverseJournalEntry;
use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Accounting\SaveRecurringJournalEntry;
use App\Actions\Accounting\UpdateJournalEntryHeader;
use App\Actions\Banking\AddStatementLineEntry;
use App\Actions\Banking\SaveCheque;
use App\Actions\Banking\SaveDeposit;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveExpense;
use App\Actions\Tax\SaveTaxReturn;
use App\Enums\AccountSubtype;
use App\Enums\DataMigrationMode;
use App\Enums\DataMigrationStatus;
use App\Enums\TaxReturnAdjustmentKind;
use App\Enums\TaxReturnPaymentDirection;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Deletion\DeletionBlockedException;
use App\Exceptions\Posting\TaxPeriodFiledException;
use App\Mcp\Tools\Write\ConfirmProposalTool;
use App\Mcp\Tools\Write\ProposeJournalEntryTool;
use App\Models\Account;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\DataMigrationRun;
use App\Models\JournalEntry;
use App\Models\McpWriteProposal;
use App\Models\OpeningBalanceState;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\TaxReturnPayment;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Migration\ImportContext;
use App\Services\Migration\Importers\GeneralLedgerReplayImporter;
use App\Services\Posting\BillPoster;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\TaxReturnPaymentPoster;
use App\Services\Recurring\RecurringJournalEntryGenerator;
use App\Services\Reporting\ReportCalculator;
use App\Services\Tax\TaxReturnCalculator;
use App\Services\Tax\TaxReturnFiler;
use App\Support\Api\ProblemType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| A filed sales tax return and the general journal
|--------------------------------------------------------------------------
| Once a return is filed, its period has to keep matching what was filed. A
| document's poster always refused a new taxed document in that period. The
| journal is the other way in: an entry with one of the agency's tax codes on
| a line, or with a line on the agency's payable account, changes what the
| return counted. It is refused wherever it comes from, and everything else
| dated in the period still posts.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-05-15 12:00:00'));

    $this->company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->headers = ['Authorization' => "Bearer {$plain}"];
    app()->instance('current_company', $this->company);

    $account = fn (AccountSubtype $subtype): Account => Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail();
    $this->bank = $account(AccountSubtype::Bank);
    $this->income = $account(AccountSubtype::Income);
    $this->expense = $account(AccountSubtype::Expense);

    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->agency = TaxAgency::query()->findOrFail($this->gst->agency_id);
    $this->payable = Account::query()->findOrFail($this->agency->payable_account_id);

    $this->fileQ1 = fn (string $no = 'GST-Q1', ?int $accepting = null): TaxReturn => app(TaxReturnFiler::class)->file(TaxReturn::create([
        'tax_agency_id' => $this->agency->id,
        'tax_return_no' => $no,
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
        'status' => TaxReturnStatus::Draft,
    ]), $accepting);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * @param  list<array{0: Account, 1: int, 2: int, 3?: ?int}>  $legs  [account, debit, credit, tax code]
 * @return array<string, mixed>
 */
function filedPeriodJournalData(string $date, array $legs): array
{
    return [
        'entry_date' => $date,
        'memo' => 'Entry',
        'lines' => array_map(fn (array $leg): array => [
            'account_id' => $leg[0]->id, 'debit_cents' => $leg[1], 'credit_cents' => $leg[2], 'tax_code_id' => $leg[3] ?? null,
        ], $legs),
    ];
}

/**
 * @param  list<array{0: Account, 1: int, 2: int, 3?: ?int}>  $legs
 */
function filedPeriodPosted(string $date, array $legs): JournalEntry
{
    return app(JournalPoster::class)->post(app(SaveJournalEntry::class)->handle(filedPeriodJournalData($date, $legs)));
}

/** A cash sale with its tax on the payable account. */
function filedPeriodSale(int $tax = 500): array
{
    $test = test();

    return [[$test->bank, 21 * $tax, 0], [$test->income, 0, 20 * $tax], [$test->payable, 0, $tax]];
}

/** Every posted line on the payable account, as what it adds to the balance owed. */
function filedPeriodOwed(): int
{
    return (int) DB::table('journal_lines')->where('account_id', test()->payable->id)->where('is_posted', true)
        ->where('entry_date', '>=', '2026-01-01')->where('entry_date', '<=', '2026-03-31')
        ->sum(DB::raw('credit_cents - debit_cents'));
}

it('refuses to post an entry that touches what the filed return counted', function (Closure $legs) {
    $return = ($this->fileQ1)();

    expect(fn () => filedPeriodPosted('2026-02-20', $legs->call($this)))->toThrow(TaxPeriodFiledException::class)
        ->and(filedPeriodOwed())->toBe(0);

    $live = app(TaxReturnCalculator::class)->calculate($this->agency, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-03-31'));
    expect($live->reconciliation['closing_cents'])->toBe((int) $return->reconciliation['closing_cents']);

    // The first and the last day are in the period; the day after it isn't.
    expect(fn () => filedPeriodPosted('2026-01-01', $legs->call($this)))->toThrow(TaxPeriodFiledException::class)
        ->and(fn () => filedPeriodPosted('2026-03-31', $legs->call($this)))->toThrow(TaxPeriodFiledException::class)
        ->and(filedPeriodPosted('2026-04-01', $legs->call($this))->isPosted())->toBeTrue();
})->with([
    'a line on the payable account' => fn () => [[$this->expense, 1000, 0], [$this->payable, 0, 1000]],
    'a line with the tax code' => fn () => [[$this->bank, 1000, 0], [$this->income, 0, 1000, $this->gst->id]],
    'both' => fn () => [[$this->bank, 10500, 0], [$this->income, 0, 10000, $this->gst->id], [$this->payable, 0, 500, $this->gst->id]],
    'money straight to the payable account' => fn () => [[$this->payable, 1000, 0], [$this->bank, 0, 1000]],
]);

it('still posts, edits, voids and deletes an entry without that tax in the filed period', function () {
    ($this->fileQ1)();
    $legs = [[$this->expense, 1000, 0], [$this->bank, 0, 1000]];

    $entry = filedPeriodPosted('2026-02-20', $legs);
    app(JournalPoster::class)->ensurePostedEntryEditable($entry, CarbonImmutable::parse('2026-02-25'));
    app(SaveJournalEntry::class)->handle(filedPeriodJournalData('2026-02-25', [[$this->expense, 2000, 0], [$this->bank, 0, 2000]]), $entry);
    expect($entry->fresh()->entry_date->toDateString())->toBe('2026-02-25');

    $voided = app(JournalPoster::class)->void($entry->fresh(), CarbonImmutable::parse('2026-02-26'));
    expect($voided->isPosted())->toBeTrue();

    $other = filedPeriodPosted('2026-02-27', $legs);
    app(TransactionDeleter::class)->delete($other);
    expect(JournalEntry::query()->whereKey($other->id)->exists())->toBeFalse();
});

it('refuses to edit a posted entry in place when it touches the filed tax before or after the edit', function () {
    $taxed = filedPeriodPosted('2026-02-10', filedPeriodSale());
    $plain = filedPeriodPosted('2026-02-11', [[$this->expense, 1000, 0], [$this->bank, 0, 1000]]);
    $later = filedPeriodPosted('2026-04-10', filedPeriodSale());
    ($this->fileQ1)();

    $edit = function (JournalEntry $entry, string $date, array $legs): void {
        DB::transaction(function () use ($entry, $date, $legs): void {
            app(JournalPoster::class)->ensurePostedEntryEditable($entry->fresh(), CarbonImmutable::parse($date));
            app(SaveJournalEntry::class)->handle(filedPeriodJournalData($date, $legs), $entry->fresh());
        });
    };
    $noTax = [[$this->expense, 1000, 0], [$this->bank, 0, 1000]];

    // Another amount, the tax taken off, and moved out of the period.
    expect(fn () => $edit($taxed, '2026-02-10', filedPeriodSale(900)))->toThrow(TaxPeriodFiledException::class)
        ->and(fn () => $edit($taxed, '2026-02-10', $noTax))->toThrow(TaxPeriodFiledException::class)
        ->and(fn () => $edit($taxed, '2026-04-02', filedPeriodSale()))->toThrow(TaxPeriodFiledException::class)
        // Tax put on an entry that had none, and an entry moved into the period.
        ->and(fn () => $edit($plain, '2026-02-11', filedPeriodSale()))->toThrow(TaxPeriodFiledException::class)
        ->and(fn () => $edit($later, '2026-03-31', filedPeriodSale()))->toThrow(TaxPeriodFiledException::class)
        ->and(filedPeriodOwed())->toBe(500);

    $edit($plain, '2026-02-12', $noTax);
    $edit($later, '2026-04-12', filedPeriodSale(700));
    expect($plain->fresh()->entry_date->toDateString())->toBe('2026-02-12')
        ->and($later->fresh()->entry_date->toDateString())->toBe('2026-04-12');
});

it('refuses to move an entry by its header alone, and still lets its memo change', function () {
    $taxed = filedPeriodPosted('2026-02-10', filedPeriodSale());
    $later = filedPeriodPosted('2026-04-10', filedPeriodSale());
    ($this->fileQ1)();

    $header = app(UpdateJournalEntryHeader::class);
    expect(fn () => $header->handle($taxed->fresh(), ['entry_date' => '2026-04-10', 'memo' => 'Moved']))->toThrow(TaxPeriodFiledException::class)
        ->and(fn () => $header->handle($later->fresh(), ['entry_date' => '2026-02-10', 'memo' => 'Moved']))->toThrow(TaxPeriodFiledException::class)
        ->and($header->handle($taxed->fresh(), ['entry_date' => '2026-02-10', 'memo' => 'Reworded'])->memo)->toBe('Reworded');
});

it('refuses a void dated in the filed period and allows one dated after it', function () {
    $entry = filedPeriodPosted('2026-02-10', filedPeriodSale());
    ($this->fileQ1)();

    expect(fn () => app(JournalPoster::class)->void($entry->fresh(), CarbonImmutable::parse('2026-03-01')))->toThrow(TaxPeriodFiledException::class)
        ->and($entry->fresh()->isVoided())->toBeFalse()
        ->and(filedPeriodOwed())->toBe(500);

    app(JournalPoster::class)->void($entry->fresh());
    expect($entry->fresh()->isVoided())->toBeTrue()
        ->and(filedPeriodOwed())->toBe(500);
});

it('refuses to void a taxed document on a date in the filed period', function () {
    $contact = Contact::create(['display_name' => 'Vendor', 'is_vendor' => true]);
    $bill = app(SaveBill::class)->handle(['contact_id' => $contact->id, 'bill_date' => '2026-02-10', 'lines' => [
        ['account_id' => $this->expense->id, 'description' => 'Supplies', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id],
    ]]);
    app(BillPoster::class)->post($bill);
    ($this->fileQ1)();

    expect(fn () => app(BillPoster::class)->void($bill->fresh(), CarbonImmutable::parse('2026-03-01')))->toThrow(TaxPeriodFiledException::class);

    app(BillPoster::class)->void($bill->fresh());
    expect($bill->fresh()->voided_at)->not->toBeNull();
});

it('refuses to delete an entry that touches the filed tax, even one the return left out', function () {
    $entry = filedPeriodPosted('2026-02-10', [[$this->payable, 2000, 0], [$this->bank, 0, 2000]]);
    ($this->fileQ1)('GST-Q1', -2000);

    expect(fn () => app(TransactionDeleter::class)->delete($entry->fresh()))->toThrow(DeletionBlockedException::class)
        ->and(filedPeriodOwed())->toBe(-2000);
});

it('refuses to post an accrual reversal or a recurring entry that lands in the filed period', function () {
    $accrual = filedPeriodPosted('2026-04-30', filedPeriodSale());
    $schedule = app(SaveRecurringJournalEntry::class)->handle([
        'name' => 'Monthly', 'memo' => 'Monthly', 'frequency' => 'monthly', 'start_date' => '2026-03-15', 'day_of_month' => 15, 'end_type' => 'never',
        'lines' => [
            ['account_id' => $this->expense->id, 'debit_cents' => 1000, 'credit_cents' => 0],
            ['account_id' => $this->payable->id, 'debit_cents' => 0, 'credit_cents' => 1000],
        ],
    ]);
    ($this->fileQ1)();

    $reversal = app(ReverseJournalEntry::class)->handle($accrual, CarbonImmutable::parse('2026-03-31'));
    $recurring = app(RecurringJournalEntryGenerator::class)->generateOne($schedule);
    expect($recurring->entry_date->toDateString())->toBe('2026-03-15');

    expect(fn () => app(JournalPoster::class)->post($reversal))->toThrow(TaxPeriodFiledException::class)
        ->and(fn () => app(JournalPoster::class)->post($recurring->fresh()))->toThrow(TaxPeriodFiledException::class);
});

it('shows the refusal on the journal form and keeps the entry as it was', function () {
    $posted = filedPeriodPosted('2026-02-10', filedPeriodSale());
    $plain = filedPeriodPosted('2026-02-11', [[$this->expense, 1000, 0], [$this->bank, 0, 1000]]);
    ($this->fileQ1)();
    $this->actingAs(actAsCompanyOwner($this->company));

    Livewire::test('pages::journal.form', ['company' => $this->company])
        ->set('entryDate', '2026-02-20')
        ->set('lines.0.account_id', $this->expense->id)->set('lines.0.debit', '10.00')
        ->set('lines.1.account_id', $this->payable->id)->set('lines.1.credit', '10.00')
        ->call('postEntry')
        ->assertHasErrors('lines')
        ->assertSee($this->agency->name);

    Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $posted->fresh()])
        ->set('entryDate', '2026-04-20')
        ->call('saveChanges')
        ->assertHasErrors('lines');

    Livewire::test('pages::journal.form', ['company' => $this->company, 'entry' => $plain->fresh()])
        ->set('lines.0.account_id', $this->payable->id)
        ->call('saveChanges')
        ->assertHasErrors('lines');

    expect(filedPeriodOwed())->toBe(500)
        ->and($posted->fresh()->entry_date->toDateString())->toBe('2026-02-10')
        ->and($plain->fresh()->lines->pluck('account_id')->all())->toBe([$this->expense->id, $this->bank->id]);
});

it('refuses through the API with the filed tax period problem', function () {
    $posted = filedPeriodPosted('2026-02-10', filedPeriodSale());
    ($this->fileQ1)();

    $body = fn (string $date): array => ['entry_date' => $date, 'memo' => 'API', 'lines' => [
        ['account_id' => $this->expense->id, 'debit_cents' => 1000, 'credit_cents' => 0],
        ['account_id' => $this->payable->id, 'debit_cents' => 0, 'credit_cents' => 1000],
    ]];
    $entries = JournalEntry::query()->count();

    $this->postJson('/api/v1/journal-entries', [...$body('2026-02-20'), 'post' => true], $this->headers)
        ->assertStatus(422)->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, ProblemType::TaxPeriodFiled->value));
    $this->putJson("/api/v1/journal-entries/{$posted->id}", $body('2026-02-10'), $this->headers)
        ->assertStatus(422)->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, ProblemType::TaxPeriodFiled->value));

    expect(JournalEntry::query()->count())->toBe($entries)
        ->and(filedPeriodOwed())->toBe(500);
});

it('refuses a journal entry confirmed through MCP', function () {
    ($this->fileQ1)();
    config(['mcp.write_enabled' => true]);
    $this->company->forceFill(['settings' => ['mcp' => ['agentic_writes' => true]]])->save();
    bindMcpTenant($this->company);
    $entries = JournalEntry::query()->count();

    $proposed = (new ProposeJournalEntryTool)->handle(new Request(['entry_date' => '2026-02-20', 'lines' => [
        ['account' => $this->expense->id, 'debit' => '10.00'],
        ['account' => $this->payable->id, 'credit' => '10.00'],
    ]]));
    expect($proposed->isError())->toBeFalse();

    $confirmed = (new ConfirmProposalTool)->handle(new Request(['token' => McpWriteProposal::query()->firstOrFail()->idempotency_key]));

    expect($confirmed->isError())->toBeTrue()
        ->and((string) $confirmed->content())->toContain('nothing was written')->toContain($this->agency->name)
        ->and(JournalEntry::query()->count())->toBe($entries);
});

it('leaves an imported transaction out when it lands on the filed tax', function () {
    ($this->fileQ1)();
    $run = DataMigrationRun::withoutGlobalScopes()->create([
        'company_id' => $this->company->id, 'status' => DataMigrationStatus::InProgress, 'mode' => DataMigrationMode::FullHistory,
        'conversion_date' => CarbonImmutable::parse('2026-07-31'), 'current_step' => 1, 'step_results' => [], 'started_at' => now(),
    ]);
    $path = tempnam(sys_get_temp_dir(), 'gl').'.csv';
    file_put_contents($path, "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,General Journal,2026-02-01,1,,Taxed,{$this->bank->name},105.00,\n,,,,,,{$this->income->name},,100.00\n,,,,,,{$this->payable->name},,5.00\n"
        ."2,General Journal,2026-02-01,2,,Not taxed,{$this->bank->name},50.00,\n,,,,,,{$this->income->name},,50.00\n");

    $result = app(GeneralLedgerReplayImporter::class)->commit($path, new ImportContext(
        company: $this->company, run: $run, conversionDate: CarbonImmutable::parse('2026-07-31'), sourceFormat: 'csv',
    ));

    expect($result->summary['committed'])->toBe(1)
        ->and(collect($result->errors)->pluck('message')->implode(' '))->toContain($this->agency->name)
        ->and(filedPeriodOwed())->toBe(0);
});

it('still files, adjusts and voids a return', function () {
    filedPeriodPosted('2026-02-10', filedPeriodSale());

    $file = fn (string $no): TaxReturn => app(TaxReturnFiler::class)->file(app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => $this->agency->id, 'tax_return_no' => $no, 'period_start' => '2026-01-01', 'period_end' => '2026-03-31',
        'adjustments' => [['kind' => TaxReturnAdjustmentKind::Other->value, 'account_id' => $this->income->id, 'amount_cents' => -50]],
    ]));

    $first = $file('GST-A');
    expect($first->adjustment_journal_entry_id)->not->toBeNull()->and(filedPeriodOwed())->toBe(450);

    app(TaxReturnFiler::class)->void($first, 'Refile');
    expect(filedPeriodOwed())->toBe(500);

    $file('GST-B');
    expect(filedPeriodOwed())->toBe(450);
});

it('still pays and refunds a return on a date in a filed period, and undoes the payment there', function (TaxReturnPaymentDirection $direction) {
    $return = ($this->fileQ1)();
    $payment = TaxReturnPayment::create([
        'tax_return_id' => $return->id, 'payment_no' => 'TRP-1', 'payment_date' => '2026-03-20', 'direction' => $direction->value,
        'bank_account_id' => $this->bank->id, 'net_amount_cents' => 5000, 'interest_cents' => 100,
        'interest_account_id' => $direction === TaxReturnPaymentDirection::Outgoing ? $this->expense->id : $this->income->id,
    ]);

    app(TaxReturnPaymentPoster::class)->post($payment);
    expect(abs(filedPeriodOwed()))->toBe(5000);

    app(TaxReturnPaymentPoster::class)->void($payment->fresh(), CarbonImmutable::parse('2026-03-21'));
    expect(filedPeriodOwed())->toBe(0);
})->with([TaxReturnPaymentDirection::Outgoing, TaxReturnPaymentDirection::Incoming]);

it('still takes the opening balance entry in a filed period', function () {
    ($this->fileQ1)();
    $state = OpeningBalanceState::query()->firstOrCreate(['company_id' => $this->company->id], ['as_of_date' => '2026-01-31']);

    $entry = JournalEntry::create([
        'entry_no' => 'JE-OPEN', 'entry_date' => '2026-01-31', 'memo' => 'Opening balances',
        'source_type' => OpeningBalanceState::class, 'source_id' => $state->id,
    ]);
    $entry->lines()->create(['account_id' => $this->bank->id, 'debit_cents' => 900, 'credit_cents' => 0, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => $this->payable->id, 'debit_cents' => 0, 'credit_cents' => 900, 'line_order' => 1]);

    expect(app(JournalPoster::class)->post($entry->refresh())->isPosted())->toBeTrue();
});

it('still records a payment to the agency made by cheque, expense, deposit or bank feed', function (string $how) {
    ($this->fileQ1)();
    $vendor = Contact::create(['display_name' => 'Receiver General', 'is_vendor' => true]);
    $paid = [['account_id' => $this->payable->id, 'description' => 'GST owing', 'amount_cents' => 40000], ['account_id' => $this->expense->id, 'description' => 'Interest', 'amount_cents' => 1234]];

    match ($how) {
        'cheque' => app(ChequePoster::class)->post(app(SaveCheque::class)->handle([
            'bank_account_id' => $this->bank->id, 'cheque_no' => '900', 'cheque_date' => '2026-03-20', 'payee_contact_id' => $vendor->id, 'lines' => $paid,
        ])),
        'expense' => app(ExpensePoster::class)->post(app(SaveExpense::class)->handle([
            'payment_account_id' => $this->bank->id, 'expense_date' => '2026-03-20', 'payee_contact_id' => $vendor->id, 'lines' => $paid,
        ])),
        'deposit' => app(DepositPoster::class)->post(app(SaveDeposit::class)->handle([
            'bank_account_id' => $this->bank->id, 'deposit_date' => '2026-03-20', 'lines' => [
                ['account_id' => $this->payable->id, 'description' => 'GST refund', 'amount_cents' => 40000],
                ['account_id' => $this->income->id, 'description' => 'Refund interest', 'amount_cents' => 567],
            ],
        ])),
        'bank feed' => app(AddStatementLineEntry::class)->handle(filedPeriodStatementLine(-40000), (int) $this->payable->id),
    };

    expect(abs(filedPeriodOwed()))->toBe(40000)
        ->and(app(ReportCalculator::class)->salesTaxForAgency($this->agency, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-03-31')))
        ->toBe(['collected' => 0, 'paid' => 0, 'net' => 0]);
})->with(['cheque', 'expense', 'deposit', 'bank feed']);

it('still corrects a payment cheque dated in a filed period, but not into one with tax on it', function () {
    $vendor = Contact::create(['display_name' => 'Receiver General', 'is_vendor' => true]);
    $data = fn (array $lines): array => ['bank_account_id' => $this->bank->id, 'cheque_no' => '901', 'cheque_date' => '2026-03-20', 'payee_contact_id' => $vendor->id, 'lines' => $lines];
    $tax = ['account_id' => $this->payable->id, 'description' => 'GST owing', 'amount_cents' => 40000];
    $cheque = app(SaveCheque::class)->handle($data([$tax, ['account_id' => $this->expense->id, 'description' => 'Interest', 'amount_cents' => 1234]]));
    app(ChequePoster::class)->post($cheque);
    // Nothing owing yet, so the payment is the whole difference.
    ($this->fileQ1)(accepting: -40000);
    $edit = fn (array $lines) => DB::transaction(fn () => app(ChequePoster::class)->repost(app(SaveCheque::class)->handle($data($lines), $cheque->fresh())));

    // Less interest, then nothing left on the payable account at all.
    $edit([$tax, ['account_id' => $this->expense->id, 'description' => 'Interest', 'amount_cents' => 1200]]);
    expect(filedPeriodOwed())->toBe(-40000);

    expect(fn () => $edit([$tax, ['account_id' => $this->expense->id, 'description' => 'Courier', 'amount_cents' => 1200, 'tax_code_id' => $this->gst->id]]))->toThrow(TaxPeriodFiledException::class)
        ->and(filedPeriodOwed())->toBe(-40000);

    $edit([['account_id' => $this->expense->id, 'description' => 'Something else', 'amount_cents' => 41200]]);
    expect(filedPeriodOwed())->toBe(0);
});

it('refuses a bill line or a hand-entered deposit line that the filed return would count', function () {
    ($this->fileQ1)();
    $vendor = Contact::create(['display_name' => 'Customs broker', 'is_vendor' => true]);
    $bill = app(SaveBill::class)->handle(['contact_id' => $vendor->id, 'bill_date' => '2026-02-10', 'lines' => [
        ['account_id' => $this->payable->id, 'description' => 'GST on imports', 'quantity' => '1', 'unit_price_cents' => 5000],
    ]]);
    $deposit = app(SaveDeposit::class)->handle(['bank_account_id' => $this->bank->id, 'deposit_date' => '2026-02-10', 'lines' => [
        ['account_id' => $this->income->id, 'description' => 'Sales', 'amount_cents' => 10000],
        ['account_id' => $this->payable->id, 'description' => 'GST on sales', 'amount_cents' => 500],
    ]]);

    expect(fn () => app(BillPoster::class)->post($bill))->toThrow(TaxPeriodFiledException::class)
        ->and(fn () => app(DepositPoster::class)->post($deposit))->toThrow(TaxPeriodFiledException::class)
        ->and(filedPeriodOwed())->toBe(0);
});

/** A bank statement line waiting to be added, as a feed leaves it. */
function filedPeriodStatementLine(int $cents): BankStatementLine
{
    $test = test();
    $import = BankStatementImport::factory()->create(['company_id' => $test->company->id, 'account_id' => $test->bank->id]);

    return BankStatementLine::factory()->create([
        'company_id' => $test->company->id, 'bank_statement_import_id' => $import->id, 'account_id' => $test->bank->id,
        'txn_date' => '2026-03-20', 'description' => 'GST REMITTANCE', 'amount_cents' => $cents,
    ]);
}
