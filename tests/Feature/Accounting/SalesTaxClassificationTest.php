<?php

use App\Actions\Banking\SaveCheque;
use App\Actions\Banking\SaveDeposit;
use App\Actions\Purchasing\SaveExpense;
use App\Enums\AccountSubtype;
use App\Enums\TaxReturnPaymentDirection;
use App\Enums\TaxReturnStatus;
use App\Models\Account;
use App\Models\BankStatementImport;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\CreditMemo;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\OpeningBalanceState;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\TaxReturnPayment;
use App\Models\VendorCredit;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\TaxReturnPaymentPoster;
use App\Services\Reporting\ReportCalculator;
use App\Services\Tax\TaxReturnCalculator;
use Carbon\CarbonImmutable;

/**
 * Which bucket each movement on an agency's payable account lands in. Only
 * Collected and Paid are tax; a payment to the agency, a filed return's own
 * adjustment entry and the opening balance move the account too, but a return
 * (and the Sales Tax report) must never count them.
 */
beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $this->gst = TaxCode::where('code', 'GST')->firstOrFail();
    $this->agency = $this->gst->agency;
    $this->payable = $this->agency->payableAccount;
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/**
 * Post an entry with the given source and legs. The header date is passed as a
 * Carbon instance, the way the document posters write it.
 *
 * @param  list<array{0: Account, 1: int, 2: int}>  $legs  [account, debit, credit]
 */
function stcEntry(?string $sourceType, array $legs, string $date = '2026-08-15'): JournalEntry
{
    $entry = JournalEntry::create([
        'entry_no' => 'JE-'.uniqid(),
        'entry_date' => CarbonImmutable::parse($date),
        'memo' => 'Test',
    ]);

    foreach ($legs as $i => [$account, $debit, $credit]) {
        $entry->lines()->create([
            'account_id' => $account->id,
            'debit_cents' => $debit,
            'credit_cents' => $credit,
            'line_order' => $i,
        ]);
    }

    $entry = app(JournalPoster::class)->post($entry->refresh());

    // A document source points at a (here, absent) record, so it is named once
    // the entry is posted: posting looks for the document. A QuickBooks replay
    // carries only the 'qbd_import' marker, never an id.
    $entry->forceFill([
        'source_type' => $sourceType,
        'source_id' => $sourceType !== null && class_exists($sourceType) ? 999999 : null,
    ])->saveQuietly();

    return $entry;
}

/**
 * @return array<string, int> bucket => summed amount_cents, for August
 */
function stcBuckets(): array
{
    return app(ReportCalculator::class)
        ->salesTaxLines(test()->agency, CarbonImmutable::parse('2026-08-01'), CarbonImmutable::parse('2026-08-31'))
        ->groupBy('bucket')
        ->map(fn ($lines) => (int) $lines->sum('amount_cents'))
        ->all();
}

it('treats a journal entry paying the agency from the bank as a payment', function () {
    stcEntry(null, [[$this->payable, 50000, 0], [$this->bank, 0, 50000]]);

    expect(stcBuckets())->toBe(['payment' => 50000]);
});

it('treats a QuickBooks-imported remittance as a payment', function () {
    stcEntry('qbd_import', [[$this->payable, 50000, 0], [$this->bank, 0, 50000]]);

    expect(stcBuckets())->toBe(['payment' => 50000]);
});

it('keeps the tax on an imported purchase as an input tax credit', function () {
    // An imported cheque carries its tax as an ordinary body line on the payable
    // account, beside the expense — a purchase, not a remittance.
    stcEntry('qbd_import', [[$this->expense, 10000, 0], [$this->payable, 500, 0], [$this->bank, 0, 10500]]);

    expect(stcBuckets())->toBe(['paid' => 500]);
});

it('treats a cheque coded straight to the payable account as a payment', function () {
    $cheque = Cheque::create([
        'bank_account_id' => $this->bank->id,
        'cheque_no' => '2001',
        'cheque_date' => '2026-08-15',
        'payee_name' => 'Receiver General',
    ]);
    $cheque->lines()->create(['account_id' => $this->payable->id, 'amount_cents' => 50000, 'tax_cents' => 0, 'line_order' => 0]);
    app(ChequePoster::class)->post($cheque);

    expect(stcBuckets())->toBe(['payment' => 50000]);
});

it('keeps the input tax credit on an ordinary cheque as paid', function () {
    $cheque = Cheque::create([
        'bank_account_id' => $this->bank->id,
        'cheque_no' => '2002',
        'cheque_date' => '2026-08-15',
        'payee_name' => 'Office Depot',
    ]);
    $cheque->lines()->create([
        'account_id' => $this->expense->id,
        'amount_cents' => 10000,
        'tax_code_id' => $this->gst->id,
        'tax_cents' => $this->gst->taxFor(10000),
        'line_order' => 0,
    ]);
    app(ChequePoster::class)->post($cheque);

    expect(stcBuckets())->toBe(['paid' => 500]);
});

it('treats a recorded tax payment, and its void, as payments', function () {
    $return = TaxReturn::create([
        'tax_agency_id' => $this->agency->id,
        'tax_return_no' => 'TR-PAY',
        'period_start' => '2026-07-01',
        'period_end' => '2026-07-31',
        'status' => TaxReturnStatus::Filed,
    ]);
    $payment = TaxReturnPayment::create([
        'tax_return_id' => $return->id,
        'payment_no' => 'TRP-001',
        'payment_date' => '2026-08-15',
        'direction' => TaxReturnPaymentDirection::Outgoing->value,
        'bank_account_id' => $this->bank->id,
        'net_amount_cents' => 50000,
    ]);
    app(TaxReturnPaymentPoster::class)->post($payment);

    expect(stcBuckets())->toBe(['payment' => 50000]);

    app(TaxReturnPaymentPoster::class)->void($payment->fresh(), CarbonImmutable::parse('2026-08-20'));

    expect(stcBuckets())->toBe(['payment' => 0]);
});

it('lowers collected for credit-memo tax and lowers paid for vendor-credit tax', function () {
    stcEntry(CreditMemo::class, [[$this->income, 10000, 0], [$this->payable, 500, 0], [$this->bank, 0, 10500]]);
    stcEntry(VendorCredit::class, [[$this->bank, 5250, 0], [$this->expense, 0, 5000], [$this->payable, 0, 250]]);

    expect(stcBuckets())->toBe(['collected' => -500, 'paid' => -250]);
});

it('classifies an expense by document, not polarity', function () {
    stcEntry(Expense::class, [[$this->expense, 10000, 0], [$this->payable, 500, 0], [$this->bank, 0, 10500]]);

    expect(stcBuckets())->toBe(['paid' => 500]);
});

it('keeps the opening-balance entry and a filed return’s adjustments off the return', function () {
    stcEntry(OpeningBalanceState::class, [[$this->income, 30000, 0], [$this->payable, 0, 30000]]);
    stcEntry(TaxReturn::class, [[$this->payable, 1000, 0], [$this->income, 0, 1000]]);

    expect(stcBuckets())->toBe(['opening' => 30000, 'adjustment' => -1000]);

    expect(app(ReportCalculator::class)->salesTaxForAgency($this->agency, CarbonImmutable::parse('2026-08-01'), CarbonImmutable::parse('2026-08-31')))
        ->toBe(['collected' => 0, 'paid' => 0, 'net' => 0]);
});

it('counts only collected and paid in the agency totals', function () {
    stcEntry(null, [[$this->bank, 10500, 0], [$this->income, 0, 10000], [$this->payable, 0, 500]]);
    stcEntry(null, [[$this->payable, 20000, 0], [$this->bank, 0, 20000]]);

    expect(app(ReportCalculator::class)->salesTaxForAgency($this->agency, CarbonImmutable::parse('2026-08-01'), CarbonImmutable::parse('2026-08-31')))
        ->toBe(['collected' => 500, 'paid' => 0, 'net' => 500]);
});

it('includes lines dated on the first and last day of the period', function () {
    stcEntry(null, [[$this->income, 1000, 0], [$this->payable, 0, 1000]], '2026-08-01');
    stcEntry(null, [[$this->income, 2000, 0], [$this->payable, 0, 2000]], '2026-08-31');
    stcEntry(null, [[$this->income, 4000, 0], [$this->payable, 0, 4000]], '2026-09-01');

    expect(stcBuckets())->toBe(['collected' => 3000]);
});

it('takes a voided manual entry back out of the bucket it went into', function () {
    // Tax keyed straight onto the payable account: a credit is collected, a
    // debit an input tax credit.
    $credit = stcEntry(null, [[$this->expense, 5000, 0], [$this->payable, 0, 5000]], '2026-08-10');
    $debit = stcEntry(null, [[$this->payable, 3000, 0], [$this->expense, 0, 3000]], '2026-08-12');

    expect(stcBuckets())->toBe(['collected' => 5000, 'paid' => 3000]);

    // Each reversal lands on the other side of the account, and still belongs
    // to the bucket of the line it reverses.
    app(JournalPoster::class)->void($credit, CarbonImmutable::parse('2026-08-20'));
    app(JournalPoster::class)->void($debit, CarbonImmutable::parse('2026-08-21'));

    $lines = app(ReportCalculator::class)
        ->salesTaxLines($this->agency, CarbonImmutable::parse('2026-08-01'), CarbonImmutable::parse('2026-08-31'))
        ->map(fn (array $line) => [$line['bucket'], $line['amount_cents'], $line['balance_effect_cents'], $line['is_reversal']])
        ->all();

    expect($lines)->toBe([
        ['collected', 5000, 5000, false],
        ['paid', 3000, -3000, false],
        ['collected', -5000, -5000, true],
        ['paid', -3000, 3000, true],
    ])
        ->and(stcBuckets())->toBe(['collected' => 0, 'paid' => 0])
        ->and(app(ReportCalculator::class)->salesTaxForAgency($this->agency, CarbonImmutable::parse('2026-08-01'), CarbonImmutable::parse('2026-08-31')))
        ->toBe(['collected' => 0, 'paid' => 0, 'net' => 0]);
});

/**
 * Post a cheque or an expense on 20 August.
 *
 * @param  list<array<string, mixed>>  $lines
 */
function stcPaid(string $kind, array $lines): JournalEntry
{
    return $kind === 'cheque'
        ? app(ChequePoster::class)->post(app(SaveCheque::class)->handle([
            'bank_account_id' => test()->bank->id, 'cheque_no' => '3001', 'cheque_date' => '2026-08-20', 'payee_name' => 'Receiver General', 'lines' => $lines,
        ]))
        : app(ExpensePoster::class)->post(app(SaveExpense::class)->handle([
            'payment_account_id' => test()->bank->id, 'expense_date' => '2026-08-20', 'payee_name' => 'Receiver General', 'lines' => $lines,
        ]));
}

it('counts a payment to the agency as a payment when interest or a penalty is paid with it', function (string $kind, int $tax, int $extra) {
    $entry = stcPaid($kind, [
        ['account_id' => $this->payable->id, 'description' => 'GST owing', 'amount_cents' => $tax],
        ['account_id' => $this->expense->id, 'description' => 'Interest and penalty', 'amount_cents' => $extra],
    ]);

    expect(stcBuckets())->toBe(['payment' => $tax]);

    $figures = app(TaxReturnCalculator::class)->calculate($this->agency, CarbonImmutable::parse('2026-08-01'), CarbonImmutable::parse('2026-08-31'));
    expect($figures->paidCents)->toBe(0)
        ->and($figures->reconciliation['payments_cents'])->toBe(-$tax);

    // Its void is the same payment taken back.
    app(JournalPoster::class)->void($entry->fresh(), CarbonImmutable::parse('2026-08-25'));
    expect(stcBuckets())->toBe(['payment' => 0]);
})->with(['cheque', 'expense'])->with([
    'a little interest' => [100000, 1234],
    'a penalty larger than the tax' => [3000, 25000],
]);

it('tells the tax on a taxed line from a payment coded straight to the account on the same document', function (string $kind) {
    stcPaid($kind, [
        ['account_id' => $this->payable->id, 'description' => 'GST owing', 'amount_cents' => 40000],
        ['account_id' => $this->expense->id, 'description' => 'Courier', 'amount_cents' => 2000, 'tax_code_id' => $this->gst->id],
    ]);

    expect(stcBuckets())->toBe(['payment' => 40000, 'paid' => 100]);
})->with(['cheque', 'expense']);

it('counts a refund deposited with its interest as a refund, and tax typed on a sale as tax', function () {
    $deposit = fn (array $lines) => app(DepositPoster::class)->post(app(SaveDeposit::class)->handle([
        'bank_account_id' => $this->bank->id, 'deposit_date' => '2026-08-25', 'lines' => $lines,
    ]));

    $deposit([
        ['account_id' => $this->payable->id, 'description' => 'GST refund', 'amount_cents' => 30000],
        ['account_id' => $this->income->id, 'description' => 'Refund interest', 'amount_cents' => 567],
    ]);
    expect(stcBuckets())->toBe(['payment' => -30000]);

    // A deposit has no tax codes, so tax on a sale can only be typed in.
    $deposit([
        ['account_id' => $this->income->id, 'description' => 'Market sales', 'amount_cents' => 10000],
        ['account_id' => $this->payable->id, 'description' => 'GST', 'amount_cents' => 500],
    ]);
    expect(stcBuckets())->toBe(['payment' => -30000, 'collected' => 500]);
});

it('counts a journal entry that pays the agency with interest as a payment, and typed tax as tax', function () {
    stcEntry(null, [[$this->payable, 100000, 0], [$this->expense, 1234, 0], [$this->bank, 0, 101234]]);
    expect(stcBuckets())->toBe(['payment' => 100000]);

    // A purchase with its tax, and an adjustment with no money in it.
    stcEntry(null, [[$this->expense, 10000, 0], [$this->payable, 500, 0], [$this->bank, 0, 10500]]);
    stcEntry(null, [[$this->expense, 7000, 0], [$this->payable, 0, 7000]]);
    expect(stcBuckets())->toBe(['payment' => 100000, 'paid' => 500, 'collected' => 7000]);
});

it('counts a journal line tagged with a tax code as tax however large it is', function () {
    // GST paid to a customs broker: the tax is on the goods, not on the fee beside it.
    $entry = JournalEntry::create(['entry_no' => 'JE-CUSTOMS', 'entry_date' => '2026-08-15', 'memo' => 'Customs']);
    $entry->lines()->create(['account_id' => $this->payable->id, 'debit_cents' => 50000, 'credit_cents' => 0, 'tax_code_id' => $this->gst->id, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => $this->expense->id, 'debit_cents' => 7500, 'credit_cents' => 0, 'line_order' => 1]);
    $entry->lines()->create(['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 57500, 'line_order' => 2]);
    app(JournalPoster::class)->post($entry->refresh());

    expect(stcBuckets())->toBe(['paid' => 50000]);
});

it('treats a bank-feed entry coded to the payable account as a payment', function () {
    stcEntry(BankStatementImport::class, [[$this->payable, 50000, 0], [$this->bank, 0, 50000]]);

    expect(stcBuckets())->toBe(['payment' => 50000]);
});

it('keeps the tax on an imported cheque that was made into a cheque here', function () {
    $cheque = Cheque::create(['bank_account_id' => $this->bank->id, 'cheque_no' => '77', 'cheque_date' => '2026-08-15', 'payee_name' => 'Supplier']);
    $cheque->lines()->create(['account_id' => $this->expense->id, 'amount_cents' => 10000, 'tax_cents' => 0, 'line_order' => 0]);
    $cheque->lines()->create(['account_id' => $this->payable->id, 'amount_cents' => 500, 'tax_cents' => 0, 'line_order' => 1]);

    $entry = stcEntry('qbd_import', [[$this->expense, 10000, 0], [$this->payable, 500, 0], [$this->bank, 0, 10500]]);
    $entry->forceFill(['source_type' => Cheque::class, 'source_id' => $cheque->id, 'source_external_id' => 'hash-77'])->saveQuietly();

    expect(stcBuckets())->toBe(['paid' => 500]);
});
