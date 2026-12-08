<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\MergeAccounts;
use App\Actions\Accounting\SaveAccount;
use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\MasterData\SaveTaxAgency;
use App\Actions\Tax\SaveTaxReturn;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\BillType;
use App\Enums\Country;
use App\Enums\FlatRateTreatment;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Services\Posting\BillPoster;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\TaxCalculator;
use App\Services\Reporting\ReportCalculator;
use App\Services\Tax\FlatRateFigures;
use App\Services\Tax\FlatRateSchemeCalculator;
use App\Services\Tax\TaxReturnCalculator;
use App\Services\Tax\TaxReturnFigures;
use App\Services\Tax\TaxReturnFiler;
use App\Services\Tax\VatDocumentValues;
use App\Services\Tax\VatReturnBoxes;
use App\Services\Tax\VatReturnCalculator;
use App\Support\Tax\FlatRateScheme;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/*
|--------------------------------------------------------------------------
| UK VAT Flat Rate Scheme (issue #323)
|--------------------------------------------------------------------------
|
| A business on HMRC's Flat Rate Scheme charges 20% VAT on its invoices but
| owes HMRC a flat percentage of its VAT-inclusive turnover, and reclaims no
| input VAT. The worked example from the issue runs through the file:
|
|   £10,000.00 + £2,000.00 VAT = £12,000.00 gross
|   at 16.5% the VAT owed is £1,980.00, and the £20.00 kept is income.
|
| Rules checked against VAT Notice 733, VAT Notice 700/12 §4.1 and BIM31585.
|
*/

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::UnitedKingdom)->create([
        'name' => 'Flat Rate Ltd',
        'address_region' => 'ENG',
    ]);
    app()->instance('current_company', $this->company);

    $this->customer = Contact::create(['display_name' => 'Customer Ltd', 'is_customer' => true]);
    $this->vendor = Contact::create(['display_name' => 'Supplier Ltd', 'is_vendor' => true]);

    $this->income = Account::query()->where('code', '4000')->firstOrFail();
    $this->expenseAccount = Account::query()->where('code', '6040')->firstOrFail();
    $this->bank = Account::query()->where('code', '1000')->firstOrFail();

    $this->standard = TaxCode::where('code', 'VAT')->firstOrFail();
    $this->zero = TaxCode::where('code', 'ZR')->firstOrFail();
    $this->exempt = TaxCode::where('code', 'EX')->firstOrFail();
    $this->agency = $this->standard->agency;
    $this->payable = $this->agency->payableAccount;

    $this->start = CarbonImmutable::parse('2026-01-01');
    $this->end = CarbonImmutable::parse('2026-03-31');
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/**
 * Put the agency on the scheme through the shared action, as the settings page
 * and the API do.
 *
 * @param  list<array{from: string, basis_points: int}>  $rates
 */
function frsJoinScheme(array $rates = [['from' => '2025-04-01', 'basis_points' => 1650]], ?string $leftOn = null): TaxAgency
{
    $agency = app(SaveTaxAgency::class)->handle([
        'name' => test()->agency->name,
        'flat_rate_scheme' => ['rates' => $rates, 'left_on' => $leftOn],
    ], test()->agency);

    test()->agency = $agency->fresh();

    return test()->agency;
}

/**
 * @param  list<array{0: int, 1: ?TaxCode}>  $lines  [net pence, tax code]
 */
function frsDocumentLines(array $lines, Account $account): array
{
    $calculator = app(TaxCalculator::class);

    return array_map(function (array $line, int $order) use ($calculator, $account) {
        [$net, $code] = $line;
        $totals = $calculator->line('1', $net, $code);

        return [
            'account_id' => $account->id,
            'description' => 'Line '.($order + 1),
            'quantity' => '1',
            'unit_price_cents' => $net,
            'tax_code_id' => $code?->id,
            'line_subtotal_cents' => $totals['subtotal_cents'],
            'line_tax_cents' => $totals['tax_cents'],
            'line_total_cents' => $totals['total_cents'],
            'line_order' => $order,
        ];
    }, $lines, array_keys($lines));
}

/**
 * @param  list<array{0: int, 1: ?TaxCode}>  $lines
 */
function frsInvoice(string $date, array $lines, array $attributes = []): Invoice
{
    $invoice = Invoice::create([
        'contact_id' => test()->customer->id,
        'invoice_no' => 'INV-'.uniqid(),
        'invoice_date' => $date,
        'due_date' => $date,
        ...$attributes,
    ]);

    foreach (frsDocumentLines($lines, test()->income) as $line) {
        $invoice->lines()->create($line);
    }

    app(InvoicePoster::class)->post($invoice);

    return $invoice->fresh();
}

/**
 * @param  list<array{0: int, 1: ?TaxCode}>  $lines
 */
function frsBill(string $date, array $lines): Bill
{
    $bill = Bill::create([
        'contact_id' => test()->vendor->id,
        'bill_type' => BillType::Vendor->value,
        'bill_no' => 'B-'.uniqid(),
        'bill_date' => $date,
        'due_date' => $date,
    ]);

    foreach (frsDocumentLines($lines, test()->expenseAccount) as $line) {
        $bill->lines()->create($line);
    }

    app(BillPoster::class)->post($bill);

    return $bill->fresh();
}

/**
 * @param  list<array{0: int, 1: ?TaxCode}>  $lines
 */
function frsCreditMemo(string $date, array $lines): CreditMemo
{
    $memo = CreditMemo::create([
        'contact_id' => test()->customer->id,
        'credit_memo_no' => 'CM-'.uniqid(),
        'credit_memo_date' => $date,
    ]);

    foreach (frsDocumentLines($lines, test()->income) as $line) {
        $memo->lines()->create($line);
    }

    app(CreditMemoPoster::class)->post($memo);

    return $memo->fresh();
}

/**
 * A manual journal entry.
 *
 * @param  list<array{0: Account, 1: int, 2: int}>  $legs  [account, debit, credit]
 */
function frsJournal(string $date, array $legs): JournalEntry
{
    $entry = app(SaveJournalEntry::class)->handle([
        'entry_date' => $date,
        'memo' => 'Manual VAT entry',
        'lines' => array_map(fn (array $leg) => [
            'account_id' => $leg[0]->id,
            'debit_cents' => $leg[1],
            'credit_cents' => $leg[2],
        ], $legs),
    ]);

    return app(JournalPoster::class)->post($entry);
}

/**
 * @param  int[]  $outside  journal lines ticked "outside the scheme"
 * @param  int[]  $excluded  journal lines left off the return
 */
function frsFigures(array $outside = [], array $excluded = [], ?CarbonImmutable $start = null, ?CarbonImmutable $end = null): TaxReturnFigures
{
    return app(TaxReturnCalculator::class)->calculate(
        test()->agency,
        $start ?? test()->start,
        $end ?? test()->end,
        $excluded,
        [],
        $outside,
    );
}

function frsBoxes(TaxReturnFigures $figures, ?CarbonImmutable $start = null, ?CarbonImmutable $end = null): VatReturnBoxes
{
    $boxes = app(VatReturnCalculator::class)->fromFigures($figures, test()->agency, $start ?? test()->start, $end ?? test()->end);

    // The invariant every return keeps, in or out of the scheme.
    expect($boxes->box5)->toBe($figures->netCents);

    return $boxes;
}

/**
 * The VAT account line a document posted, as the return lists it.
 */
function frsLineIdFor(TaxReturnFigures $figures, string $sourceType, int $sourceId): int
{
    return (int) $figures->returnLines()
        ->first(fn (array $line) => $line['source_type'] === $sourceType && (int) $line['source_id'] === $sourceId)['journal_line_id'];
}

/**
 * @param  int[]  $outside
 */
function frsDraft(array $outside = [], string $start = '2026-01-01', string $end = '2026-03-31'): TaxReturn
{
    return app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => test()->agency->id,
        'period_start' => $start,
        'period_end' => $end,
        'outside_scheme_journal_line_ids' => $outside,
    ]);
}

function frsBalance(Account $account, string $asOf = '2026-03-31'): int
{
    return app(ReportCalculator::class)->balanceAsOf($account->fresh(), CarbonImmutable::parse($asOf));
}

/*
|--------------------------------------------------------------------------
| 1. The issue's example
|--------------------------------------------------------------------------
*/

it('owes the flat rate on VAT-inclusive turnover: £12,000 at 16.5% is £1,980', function () {
    frsJoinScheme();
    frsInvoice('2026-02-10', [[1000000, $this->standard]]);

    $figures = frsFigures();
    $flatRate = $figures->flatRate;

    expect($flatRate)->toBeInstanceOf(FlatRateFigures::class)
        ->and($flatRate->turnoverCents())->toBe(1200000)
        ->and($flatRate->flatRateVatCents())->toBe(198000)
        ->and($flatRate->vatChargedCents())->toBe(200000)
        ->and($flatRate->inputVatNotReclaimedCents())->toBe(0)
        ->and($flatRate->effectOnNetCents())->toBe(-2000)
        ->and($flatRate->coversWholePeriod())->toBeTrue()
        ->and($flatRate->segments)->toHaveCount(1)
        ->and($flatRate->segments[0])->toMatchArray(['from' => '2026-01-01', 'to' => '2026-03-31', 'basis_points' => 1650]);

    // The ledger still holds the £2,000 charged; the scheme's effect is the
    // difference, and it reaches the net owing.
    expect($figures->collectedCents)->toBe(200000)
        ->and($figures->paidCents)->toBe(0)
        ->and($figures->netCents)->toBe(198000)
        ->and($figures->reconciliation['return_flat_rate_cents'])->toBe(-2000)
        ->and($figures->reconciliation['return_net_cents'])->toBe(198000)
        ->and($figures->reconciliation['to_post_cents'])->toBe(-2000)
        ->and($figures->differenceCents())->toBe(0);

    $boxes = frsBoxes($figures);

    expect($boxes->box1)->toBe(198000)
        ->and($boxes->box3)->toBe(198000)
        ->and($boxes->box4)->toBe(0)
        ->and($boxes->box5)->toBe(198000)
        ->and($boxes->box6)->toBe(1200000)
        ->and($boxes->box7)->toBe(0);

    // The VAT Return report's entry point agrees.
    expect(app(VatReturnCalculator::class)->forPeriod($this->agency, $this->start, $this->end)->toArray())
        ->toBe($boxes->toArray());
});

it('posts the £20 kept to income when the return is filed, leaving VAT Payable at Box 5', function () {
    frsJoinScheme();
    frsInvoice('2026-02-10', [[1000000, $this->standard]]);

    $draft = frsDraft();

    expect($draft->net_cents)->toBe(198000)
        ->and($draft->collected_cents)->toBe(200000)
        ->and($draft->flat_rate)->toBeNull()
        ->and($draft->frozenFlatRate())->toBeNull();

    $expected = frsFigures()->flatRate->toArray();
    $filed = app(TaxReturnFiler::class)->file($draft);

    expect($filed->status)->toBe(TaxReturnStatus::Filed)
        ->and($filed->net_cents)->toBe(198000)
        ->and($filed->reconciliation['difference_cents'])->toBe(0)
        ->and($filed->reconciliation['accepted_difference_cents'])->toBe(0)
        ->and($filed->reconciliation['return_flat_rate_cents'])->toBe(-2000)
        ->and($filed->vat_boxes)->toBe([
            'box1' => 198000, 'box2' => 0, 'box3' => 198000, 'box4' => 0, 'box5' => 198000,
            'box6' => 1200000, 'box7' => 0, 'box8' => 0, 'box9' => 0,
        ])
        ->and($filed->flat_rate)->toEqual($expected)
        ->and($filed->flat_rate['turnover_cents'])->toBe(1200000)
        ->and($filed->flat_rate['flat_rate_vat_cents'])->toBe(198000)
        ->and($filed->flat_rate['segments'][0]['basis_points'])->toBe(1650);

    // DR VAT Payable £20 / CR flat rate income £20, dated the period end.
    $entry = $filed->adjustmentJournalEntry;

    expect($entry)->not->toBeNull()
        ->and($entry->is_posted)->toBeTrue()
        ->and($entry->entry_date->toDateString())->toBe('2026-03-31')
        ->and($entry->source_type)->toBe(TaxReturn::class)
        ->and($entry->lines)->toHaveCount(2)
        ->and((int) $entry->lines->firstWhere('account_id', $this->payable->id)->debit_cents)->toBe(2000)
        ->and((int) $entry->lines->firstWhere('account_id', $this->agency->flat_rate_income_account_id)->credit_cents)->toBe(2000);

    expect(frsBalance($this->payable))->toBe(198000)
        ->and(frsBalance($this->agency->flatRateIncomeAccount))->toBe(2000);

    // The frozen record reads back as figures, and survives a later change of rate.
    frsJoinScheme([['from' => '2025-04-01', 'basis_points' => 1250]]);
    $reread = $filed->fresh();

    expect($reread->frozenFlatRate()->flatRateVatCents())->toBe(198000)
        ->and($reread->frozenFlatRate()->toArray())->toEqual($expected)
        ->and(app(VatReturnCalculator::class)->forReturn($reread)->box1)->toBe(198000);

    $audit = AccountingAuditLog::query()->where('action', 'tax_return.filed')->where('auditable_id', $filed->id)->firstOrFail();

    expect($audit->payload['flat_rate']['flat_rate_vat_cents'])->toBe(198000)
        ->and($audit->payload['net_cents'])->toBe(198000);
});

/*
|--------------------------------------------------------------------------
| 2. The accounts (BIM31585)
|--------------------------------------------------------------------------
*/

it('shows turnover net of flat rate VAT in the accounts: £84,000 gross at 6% is £78,960', function () {
    frsJoinScheme([['from' => '2025-04-01', 'basis_points' => 600]]);
    frsInvoice('2026-01-20', [[7000000, $this->standard]]);

    $figures = frsFigures();

    expect($figures->flatRate->turnoverCents())->toBe(8400000)
        ->and($figures->flatRate->flatRateVatCents())->toBe(504000)
        ->and(frsBoxes($figures)->box1)->toBe(504000);

    app(TaxReturnFiler::class)->file(frsDraft());

    $revenue = app(ReportCalculator::class)->totalForType($this->company, AccountType::Income, $this->start, $this->end);

    expect($revenue)->toBe(7896000)
        ->and(frsBalance($this->payable))->toBe(504000);
});

/*
|--------------------------------------------------------------------------
| 3. What counts as flat rate turnover
|--------------------------------------------------------------------------
*/

it('counts zero-rated and exempt sales in turnover, and leaves out lines with no tax code', function () {
    frsJoinScheme();

    // £1,000.00 standard + £250.50 zero-rated + £99.99 exempt + £300.00 outside the scope.
    frsInvoice('2026-01-15', [[100000, $this->standard], [25050, $this->zero], [9999, $this->exempt], [30000, null]]);

    $flatRate = frsFigures()->flatRate;

    // £1,350.49 of coded sales + £200.00 VAT.
    expect($flatRate->turnoverCents())->toBe(155049)
        ->and($flatRate->vatChargedCents())->toBe(20000)
        ->and($flatRate->flatRateVatCents())->toBe(25583);   // 155,049 × 16.5% = 25,583.085
});

it('builds turnover from a credit memo, a document discount and a foreign-currency invoice', function () {
    frsJoinScheme();

    frsInvoice('2026-01-15', [[100000, $this->standard], [25050, $this->zero], [9999, $this->exempt]]);

    // A £100 discount shared across a VAT line and an out-of-scope line: the
    // coded half keeps £450.00, and turnover uses the £100.00 VAT charged.
    frsInvoice('2026-02-10', [[50000, $this->standard], [50000, null]], ['document_discount_cents' => 10000]);

    frsCreditMemo('2026-03-05', [[20000, $this->standard]]);

    // €1,000.00 zero-rated at 0.85 is £850.00.
    app(EnableCompanyCurrency::class)->handle($this->company, 'EUR');
    $this->company->refresh();
    $euCustomer = Contact::create(['display_name' => 'Kunde GmbH', 'is_customer' => true, 'currency_code' => 'EUR']);
    $export = Invoice::create([
        'contact_id' => $euCustomer->id,
        'invoice_no' => 'INV-EUR',
        'invoice_date' => '2026-03-20',
        'due_date' => '2026-03-20',
        'currency_code' => 'EUR',
        'fx_rate' => '0.85',
    ]);
    foreach (frsDocumentLines([[100000, $this->zero]], $this->income) as $line) {
        $export->lines()->create($line);
    }
    app(InvoicePoster::class)->post($export);

    // Next quarter — must not appear anywhere in Q1.
    frsInvoice('2026-04-02', [[77700, $this->standard]]);

    $figures = frsFigures();
    $flatRate = $figures->flatRate;

    // Net £1,350.49 + £450.00 − £200.00 + £850.00 = £2,450.49, VAT £200 + £100 − £40.
    expect($flatRate->vatChargedCents())->toBe(26000)
        ->and($flatRate->turnoverCents())->toBe(245049 + 26000)
        ->and($flatRate->flatRateVatCents())->toBe(44723)   // 271,049 × 16.5% = 44,723.085
        ->and($figures->netCents)->toBe(44723);

    $boxes = frsBoxes($figures);

    expect($boxes->box1)->toBe(44723)
        ->and($boxes->box4)->toBe(0)
        ->and($boxes->box6)->toBe(271000)   // £2,710.49, pence dropped
        ->and($boxes->box7)->toBe(0);
});

it('rounds the flat rate VAT half-up to the penny, the same distance from zero for a negative turnover', function () {
    expect(FlatRateSchemeCalculator::flatRateVat(1200000, 1650))->toBe(198000)
        ->and(FlatRateSchemeCalculator::flatRateVat(100, 1650))->toBe(17)      // 16.5
        ->and(FlatRateSchemeCalculator::flatRateVat(-100, 1650))->toBe(-17)
        ->and(FlatRateSchemeCalculator::flatRateVat(30, 1650))->toBe(5)        // 4.95
        ->and(FlatRateSchemeCalculator::flatRateVat(-30, 1650))->toBe(-5)
        ->and(FlatRateSchemeCalculator::flatRateVat(3, 1650))->toBe(0)         // 0.495
        ->and(FlatRateSchemeCalculator::flatRateVat(-3, 1650))->toBe(0)
        ->and(FlatRateSchemeCalculator::flatRateVat(12004, 1650))->toBe(1981)  // 1,980.66
        ->and(FlatRateSchemeCalculator::flatRateVat(-12004, 1650))->toBe(-1981)
        ->and(FlatRateSchemeCalculator::flatRateVat(0, 1650))->toBe(0);
});

it('works a period of credit memos out as a negative turnover and a repayment', function () {
    frsJoinScheme();
    frsCreditMemo('2026-02-01', [[10003, $this->standard]]);   // −£100.03 − £20.01 VAT

    $figures = frsFigures();
    $flatRate = $figures->flatRate;

    expect($flatRate->turnoverCents())->toBe(-12004)
        ->and($flatRate->flatRateVatCents())->toBe(-1981)
        ->and($flatRate->vatChargedCents())->toBe(-2001)
        ->and($flatRate->incomeEffectCents())->toBe(20)
        ->and($figures->netCents)->toBe(-1981);

    $boxes = frsBoxes($figures);

    expect($boxes->box1)->toBe(-1981)
        ->and($boxes->isRepayment())->toBeTrue()
        ->and($boxes->box6)->toBe(-12000);

    // The leg runs the other way: DR income / CR VAT Payable.
    $entry = app(TaxReturnFiler::class)->file(frsDraft())->adjustmentJournalEntry;

    expect((int) $entry->lines->firstWhere('account_id', $this->agency->flat_rate_income_account_id)->debit_cents)->toBe(20)
        ->and((int) $entry->lines->firstWhere('account_id', $this->payable->id)->credit_cents)->toBe(20)
        ->and(frsBalance($this->payable))->toBe(-1981);
});

/*
|--------------------------------------------------------------------------
| 4. Purchases
|--------------------------------------------------------------------------
*/

it('does not reclaim input VAT, and moves it to Irrecoverable VAT when the return is filed', function () {
    frsJoinScheme();
    frsInvoice('2026-02-10', [[1000000, $this->standard]]);
    frsBill('2026-02-20', [[100000, $this->standard]]);   // £1,000.00 + £200.00 VAT

    $figures = frsFigures();

    expect($figures->paidCents)->toBe(20000)
        ->and($figures->flatRate->inputVatNotReclaimedCents())->toBe(20000)
        ->and($figures->flatRate->outsideInputVatCents())->toBe(0)
        ->and($figures->flatRate->effectOnNetCents())->toBe(-2000 + 20000)
        ->and($figures->netCents)->toBe(198000)
        ->and($figures->differenceCents())->toBe(0);

    $boxes = frsBoxes($figures);

    expect($boxes->box1)->toBe(198000)
        ->and($boxes->box4)->toBe(0)
        ->and($boxes->box7)->toBe(0);

    $filed = app(TaxReturnFiler::class)->file(frsDraft());
    $entry = $filed->adjustmentJournalEntry;
    $expenseLegs = $entry->lines->where('account_id', $this->agency->flat_rate_expense_account_id);

    // DR Irrecoverable VAT £200 / CR VAT Payable £200, beside the £20 income leg.
    expect($entry->lines)->toHaveCount(4)
        ->and($expenseLegs)->toHaveCount(1)
        ->and((int) $expenseLegs->first()->debit_cents)->toBe(20000)
        ->and((int) $entry->lines->where('account_id', $this->payable->id)->sum('credit_cents'))->toBe(20000)
        ->and((int) $entry->lines->where('account_id', $this->payable->id)->sum('debit_cents'))->toBe(2000)
        ->and(frsBalance($this->agency->flatRateExpenseAccount))->toBe(20000)
        ->and(frsBalance($this->payable))->toBe(198000)
        ->and($filed->flat_rate['input_vat_not_reclaimed_cents'])->toBe(20000)
        ->and($filed->flat_rate['expense_effect_cents'])->toBe(20000);
});

it('reclaims the VAT on a capital purchase ticked outside the scheme', function () {
    frsJoinScheme();
    frsInvoice('2026-02-10', [[1000000, $this->standard]]);
    frsBill('2026-02-20', [[100000, $this->standard]]);
    $van = frsBill('2026-03-01', [[500000, $this->standard]]);   // £5,000.00 + £1,000.00 VAT

    $lineId = frsLineIdFor(frsFigures(), Bill::class, $van->id);
    $figures = frsFigures([$lineId]);

    expect($figures->flatRate->inputVatNotReclaimedCents())->toBe(20000)
        ->and($figures->flatRate->outsideInputVatCents())->toBe(100000)
        ->and($figures->flatRate->outsideNetPurchasesCents())->toBe(500000)
        ->and($figures->netCents)->toBe(198000 - 100000);

    $boxes = frsBoxes($figures);

    expect($boxes->box1)->toBe(198000)
        ->and($boxes->box4)->toBe(100000)
        ->and($boxes->box5)->toBe(98000)
        ->and($boxes->box7)->toBe(500000);

    // What HMRC's £2,000 test looks at: the price including VAT.
    expect(app(VatDocumentValues::class)->purchaseGrossCents($this->agency, Bill::class, $van->id))->toBe(600000)
        ->and(app(VatDocumentValues::class)->purchaseGrossCents($this->agency, Invoice::class, 1))->toBeNull();

    // Only the small bill's £200 is swept; the van's £1,000 stays reclaimed.
    $filed = app(TaxReturnFiler::class)->file(frsDraft([$lineId]));

    expect($filed->outside_scheme_journal_line_ids)->toBe([$lineId])
        ->and($filed->net_cents)->toBe(98000)
        ->and(frsBalance($this->agency->flatRateExpenseAccount))->toBe(20000)
        ->and(frsBalance($this->payable))->toBe(98000)
        ->and($filed->vat_boxes['box4'])->toBe(100000)
        ->and($filed->vat_boxes['box7'])->toBe(500000);
});

/*
|--------------------------------------------------------------------------
| 5. Rate changes, joining and leaving part-way through a period
|--------------------------------------------------------------------------
*/

it('works out each side of a rate change on its own', function () {
    // 15.5% in the first year of registration, 16.5% from the anniversary.
    frsJoinScheme([['from' => '2025-02-15', 'basis_points' => 1550], ['from' => '2026-02-15', 'basis_points' => 1650]]);

    frsInvoice('2026-01-20', [[10003, $this->standard]]);   // £100.03 + £20.01 = £120.04
    frsInvoice('2026-03-01', [[10001, $this->standard]]);   // £100.01 + £20.00 = £120.01

    $figures = frsFigures();
    $segments = $figures->flatRate->segments;

    expect($segments)->toHaveCount(2)
        ->and($segments[0])->toMatchArray([
            'from' => '2026-01-01', 'to' => '2026-02-14', 'basis_points' => 1550,
            'turnover_cents' => 12004, 'flat_rate_vat_cents' => 1861,   // 1,860.62
            'vat_charged_cents' => 2001,
        ])
        ->and($segments[1])->toMatchArray([
            'from' => '2026-02-15', 'to' => '2026-03-31', 'basis_points' => 1650,
            'turnover_cents' => 12001, 'flat_rate_vat_cents' => 1980,   // 1,980.165
            'vat_charged_cents' => 2000,
        ])
        ->and($figures->flatRate->flatRateVatCents())->toBe(3841)
        ->and($figures->netCents)->toBe(3841);

    $boxes = frsBoxes($figures);

    expect($boxes->box1)->toBe(3841)
        ->and($boxes->box6)->toBe(24000);   // £240.05, pence dropped
});

it('uses the normal rules for the days before joining and after leaving', function () {
    // On the scheme from 15 January; back under the normal rules from 1 March.
    frsJoinScheme([['from' => '2026-01-15', 'basis_points' => 1650]], '2026-03-01');

    frsInvoice('2026-01-10', [[100000, $this->standard]]);   // before joining: £200 VAT
    frsBill('2026-01-12', [[30000, $this->standard]]);       // before joining: £60 reclaimed
    frsInvoice('2026-02-10', [[200000, $this->standard]]);   // in the scheme: £2,400 gross
    frsBill('2026-02-20', [[10000, $this->standard]]);       // in the scheme: £20 not reclaimed
    frsInvoice('2026-03-10', [[50000, $this->standard]]);    // after leaving: £100 VAT
    frsBill('2026-03-12', [[20000, $this->standard]]);       // after leaving: £40 reclaimed

    $figures = frsFigures();
    $flatRate = $figures->flatRate;

    expect($flatRate->coversWholePeriod())->toBeFalse()
        ->and(array_map(fn (array $s) => [$s['from'], $s['to'], $s['basis_points']], $flatRate->segments))->toBe([
            ['2026-01-01', '2026-01-14', null],
            ['2026-01-15', '2026-02-28', 1650],
            ['2026-03-01', '2026-03-31', null],
        ])
        ->and($flatRate->schemeSegments())->toHaveCount(1)
        ->and($flatRate->turnoverCents())->toBe(240000)
        ->and($flatRate->flatRateVatCents())->toBe(39600)
        ->and($flatRate->vatChargedCents())->toBe(40000)
        ->and($flatRate->inputVatNotReclaimedCents())->toBe(2000)
        ->and($flatRate->outsideVatOnSalesCents())->toBe(20000 + 10000)
        ->and($flatRate->outsideInputVatCents())->toBe(6000 + 4000)
        ->and($flatRate->outsideNetSalesCents())->toBe(100000 + 50000)
        ->and($flatRate->outsideNetPurchasesCents())->toBe(30000 + 20000);

    $boxes = frsBoxes($figures);

    expect($boxes->box1)->toBe(20000 + 39600 + 10000)
        ->and($boxes->box4)->toBe(6000 + 4000)
        ->and($boxes->box5)->toBe(59600)
        ->and($boxes->box6)->toBe(100000 + 240000 + 50000)
        ->and($boxes->box7)->toBe(30000 + 20000)
        ->and($figures->differenceCents())->toBe(0);

    // Lines on the days off the scheme carry no treatment.
    $treatments = $figures->returnLines()->mapWithKeys(fn (array $line) => [$line['entry_date']->toDateString() => $line['scheme']]);

    expect($treatments['2026-01-10'])->toBeNull()
        ->and($treatments['2026-02-10'])->toBe(FlatRateTreatment::InScheme->value)
        ->and($treatments['2026-02-20'])->toBe(FlatRateTreatment::InScheme->value)
        ->and($treatments['2026-03-12'])->toBeNull();

    app(TaxReturnFiler::class)->file(frsDraft());

    expect(frsBalance($this->payable))->toBe(59600);
});

it('cuts a period into runs of days on the scheme at one rate, or off it', function () {
    $scheme = FlatRateScheme::fromArray([
        'rates' => [
            ['from' => '2026-02-15', 'basis_points' => 1650],
            ['from' => '2025-02-15', 'basis_points' => 1550],
            ['from' => 'not a date', 'basis_points' => 1650],
            ['from' => '2027-01-01', 'basis_points' => 0],
        ],
        'left_on' => '2026-06-01',
    ]);

    expect($scheme->toArray())->toBe([
        'rates' => [
            ['from' => '2025-02-15', 'basis_points' => 1550],
            ['from' => '2026-02-15', 'basis_points' => 1650],
        ],
        'left_on' => '2026-06-01',
    ])
        ->and($scheme->joinedOn())->toBe('2025-02-15')
        ->and($scheme->rateOn('2025-02-14'))->toBeNull()
        ->and($scheme->rateOn('2025-02-15'))->toBe(1550)
        ->and($scheme->rateOn(CarbonImmutable::parse('2026-02-14')))->toBe(1550)
        ->and($scheme->rateOn('2026-02-15'))->toBe(1650)
        ->and($scheme->rateOn('2026-05-31'))->toBe(1650)
        ->and($scheme->rateOn('2026-06-01'))->toBeNull()
        ->and($scheme->isActiveOn('2026-03-01'))->toBeTrue()
        ->and($scheme->segmentsFor('2026-01-01', '2026-03-31'))->toBe([
            ['from' => '2026-01-01', 'to' => '2026-02-14', 'basis_points' => 1550],
            ['from' => '2026-02-15', 'to' => '2026-03-31', 'basis_points' => 1650],
        ])
        ->and($scheme->segmentsFor('2026-04-01', '2026-06-30'))->toBe([
            ['from' => '2026-04-01', 'to' => '2026-05-31', 'basis_points' => 1650],
            ['from' => '2026-06-01', 'to' => '2026-06-30', 'basis_points' => null],
        ])
        ->and($scheme->segmentsFor('2025-01-01', '2025-03-31'))->toBe([
            ['from' => '2025-01-01', 'to' => '2025-02-14', 'basis_points' => null],
            ['from' => '2025-02-15', 'to' => '2025-03-31', 'basis_points' => 1550],
        ])
        ->and($scheme->segmentsFor('2026-07-01', '2026-09-30'))->toBe([
            ['from' => '2026-07-01', 'to' => '2026-09-30', 'basis_points' => null],
        ])
        ->and($scheme->segmentsFor('2026-03-31', '2026-01-01'))->toBe([])
        ->and($scheme->appliesWithin('2026-04-01', '2026-06-30'))->toBeTrue()
        ->and($scheme->appliesWithin('2026-06-01', '2026-06-30'))->toBeFalse()
        ->and($scheme->appliesWithin('2024-01-01', '2024-12-31'))->toBeFalse();

    // Two dates that carry the same rate are one calculation.
    $same = FlatRateScheme::fromArray(['rates' => [
        ['from' => '2026-01-01', 'basis_points' => 1650],
        ['from' => '2026-02-01', 'basis_points' => 1650],
    ]]);

    expect($same->segmentsFor('2026-01-01', '2026-03-31'))->toBe([
        ['from' => '2026-01-01', 'to' => '2026-03-31', 'basis_points' => 1650],
    ]);

    expect(FlatRateScheme::fromArray(null))->toBeNull()
        ->and(FlatRateScheme::fromArray(['rates' => []]))->toBeNull()
        ->and(FlatRateScheme::percent(1650))->toBe('16.5')
        ->and(FlatRateScheme::percent(1200))->toBe('12')
        ->and(FlatRateScheme::percent(1205))->toBe('12.05')
        ->and(FlatRateScheme::DEFAULT_BASIS_POINTS)->toBe(1650);
});

/*
|--------------------------------------------------------------------------
| 6. Outside the scheme: a ticked sale, and manual journal entries
|--------------------------------------------------------------------------
*/

it('charges the VAT in full on a sale ticked outside the scheme, and keeps it out of turnover', function () {
    frsJoinScheme();
    $ordinary = frsInvoice('2026-02-10', [[1000000, $this->standard]]);
    $van = frsInvoice('2026-02-25', [[300000, $this->standard]]);   // capital goods: £3,000.00 + £600.00 VAT

    $lineId = frsLineIdFor(frsFigures(), Invoice::class, $van->id);
    $figures = frsFigures([$lineId]);
    $flatRate = $figures->flatRate;

    expect($flatRate->turnoverCents())->toBe(1200000)
        ->and($flatRate->flatRateVatCents())->toBe(198000)
        ->and($flatRate->vatChargedCents())->toBe(200000)
        ->and($flatRate->outsideVatOnSalesCents())->toBe(60000)
        ->and($flatRate->outsideNetSalesCents())->toBe(300000)
        ->and($figures->netCents)->toBe(198000 + 60000);

    $boxes = frsBoxes($figures);

    expect($boxes->box1)->toBe(258000)
        ->and($boxes->box6)->toBe(1200000 + 300000);

    $treatments = $figures->returnLines()->pluck('scheme', 'source_id');

    expect($treatments[$ordinary->id])->toBe(FlatRateTreatment::InScheme->value)
        ->and($treatments[$van->id])->toBe(FlatRateTreatment::Outside->value)
        ->and(FlatRateTreatment::from($treatments[$van->id])->canBeChanged())->toBeTrue();
});

it('takes a void in the same period outside the scheme with the document that was ticked', function () {
    frsJoinScheme();
    $van = frsInvoice('2026-02-25', [[300000, $this->standard]]);
    app(InvoicePoster::class)->void($van, CarbonImmutable::parse('2026-03-02'));

    $lineId = (int) frsFigures()->returnLines()->first(fn (array $line) => ! $line['is_reversal'])['journal_line_id'];
    $figures = frsFigures([$lineId]);

    // Both the sale and its reversal are outside, so nothing reaches turnover.
    expect($figures->returnLines()->pluck('scheme')->all())->toBe([FlatRateTreatment::Outside->value, FlatRateTreatment::Outside->value])
        ->and($figures->flatRate->turnoverCents())->toBe(0)
        ->and($figures->flatRate->outsideVatOnSalesCents())->toBe(0)
        ->and($figures->netCents)->toBe(0);
});

it('keeps a manual journal credit outside the scheme and sweeps a manual journal debit unless it is ticked', function () {
    frsJoinScheme();
    frsInvoice('2026-02-10', [[1000000, $this->standard]]);

    // Output VAT keyed straight onto the VAT account (a reverse charge, say).
    $credit = frsJournal('2026-02-12', [[$this->expenseAccount, 5000, 0], [$this->payable, 0, 5000]]);
    // Input VAT keyed straight onto it.
    $debit = frsJournal('2026-02-14', [[$this->payable, 3000, 0], [$this->expenseAccount, 0, 3000]]);

    $creditLineId = (int) $credit->lines->firstWhere('account_id', $this->payable->id)->id;
    $debitLineId = (int) $debit->lines->firstWhere('account_id', $this->payable->id)->id;

    $figures = frsFigures();
    $treatments = $figures->returnLines()->pluck('scheme', 'journal_line_id');

    expect($treatments[$creditLineId])->toBe(FlatRateTreatment::AlwaysOutside->value)
        ->and(FlatRateTreatment::AlwaysOutside->canBeChanged())->toBeFalse()
        ->and($treatments[$debitLineId])->toBe(FlatRateTreatment::InScheme->value)
        ->and($figures->flatRate->turnoverCents())->toBe(1200000)
        ->and($figures->flatRate->outsideVatOnSalesCents())->toBe(5000)
        ->and($figures->flatRate->inputVatNotReclaimedCents())->toBe(3000);

    $boxes = frsBoxes($figures);

    // £1,980.00 flat rate VAT + the £50.00 in full; the £30.00 is not reclaimed.
    expect($boxes->box1)->toBe(198000 + 5000)
        ->and($boxes->box4)->toBe(0)
        ->and($figures->netCents)->toBe(203000);

    // Ticked, the debit is reclaimed. Ticking the credit changes nothing.
    $ticked = frsFigures([$debitLineId, $creditLineId]);
    $tickedBoxes = frsBoxes($ticked);

    expect($ticked->returnLines()->pluck('scheme', 'journal_line_id')[$debitLineId])->toBe(FlatRateTreatment::Outside->value)
        ->and($ticked->returnLines()->pluck('scheme', 'journal_line_id')[$creditLineId])->toBe(FlatRateTreatment::AlwaysOutside->value)
        ->and($ticked->flatRate->inputVatNotReclaimedCents())->toBe(0)
        ->and($tickedBoxes->box1)->toBe(203000)
        ->and($tickedBoxes->box4)->toBe(3000)
        ->and($ticked->netCents)->toBe(200000);
});

it('moves a document left off the return out of turnover as well', function () {
    frsJoinScheme();
    frsInvoice('2026-02-10', [[1000000, $this->standard]]);
    $late = frsInvoice('2026-03-30', [[50000, $this->standard]]);

    $lineId = frsLineIdFor(frsFigures(), Invoice::class, $late->id);
    $figures = frsFigures([], [$lineId]);

    // Its £100.00 of VAT stays in the ledger for the next return, exactly as
    // it does outside the scheme.
    expect($figures->flatRate->turnoverCents())->toBe(1200000)
        ->and($figures->collectedCents)->toBe(200000)
        ->and($figures->netCents)->toBe(198000)
        ->and($figures->reconciliation['excluded_cents'])->toBe(10000)
        ->and($figures->differenceCents())->toBe(10000)
        ->and(frsBoxes($figures)->box6)->toBe(1200000);
});

/*
|--------------------------------------------------------------------------
| 7. Voids
|--------------------------------------------------------------------------
*/

it('reverses the scheme entry when the return is voided, so the period re-files clean', function () {
    frsJoinScheme();
    frsInvoice('2026-02-10', [[1000000, $this->standard]]);
    frsBill('2026-02-20', [[100000, $this->standard]]);

    $filed = app(TaxReturnFiler::class)->file(frsDraft());
    $entry = $filed->adjustmentJournalEntry;

    expect(frsBalance($this->payable))->toBe(198000);

    app(TaxReturnFiler::class)->void($filed, 'Amending');

    $reversal = JournalEntry::query()->where('reverses_entry_id', $entry->id)->firstOrFail();

    // Back to what the documents posted: £2,000 charged less £200 input VAT.
    expect($entry->fresh()->isVoided())->toBeTrue()
        ->and($reversal->entry_date->toDateString())->toBe('2026-03-31')
        ->and(frsBalance($this->payable))->toBe(180000)
        ->and(frsBalance($this->agency->flatRateIncomeAccount))->toBe(0)
        ->and(frsBalance($this->agency->flatRateExpenseAccount))->toBe(0);

    $refile = frsDraft();
    $figures = app(TaxReturnCalculator::class)->forReturn($refile);

    expect($figures->differenceCents())->toBe(0)
        ->and($figures->reconciliation['prior_adjustments_cents'])->toBe(0)
        ->and($figures->netCents)->toBe(198000);

    $refiled = app(TaxReturnFiler::class)->file($refile);

    expect($refiled->net_cents)->toBe(198000)
        ->and(frsBalance($this->payable))->toBe(198000);
});

it('takes an invoice voided in a later period off that period as negative turnover', function () {
    frsJoinScheme();
    $invoice = frsInvoice('2026-03-15', [[10003, $this->standard]]);   // £120.04 gross
    app(InvoicePoster::class)->void($invoice, CarbonImmutable::parse('2026-04-20'));

    $q2Start = CarbonImmutable::parse('2026-04-01');
    $q2End = CarbonImmutable::parse('2026-06-30');

    $q1 = frsFigures();
    $q2 = frsFigures([], [], $q2Start, $q2End);

    expect($q1->flatRate->turnoverCents())->toBe(12004)
        ->and($q1->flatRate->flatRateVatCents())->toBe(1981)
        ->and($q2->flatRate->turnoverCents())->toBe(-12004)
        ->and($q2->flatRate->flatRateVatCents())->toBe(-1981)
        ->and($q2->netCents)->toBe(-1981);

    expect(frsBoxes($q1)->box1)->toBe(1981)
        ->and(frsBoxes($q2, $q2Start, $q2End)->box1)->toBe(-1981)
        ->and(frsBoxes($q2, $q2Start, $q2End)->box6)->toBe(-12000);

    // Filed one after the other, the two quarters leave nothing owing. Q1's
    // £19.81 was never paid, so Q2 is filed accepting that difference.
    app(TaxReturnFiler::class)->file(frsDraft([], '2026-01-01', '2026-03-31'));
    app(TaxReturnFiler::class)->file(frsDraft([], '2026-04-01', '2026-06-30'), 1981);

    expect(frsBalance($this->payable, '2026-03-31'))->toBe(1981)
        ->and(frsBalance($this->payable, '2026-06-30'))->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Filing guards and invariants
|--------------------------------------------------------------------------
*/

it('gives an agency that is not on the scheme exactly the figures it had before', function () {
    frsInvoice('2026-01-15', [[100000, $this->standard], [25050, $this->zero]]);
    frsBill('2026-02-20', [[30000, $this->standard]]);

    $before = frsFigures();
    $boxesBefore = frsBoxes($before);

    expect($before->flatRate)->toBeNull()
        ->and($before->collectedCents)->toBe(20000)
        ->and($before->paidCents)->toBe(6000)
        ->and($before->netCents)->toBe(14000)
        ->and($before->reconciliation)->not->toHaveKey('return_flat_rate_cents')
        ->and($before->lines->first())->not->toHaveKey('scheme')
        ->and($boxesBefore->toArray())->toBe([
            'box1' => 20000, 'box2' => 0, 'box3' => 20000, 'box4' => 6000, 'box5' => 14000,
            'box6' => 125000, 'box7' => 30000, 'box8' => 0, 'box9' => 0,
        ]);

    // Joining from the next quarter leaves this one alone, ticks and all.
    frsJoinScheme([['from' => '2026-04-01', 'basis_points' => 1650]]);
    $after = frsFigures([(int) $before->returnLines()->first()['journal_line_id']]);

    expect($after->flatRate)->toBeNull()
        ->and($after->reconciliation)->toBe($before->reconciliation)
        ->and($after->lines->all())->toEqual($before->lines->all())
        ->and([$after->collectedCents, $after->paidCents, $after->otherAdjustmentsCents, $after->netCents])
        ->toBe([$before->collectedCents, $before->paidCents, $before->otherAdjustmentsCents, $before->netCents])
        ->and(frsBoxes($after)->toArray())->toBe($boxesBefore->toArray());

    $filed = app(TaxReturnFiler::class)->file(frsDraft());
    $audit = AccountingAuditLog::query()->where('action', 'tax_return.filed')->where('auditable_id', $filed->id)->firstOrFail();

    expect($filed->flat_rate)->toBeNull()
        ->and($filed->adjustment_journal_entry_id)->toBeNull()
        ->and($filed->net_cents)->toBe(14000)
        ->and($filed->reconciliation)->not->toHaveKey('return_flat_rate_cents')
        ->and($audit->payload)->not->toHaveKey('flat_rate');
});

it('leaves the difference from the VAT account as it was, scheme or no scheme', function () {
    // £50 of VAT keyed onto the account before the period that no return covers.
    frsJournal('2025-12-31', [[$this->expenseAccount, 5000, 0], [$this->payable, 0, 5000]]);
    frsInvoice('2026-02-10', [[1000000, $this->standard]]);
    frsBill('2026-02-20', [[100000, $this->standard]]);

    $without = frsFigures();

    frsJoinScheme();
    $with = frsFigures();

    expect($without->differenceCents())->toBe(5000)
        ->and($with->differenceCents())->toBe(5000)
        ->and($with->reconciliation['to_post_cents'])->toBe($with->flatRate->effectOnNetCents())
        ->and($with->reconciliation['projected_cents'] - $without->reconciliation['projected_cents'])
        ->toBe($with->netCents - $without->netCents);
});

it('carries manual adjustments beside the scheme, in the boxes and in the one filing entry', function () {
    frsJoinScheme();
    frsInvoice('2026-02-10', [[1000000, $this->standard]]);
    frsBill('2026-02-20', [[100000, $this->standard]]);

    $draft = app(SaveTaxReturn::class)->handle([
        'tax_agency_id' => $this->agency->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
        'adjustments' => [
            ['kind' => 'collected', 'account_id' => $this->income->id, 'amount_cents' => 250, 'memo' => 'VAT missed on a cash sale'],
            ['kind' => 'paid', 'account_id' => $this->expenseAccount->id, 'amount_cents' => 500, 'memo' => 'Bad debt relief'],
            ['kind' => 'other', 'account_id' => $this->expenseAccount->id, 'amount_cents' => -1000, 'memo' => 'Error correction'],
        ],
    ]);

    $figures = app(TaxReturnCalculator::class)->forReturn($draft);

    // £2,002.50 collected − £205.00 input VAT − £10.00 + the scheme's £180.00.
    expect($figures->collectedCents)->toBe(200250)
        ->and($figures->paidCents)->toBe(20500)
        ->and($figures->otherAdjustmentsCents)->toBe(-1000)
        ->and($figures->flatRate->effectOnNetCents())->toBe(18000)
        ->and($figures->netCents)->toBe(196750)
        ->and($figures->reconciliation['to_post_cents'])->toBe(250 - 500 - 1000 + 18000)
        ->and($figures->differenceCents())->toBe(0)
        ->and($draft->net_cents)->toBe(196750);

    $boxes = frsBoxes($figures);

    // An adjustment is always outside the scheme: Box 1 takes the £2.50 in
    // full, Box 4 the £5.00 claim and the £10.00 correction.
    expect($boxes->box1)->toBe(198000 + 250)
        ->and($boxes->box4)->toBe(500 + 1000)
        ->and($boxes->box5)->toBe(196750);

    $filed = app(TaxReturnFiler::class)->file($draft);

    expect($filed->adjustmentJournalEntry->lines)->toHaveCount(10)
        ->and($filed->net_cents)->toBe(196750)
        ->and($filed->vat_boxes['box5'])->toBe(196750)
        ->and(frsBalance($this->payable))->toBe(196750);
});

it('refuses to file a scheme return into a closed period', function () {
    frsJoinScheme();
    frsInvoice('2026-02-10', [[1000000, $this->standard]]);
    $draft = frsDraft();

    $this->company->update(['lock_date' => '2026-03-31']);

    expect(fn () => app(TaxReturnFiler::class)->file($draft))->toThrow(PeriodLockedException::class);

    expect($draft->fresh()->status)->toBe(TaxReturnStatus::Draft)
        ->and($draft->fresh()->flat_rate)->toBeNull()
        ->and(JournalEntry::query()->where('source_type', TaxReturn::class)->exists())->toBeFalse();
});

it('refuses to file a scheme return while the agency is missing one of its accounts', function () {
    frsJoinScheme();
    frsInvoice('2026-02-10', [[1000000, $this->standard]]);
    $draft = frsDraft();

    $this->agency->forceFill(['flat_rate_expense_account_id' => null])->save();

    expect(fn () => app(TaxReturnFiler::class)->file($draft))
        ->toThrow(PostingValidationException::class, 'Flat Rate Scheme');

    expect($draft->fresh()->status)->toBe(TaxReturnStatus::Draft)
        ->and(JournalEntry::query()->where('source_type', TaxReturn::class)->exists())->toBeFalse();
});

it('saves the outside-the-scheme ticks on a draft the way it saves exclusions', function () {
    frsJoinScheme();
    frsInvoice('2026-02-10', [[1000000, $this->standard]]);
    $van = frsInvoice('2026-02-25', [[300000, $this->standard]]);
    $lineId = frsLineIdFor(frsFigures(), Invoice::class, $van->id);

    $draft = frsDraft([(string) $lineId, $lineId]);

    expect($draft->outside_scheme_journal_line_ids)->toBe([$lineId])
        ->and($draft->net_cents)->toBe(258000);

    // Left out of a save, the ticks stay; an empty list clears them.
    $header = ['tax_agency_id' => $this->agency->id, 'period_start' => '2026-01-01', 'period_end' => '2026-03-31'];

    app(SaveTaxReturn::class)->handle($header + ['notes' => 'Edited'], $draft);

    expect($draft->fresh()->outside_scheme_journal_line_ids)->toBe([$lineId])
        ->and($draft->fresh()->net_cents)->toBe(258000);

    app(SaveTaxReturn::class)->handle($header + ['outside_scheme_journal_line_ids' => []], $draft);

    expect($draft->fresh()->outside_scheme_journal_line_ids)->toBe([])
        ->and($draft->fresh()->net_cents)->toBe(257400);   // £15,600 gross × 16.5%

    // A draft saved without the key starts with none.
    $plain = app(SaveTaxReturn::class)->handle(['tax_agency_id' => $this->agency->id, 'period_start' => '2026-04-01', 'period_end' => '2026-06-30']);

    expect($plain->outside_scheme_journal_line_ids)->toBe([]);
});

it('rebuilds the figures from the frozen record', function () {
    frsJoinScheme([['from' => '2026-01-15', 'basis_points' => 1650]]);
    frsInvoice('2026-01-10', [[100000, $this->standard]]);
    frsInvoice('2026-02-10', [[200000, $this->standard]]);
    frsBill('2026-02-20', [[10000, $this->standard]]);

    $live = frsFigures()->flatRate;
    $frozen = FlatRateFigures::fromArray($live->toArray());

    expect($frozen->toArray())->toBe($live->toArray())
        ->and($frozen->incomeAccountId)->toBeNull()
        ->and($frozen->expenseAccountId)->toBeNull()
        ->and($live->incomeAccountId)->toBe($this->agency->flat_rate_income_account_id)
        ->and($live->expenseAccountId)->toBe($this->agency->flat_rate_expense_account_id)
        ->and(array_column($live->postings(), 'effect_cents', 'leg'))->toBe([
            FlatRateFigures::LEG_INCOME => -400,   // £396.00 flat rate VAT − £400.00 charged
            FlatRateFigures::LEG_EXPENSE => 2000,
        ])
        ->and(array_column($live->postings(), 'account_id', 'leg'))->toBe([
            FlatRateFigures::LEG_INCOME => $this->agency->flat_rate_income_account_id,
            FlatRateFigures::LEG_EXPENSE => $this->agency->flat_rate_expense_account_id,
        ])
        // No row ids in the frozen record: it survives a restore as it is.
        ->and(json_encode($live->toArray()))->not->toContain('account_id');
});

/*
|--------------------------------------------------------------------------
| 8. Turning the scheme on (SaveTaxAgency)
|--------------------------------------------------------------------------
*/

it('turns the scheme on and creates its two accounts', function () {
    $before = Account::query()->count();

    $agency = app(SaveTaxAgency::class)->handle([
        'name' => $this->agency->name,
        'flat_rate_scheme' => ['rates' => [['from' => '2026-04-01', 'basis_points' => 1650]]],
    ], $this->agency)->fresh();

    expect($agency->flat_rate_scheme)->toBe(['rates' => [['from' => '2026-04-01', 'basis_points' => 1650]], 'left_on' => null])
        ->and($agency->flatRateScheme()->rateOn('2026-05-01'))->toBe(1650)
        ->and($agency->flatRateScheme()->rateOn('2026-03-31'))->toBeNull()
        ->and($agency->flatRateIncomeAccount->name)->toBe('Flat Rate Scheme VAT Adjustment')
        ->and($agency->flatRateIncomeAccount->subtype)->toBe(AccountSubtype::Income)
        ->and($agency->flatRateIncomeAccount->code)->toBe('4010')
        ->and($agency->flatRateExpenseAccount->name)->toBe('Irrecoverable VAT')
        ->and($agency->flatRateExpenseAccount->subtype)->toBe(AccountSubtype::Expense)
        ->and($agency->flatRateExpenseAccount->code)->toBe('6110')
        ->and($agency->payable_account_id)->toBe($this->payable->id)
        ->and(Account::query()->count())->toBe($before + 2);
});

it('keeps the scheme accounts once they are set, and takes the ones it is given', function () {
    $agency = frsJoinScheme();
    $incomeId = $agency->flat_rate_income_account_id;
    $expenseId = $agency->flat_rate_expense_account_id;
    $count = Account::query()->count();

    // Blank ids keep the current accounts; a new rate does not create more.
    $agency = app(SaveTaxAgency::class)->handle([
        'name' => $agency->name,
        'flat_rate_scheme' => ['rates' => [['from' => '2025-04-01', 'basis_points' => 1550], ['from' => '2026-04-01', 'basis_points' => 1650]]],
        'flat_rate_income_account_id' => null,
        'flat_rate_expense_account_id' => '',
    ], $agency)->fresh();

    expect($agency->flat_rate_income_account_id)->toBe($incomeId)
        ->and($agency->flat_rate_expense_account_id)->toBe($expenseId)
        ->and(Account::query()->count())->toBe($count)
        ->and($agency->flatRateScheme()->rates)->toHaveCount(2);

    // Leaving the scheme keys out of a save changes nothing.
    $agency = app(SaveTaxAgency::class)->handle(['name' => 'HMRC', 'registration_number' => 'GB123456789'], $agency)->fresh();

    expect($agency->name)->toBe('HMRC')
        ->and($agency->flatRateScheme()->rates)->toHaveCount(2)
        ->and($agency->flat_rate_income_account_id)->toBe($incomeId);

    // Chosen accounts are used as they are.
    $otherIncome = Account::query()->where('code', '4900')->firstOrFail();
    $misc = Account::query()->where('code', '6900')->firstOrFail();

    $agency = app(SaveTaxAgency::class)->handle([
        'name' => 'HMRC',
        'flat_rate_income_account_id' => $otherIncome->id,
        'flat_rate_expense_account_id' => $misc->id,
    ], $agency)->fresh();

    expect($agency->flat_rate_income_account_id)->toBe($otherIncome->id)
        ->and($agency->flat_rate_expense_account_id)->toBe($misc->id)
        ->and($agency->flatRateScheme())->not->toBeNull();

    // Null turns the scheme off; the accounts stay for the returns already filed.
    $agency = app(SaveTaxAgency::class)->handle(['name' => 'HMRC', 'flat_rate_scheme' => null], $agency)->fresh();

    expect($agency->flat_rate_scheme)->toBeNull()
        ->and($agency->flatRateScheme())->toBeNull()
        ->and($agency->flat_rate_income_account_id)->toBe($otherIncome->id);

    // Off the scheme, a blank account is cleared.
    $agency = app(SaveTaxAgency::class)->handle(['name' => 'HMRC', 'flat_rate_scheme' => null, 'flat_rate_income_account_id' => null], $agency)->fresh();

    expect($agency->flat_rate_income_account_id)->toBeNull()
        ->and($agency->flat_rate_expense_account_id)->toBe($misc->id);

    // Back on, the missing account is found by its standard name, not duplicated.
    $agency = app(SaveTaxAgency::class)->handle(['name' => 'HMRC', 'flat_rate_scheme' => ['rates' => [['from' => '2026-07-01', 'basis_points' => 1650]]]], $agency)->fresh();

    expect($agency->flat_rate_income_account_id)->toBe($incomeId)
        ->and($agency->flat_rate_expense_account_id)->toBe($misc->id)
        ->and(Account::query()->count())->toBe($count);
});

it('creates a new agency already on the scheme', function () {
    $agency = app(SaveTaxAgency::class)->handle([
        'name' => 'Isle of Man Customs & Excise',
        'flat_rate_scheme' => ['rates' => [['from' => '2026-04-01', 'basis_points' => 1200]], 'left_on' => '2027-04-01'],
    ])->fresh();

    expect($agency->flatRateScheme()->toArray())->toBe(['rates' => [['from' => '2026-04-01', 'basis_points' => 1200]], 'left_on' => '2027-04-01'])
        ->and($agency->payableAccount->subtype)->toBe(AccountSubtype::TaxPayable)
        ->and($agency->flat_rate_income_account_id)->not->toBeNull()
        ->and($agency->flat_rate_expense_account_id)->not->toBeNull()
        ->and($agency->flat_rate_income_account_id)->not->toBe($agency->payable_account_id);
});

it('stores the rates oldest first and checks them', function (array $scheme, string $errorKey) {
    try {
        app(SaveTaxAgency::class)->handle(['name' => $this->agency->name, 'flat_rate_scheme' => $scheme], $this->agency);
        $this->fail('The scheme should have been refused.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey($errorKey);
    }

    expect($this->agency->fresh()->flat_rate_scheme)->toBeNull()
        ->and($this->agency->fresh()->flat_rate_income_account_id)->toBeNull()
        ->and(Account::query()->where('name', 'Irrecoverable VAT')->exists())->toBeFalse();
})->with([
    'no rates' => [['rates' => []], 'flat_rate_scheme.rates'],
    'rates missing' => [['left_on' => '2026-04-01'], 'flat_rate_scheme.rates'],
    'a rate of zero' => [['rates' => [['from' => '2026-04-01', 'basis_points' => 0]]], 'flat_rate_scheme.rates.0.basis_points'],
    'a rate of 100%' => [['rates' => [['from' => '2026-04-01', 'basis_points' => 10000]]], 'flat_rate_scheme.rates.0.basis_points'],
    'a rate that is not whole basis points' => [['rates' => [['from' => '2026-04-01', 'basis_points' => '16.5']]], 'flat_rate_scheme.rates.0.basis_points'],
    'a rate with no date' => [['rates' => [['from' => '', 'basis_points' => 1650]]], 'flat_rate_scheme.rates.0.from'],
    'a date that does not exist' => [['rates' => [['from' => '2026-02-30', 'basis_points' => 1650]]], 'flat_rate_scheme.rates.0.from'],
    'two rates from one date' => [['rates' => [['from' => '2026-04-01', 'basis_points' => 1550], ['from' => '2026-04-01', 'basis_points' => 1650]]], 'flat_rate_scheme.rates.1.from'],
    'leaving on the day the last rate starts' => [['rates' => [['from' => '2026-04-01', 'basis_points' => 1650]], 'left_on' => '2026-04-01'], 'flat_rate_scheme.left_on'],
    'leaving before the last rate starts' => [['rates' => [['from' => '2025-04-01', 'basis_points' => 1550], ['from' => '2026-04-01', 'basis_points' => 1650]], 'left_on' => '2026-01-01'], 'flat_rate_scheme.left_on'],
    'a leaving date that is not a date' => [['rates' => [['from' => '2026-04-01', 'basis_points' => 1650]], 'left_on' => 'soon'], 'flat_rate_scheme.left_on'],
]);

it('sorts the rates it is given', function () {
    $agency = app(SaveTaxAgency::class)->handle([
        'name' => $this->agency->name,
        'flat_rate_scheme' => [
            'rates' => [['from' => '2026-04-01', 'basis_points' => '1650'], ['from' => '2025-04-01', 'basis_points' => 1550]],
            'left_on' => '2026-04-02',
        ],
    ], $this->agency)->fresh();

    expect($agency->flat_rate_scheme)->toBe([
        'rates' => [['from' => '2025-04-01', 'basis_points' => 1550], ['from' => '2026-04-01', 'basis_points' => 1650]],
        'left_on' => '2026-04-02',
    ]);
});

it('refuses a scheme account that is a control account, the payable account or another organization’s', function () {
    $receivable = Account::query()->where('subtype', AccountSubtype::AccountsReceivable->value)->firstOrFail();
    $payables = Account::query()->where('subtype', AccountSubtype::AccountsPayable->value)->firstOrFail();

    $other = Company::factory()->forCountry(Country::UnitedKingdom)->create();
    $foreign = Account::withoutGlobalScopes()->where('company_id', $other->id)->where('code', '4000')->firstOrFail();

    $attempt = function (array $accounts): array {
        try {
            app(SaveTaxAgency::class)->handle([
                'name' => $this->agency->name,
                'flat_rate_scheme' => ['rates' => [['from' => '2026-04-01', 'basis_points' => 1650]]],
                ...$accounts,
            ], $this->agency);
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }

        return [];
    };

    expect($attempt(['flat_rate_income_account_id' => $receivable->id, 'flat_rate_expense_account_id' => $payables->id]))
        ->toBe(['flat_rate_income_account_id', 'flat_rate_expense_account_id'])
        ->and($attempt(['flat_rate_income_account_id' => $this->payable->id]))->toBe(['flat_rate_income_account_id'])
        ->and($attempt(['flat_rate_expense_account_id' => $this->payable->id]))->toBe(['flat_rate_expense_account_id'])
        ->and($attempt(['flat_rate_income_account_id' => $foreign->id]))->toBe(['flat_rate_income_account_id'])
        ->and($attempt(['flat_rate_expense_account_id' => 999999]))->toBe(['flat_rate_expense_account_id']);

    // Nothing was saved, and no account was created along the way.
    expect($this->agency->fresh()->flat_rate_scheme)->toBeNull()
        ->and(Account::query()->where('name', 'Flat Rate Scheme VAT Adjustment')->exists())->toBeFalse();
});

it('refuses the scheme for a company that does not file a UK VAT return', function () {
    $ca = Company::factory()->create();
    app()->instance('current_company', $ca);

    $agency = TaxCode::where('code', 'GST')->firstOrFail()->agency;
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();

    $refused = function (array $data) use ($agency): bool {
        try {
            app(SaveTaxAgency::class)->handle(['name' => $agency->name, ...$data], $agency);
        } catch (ValidationException $e) {
            return array_keys($e->errors()) === ['flat_rate_scheme'];
        }

        return false;
    };

    expect($refused(['flat_rate_scheme' => ['rates' => [['from' => '2026-04-01', 'basis_points' => 1650]]]]))->toBeTrue()
        ->and($refused(['flat_rate_income_account_id' => $income->id]))->toBeTrue()
        ->and($refused(['flat_rate_expense_account_id' => $income->id]))->toBeTrue();

    // Blank keys from a shared form are let through, and change nothing.
    $saved = app(SaveTaxAgency::class)->handle([
        'name' => 'Renamed',
        'flat_rate_scheme' => null,
        'flat_rate_income_account_id' => null,
        'flat_rate_expense_account_id' => '',
    ], $agency)->fresh();

    expect($saved->name)->toBe('Renamed')
        ->and($saved->flat_rate_scheme)->toBeNull()
        ->and($saved->flat_rate_income_account_id)->toBeNull()
        ->and($saved->flatRateScheme())->toBeNull()
        ->and(Account::query()->where('name', 'Irrecoverable VAT')->exists())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| 9. Voids: across periods, and with one line left off the return
|--------------------------------------------------------------------------
*/

it('repays the VAT reclaimed outside the scheme when the purchase is voided in a later period', function () {
    frsJoinScheme();
    $van = frsBill('2026-03-01', [[500000, $this->standard]]);   // £5,000.00 + £1,000.00 VAT
    $lineId = frsLineIdFor(frsFigures(), Bill::class, $van->id);

    app(BillPoster::class)->void($van, CarbonImmutable::parse('2026-04-20'));

    $q2Start = CarbonImmutable::parse('2026-04-01');
    $q2End = CarbonImmutable::parse('2026-06-30');

    // While no filed return has reclaimed the VAT, the void is in the scheme
    // like any input VAT, and the reviewer can tick it.
    $before = frsFigures([], [], $q2Start, $q2End);

    expect($before->returnLines())->toHaveCount(1)
        ->and($before->returnLines()->first()['scheme'])->toBe(FlatRateTreatment::InScheme->value)
        ->and($before->flatRate->inputVatNotReclaimedCents())->toBe(-100000)
        ->and($before->netCents)->toBe(0);

    // Q1 reclaims the £1,000 in Box 4, outside the scheme.
    $q1 = app(TaxReturnFiler::class)->file(frsDraft([$lineId]));

    expect($q1->vat_boxes['box4'])->toBe(100000)
        ->and($q1->vat_boxes['box7'])->toBe(500000)
        ->and($q1->net_cents)->toBe(-100000)
        ->and($q1->lines->pluck('flat_rate_treatment')->all())->toBe([FlatRateTreatment::Outside]);

    // So the void in Q2 pays it back: outside the scheme with the purchase
    // it reverses, and not something the reviewer can bring back in.
    $q2 = frsFigures([], [], $q2Start, $q2End);
    $reversal = $q2->returnLines()->first();

    expect($reversal['is_reversal'])->toBeTrue()
        ->and($reversal['scheme'])->toBe(FlatRateTreatment::OutsideWithOriginal->value)
        ->and(FlatRateTreatment::OutsideWithOriginal->isOutside())->toBeTrue()
        ->and(FlatRateTreatment::OutsideWithOriginal->canBeChanged())->toBeFalse()
        ->and(FlatRateTreatment::OutsideWithOriginal->fixedReason())->not->toBeNull()
        ->and(FlatRateTreatment::Outside->fixedReason())->toBeNull()
        ->and($q2->flatRate->inputVatNotReclaimedCents())->toBe(0)
        ->and($q2->flatRate->outsideInputVatCents())->toBe(-100000)
        ->and($q2->flatRate->outsideNetPurchasesCents())->toBe(-500000)
        ->and($q2->flatRate->effectOnNetCents())->toBe(0)
        ->and($q2->netCents)->toBe(100000);

    $boxes = frsBoxes($q2, $q2Start, $q2End);

    expect($boxes->box1)->toBe(0)
        ->and($boxes->box4)->toBe(-100000)
        ->and($boxes->box5)->toBe(100000)
        ->and($boxes->box7)->toBe(-500000);

    // A tick on it changes nothing, and is not what decides it.
    expect(frsFigures([(int) $reversal['journal_line_id']], [], $q2Start, $q2End)->netCents)->toBe(100000);

    // Q1's £1,000 refund was never received, so Q2 is filed accepting that.
    $filed = app(TaxReturnFiler::class)->file(frsDraft([], '2026-04-01', '2026-06-30'), -100000);

    // Nothing is swept: Irrecoverable VAT is untouched and VAT Payable is clear.
    expect($filed->net_cents)->toBe(100000)
        ->and($filed->adjustment_journal_entry_id)->toBeNull()
        ->and($filed->lines->pluck('flat_rate_treatment')->all())->toBe([FlatRateTreatment::OutsideWithOriginal])
        ->and(frsBalance($this->agency->flatRateExpenseAccount, '2026-06-30'))->toBe(0)
        ->and(frsBalance($this->payable, '2026-06-30'))->toBe(0);

    // Voiding Q1 withdraws what the void was following.
    app(TaxReturnFiler::class)->void($filed, 'Amending');
    app(TaxReturnFiler::class)->void($q1, 'Amending');

    expect(frsFigures([], [], $q2Start, $q2End)->returnLines()->first()['scheme'])->toBe(FlatRateTreatment::InScheme->value);
});

it('takes the VAT paid in full back in full when a sale outside the scheme is voided in a later period', function () {
    frsJoinScheme();
    $van = frsInvoice('2026-02-25', [[300000, $this->standard]]);   // capital goods: £3,000.00 + £600.00 VAT
    $lineId = frsLineIdFor(frsFigures(), Invoice::class, $van->id);

    $q1 = app(TaxReturnFiler::class)->file(frsDraft([$lineId]));

    expect($q1->vat_boxes['box1'])->toBe(60000)
        ->and($q1->vat_boxes['box6'])->toBe(300000);

    app(InvoicePoster::class)->void($van, CarbonImmutable::parse('2026-04-20'));

    $q2Start = CarbonImmutable::parse('2026-04-01');
    $q2End = CarbonImmutable::parse('2026-06-30');
    $q2 = frsFigures([], [], $q2Start, $q2End);

    // Not −£3,600 of turnover at 16.5% (£594): the £600 paid, in full.
    expect($q2->returnLines()->first()['scheme'])->toBe(FlatRateTreatment::OutsideWithOriginal->value)
        ->and($q2->flatRate->turnoverCents())->toBe(0)
        ->and($q2->flatRate->flatRateVatCents())->toBe(0)
        ->and($q2->flatRate->outsideVatOnSalesCents())->toBe(-60000)
        ->and($q2->flatRate->outsideNetSalesCents())->toBe(-300000)
        ->and($q2->netCents)->toBe(-60000);

    $boxes = frsBoxes($q2, $q2Start, $q2End);

    expect($boxes->box1)->toBe(-60000)
        ->and($boxes->box6)->toBe(-300000);
});

it('leaves a void in the scheme when the filed return kept its transaction in the scheme', function () {
    frsJoinScheme();
    $bill = frsBill('2026-02-20', [[100000, $this->standard]]);   // £200.00 swept in Q1

    $q1 = app(TaxReturnFiler::class)->file(frsDraft());

    expect($q1->lines->pluck('flat_rate_treatment')->all())->toBe([FlatRateTreatment::InScheme])
        ->and(frsBalance($this->agency->flatRateExpenseAccount))->toBe(20000);

    app(BillPoster::class)->void($bill, CarbonImmutable::parse('2026-04-20'));

    $q2Start = CarbonImmutable::parse('2026-04-01');
    $q2End = CarbonImmutable::parse('2026-06-30');
    $q2 = frsFigures([], [], $q2Start, $q2End);

    // The sweep is undone: nothing was reclaimed, so nothing is repaid.
    expect($q2->returnLines()->first()['scheme'])->toBe(FlatRateTreatment::InScheme->value)
        ->and($q2->flatRate->inputVatNotReclaimedCents())->toBe(-20000)
        ->and($q2->netCents)->toBe(0)
        ->and(frsBoxes($q2, $q2Start, $q2End)->box4)->toBe(0);

    app(TaxReturnFiler::class)->file(frsDraft([], '2026-04-01', '2026-06-30'));

    expect(frsBalance($this->agency->flatRateExpenseAccount, '2026-06-30'))->toBe(0)
        ->and(frsBalance($this->payable, '2026-06-30'))->toBe(0);
});

it('counts each half of a same-period void on its own when one is left off the return', function () {
    $invoice = frsInvoice('2026-02-10', [[1000000, $this->standard]]);   // £10,000.00 + £2,000.00 VAT
    app(InvoicePoster::class)->void($invoice, CarbonImmutable::parse('2026-03-02'));

    $lines = frsFigures()->returnLines();
    $originalId = (int) $lines->first(fn (array $line) => ! $line['is_reversal'])['journal_line_id'];
    $reversalId = (int) $lines->first(fn (array $line) => $line['is_reversal'])['journal_line_id'];

    // Under the normal rules Box 6 follows the line that stays on the return.
    expect(frsBoxes(frsFigures())->toArray())->toMatchArray(['box1' => 0, 'box6' => 0])
        ->and(frsBoxes(frsFigures([], [$reversalId]))->toArray())->toMatchArray(['box1' => 200000, 'box6' => 1000000])
        ->and(frsBoxes(frsFigures([], [$originalId]))->toArray())->toMatchArray(['box1' => -200000, 'box6' => -1000000])
        ->and(frsBoxes(frsFigures([], [$originalId, $reversalId]))->toArray())->toMatchArray(['box1' => 0, 'box6' => 0]);

    frsJoinScheme();

    // Both on the return: the sale and its void cancel out.
    expect(frsFigures()->flatRate->turnoverCents())->toBe(0)
        ->and(frsFigures()->netCents)->toBe(0);

    // The void left off: the invoice counts in full, at its value with VAT.
    $withoutReversal = frsFigures([], [$reversalId]);

    expect($withoutReversal->flatRate->turnoverCents())->toBe(1200000)
        ->and($withoutReversal->flatRate->vatChargedCents())->toBe(200000)
        ->and($withoutReversal->flatRate->flatRateVatCents())->toBe(198000)
        ->and($withoutReversal->netCents)->toBe(198000)
        ->and(frsBoxes($withoutReversal)->toArray())->toMatchArray(['box1' => 198000, 'box6' => 1200000]);

    // The invoice left off: only its void counts.
    $withoutOriginal = frsFigures([], [$originalId]);

    expect($withoutOriginal->flatRate->turnoverCents())->toBe(-1200000)
        ->and($withoutOriginal->flatRate->flatRateVatCents())->toBe(-198000)
        ->and($withoutOriginal->netCents)->toBe(-198000)
        ->and(frsBoxes($withoutOriginal)->toArray())->toMatchArray(['box1' => -198000, 'box6' => -1200000]);

    // Both left off: nothing of the document is on the return.
    $without = frsFigures([], [$originalId, $reversalId]);

    expect($without->flatRate->turnoverCents())->toBe(0)
        ->and($without->netCents)->toBe(0);

    // Ticked outside with the void left off: the VAT in full, the value before VAT.
    $outside = frsFigures([$originalId], [$reversalId]);

    expect($outside->flatRate->turnoverCents())->toBe(0)
        ->and($outside->flatRate->outsideVatOnSalesCents())->toBe(200000)
        ->and($outside->flatRate->outsideNetSalesCents())->toBe(1000000)
        ->and(frsBoxes($outside)->toArray())->toMatchArray(['box1' => 200000, 'box6' => 1000000]);
});

/*
|--------------------------------------------------------------------------
| 10. Voided manual journal entries on the VAT account
|--------------------------------------------------------------------------
*/

it('cancels a voided manual journal on the VAT account out, with nothing owing and nothing swept', function () {
    frsJoinScheme();

    $credit = frsJournal('2026-02-12', [[$this->expenseAccount, 5000, 0], [$this->payable, 0, 5000]]);
    app(JournalPoster::class)->void($credit, CarbonImmutable::parse('2026-02-13'));

    $debit = frsJournal('2026-02-14', [[$this->payable, 3000, 0], [$this->expenseAccount, 0, 3000]]);
    app(JournalPoster::class)->void($debit, CarbonImmutable::parse('2026-02-15'));

    $figures = frsFigures();
    $rows = $figures->returnLines()->map(fn (array $line) => [$line['bucket'], $line['amount_cents'], $line['scheme']])->all();

    // Each reversal takes the bucket and the treatment of the line it undoes.
    expect($rows)->toBe([
        ['collected', 5000, FlatRateTreatment::AlwaysOutside->value],
        ['collected', -5000, FlatRateTreatment::AlwaysOutside->value],
        ['paid', 3000, FlatRateTreatment::InScheme->value],
        ['paid', -3000, FlatRateTreatment::InScheme->value],
    ])
        ->and($figures->collectedCents)->toBe(0)
        ->and($figures->paidCents)->toBe(0)
        ->and($figures->flatRate->outsideVatOnSalesCents())->toBe(0)
        ->and($figures->flatRate->inputVatNotReclaimedCents())->toBe(0)
        ->and($figures->netCents)->toBe(0)
        ->and($figures->differenceCents())->toBe(0);

    $boxes = frsBoxes($figures);

    expect($boxes->box1)->toBe(0)
        ->and($boxes->box4)->toBe(0);

    // Nothing to post: no phantom Irrecoverable VAT.
    $filed = app(TaxReturnFiler::class)->file(frsDraft());

    expect($filed->adjustment_journal_entry_id)->toBeNull()
        ->and(frsBalance($this->agency->flatRateExpenseAccount))->toBe(0)
        ->and(frsBalance($this->payable))->toBe(0);
});

it('undoes the sweep when a manual journal debit is voided in a later period, and repays it when it was reclaimed', function () {
    frsJoinScheme();

    $swept = frsJournal('2026-02-14', [[$this->payable, 3000, 0], [$this->expenseAccount, 0, 3000]]);
    $reclaimed = frsJournal('2026-02-16', [[$this->payable, 7000, 0], [$this->expenseAccount, 0, 7000]]);
    $reclaimedLineId = (int) $reclaimed->lines->firstWhere('account_id', $this->payable->id)->id;

    // Q1: £30 swept to Irrecoverable VAT, £70 reclaimed outside the scheme.
    $q1 = app(TaxReturnFiler::class)->file(frsDraft([$reclaimedLineId]));

    expect($q1->vat_boxes['box4'])->toBe(7000)
        ->and($q1->net_cents)->toBe(-7000)
        ->and(frsBalance($this->agency->flatRateExpenseAccount))->toBe(3000);

    app(JournalPoster::class)->void($swept, CarbonImmutable::parse('2026-04-10'));
    app(JournalPoster::class)->void($reclaimed, CarbonImmutable::parse('2026-04-11'));

    $q2Start = CarbonImmutable::parse('2026-04-01');
    $q2End = CarbonImmutable::parse('2026-06-30');
    $q2 = frsFigures([], [], $q2Start, $q2End);
    $rows = $q2->returnLines()->map(fn (array $line) => [$line['bucket'], $line['amount_cents'], $line['scheme']])->all();

    // Both are input VAT coming back, not VAT due in full on a fixed line.
    expect($rows)->toBe([
        ['paid', -3000, FlatRateTreatment::InScheme->value],
        ['paid', -7000, FlatRateTreatment::OutsideWithOriginal->value],
    ])
        ->and($q2->flatRate->inputVatNotReclaimedCents())->toBe(-3000)
        ->and($q2->flatRate->outsideInputVatCents())->toBe(-7000)
        ->and($q2->netCents)->toBe(7000);

    $boxes = frsBoxes($q2, $q2Start, $q2End);

    expect($boxes->box1)->toBe(0)
        ->and($boxes->box4)->toBe(-7000);

    // Q1's £70 refund was never received, so Q2 is filed accepting that.
    app(TaxReturnFiler::class)->file(frsDraft([], '2026-04-01', '2026-06-30'), -7000);

    expect(frsBalance($this->agency->flatRateExpenseAccount, '2026-06-30'))->toBe(0)
        ->and(frsBalance($this->payable, '2026-06-30'))->toBe(0);
});

/*
|--------------------------------------------------------------------------
| 11. More SaveTaxAgency rules
|--------------------------------------------------------------------------
*/

it('numbers the scheme accounts past a merged-away account that still holds its code', function () {
    // Codes are unique per organization whatever became of the account, and a
    // merge soft-deletes the loser with its code intact.
    $consulting = app(SaveAccount::class)->handle(['code' => '4010', 'name' => 'Consulting Income', 'subtype' => AccountSubtype::Income->value, 'is_active' => true]);
    $training = app(SaveAccount::class)->handle(['code' => '6110', 'name' => 'Training', 'subtype' => AccountSubtype::Expense->value, 'is_active' => true]);

    app(MergeAccounts::class)->handle($consulting, $this->income);
    $training->delete();

    expect(Account::query()->whereIn('code', ['4010', '6110'])->exists())->toBeFalse()
        ->and(Account::withTrashed()->whereIn('code', ['4010', '6110'])->count())->toBe(2);

    $agency = frsJoinScheme();

    expect($agency->flatRateIncomeAccount->code)->toBe('4020')
        ->and($agency->flatRateIncomeAccount->name)->toBe('Flat Rate Scheme VAT Adjustment')
        ->and($agency->flatRateExpenseAccount->code)->toBe('6120')
        ->and($agency->flatRateExpenseAccount->name)->toBe('Irrecoverable VAT');
});

it('refuses to move the payable account onto one of the scheme accounts', function () {
    $agency = frsJoinScheme();
    $incomeId = (int) $agency->flat_rate_income_account_id;
    $expenseId = (int) $agency->flat_rate_expense_account_id;

    $errorKeys = function (array $data) use ($agency): array {
        try {
            app(SaveTaxAgency::class)->handle(['name' => $agency->name, ...$data], $agency->fresh());
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }

        return [];
    };

    // With no scheme key in the call at all — an API PATCH of the payable account.
    expect($errorKeys(['payable_account_id' => $incomeId]))->toBe(['payable_account_id'])
        ->and($errorKeys(['payable_account_id' => $expenseId]))->toBe(['payable_account_id'])
        // With the scheme keys present and blank, as the settings dialog sends them.
        ->and($errorKeys([
            'payable_account_id' => $incomeId,
            'flat_rate_scheme' => $agency->flat_rate_scheme,
            'flat_rate_income_account_id' => null,
            'flat_rate_expense_account_id' => null,
        ]))->toBe(['payable_account_id'])
        // Sent together, the scheme account is the one named.
        ->and($errorKeys(['payable_account_id' => $incomeId, 'flat_rate_income_account_id' => $incomeId]))->toBe(['flat_rate_income_account_id'])
        ->and($agency->fresh()->payable_account_id)->toBe($this->payable->id);

    // Off the scheme the stored accounts are not in use, so the payable
    // account may move there — but the scheme can't come back on over it.
    app(SaveTaxAgency::class)->handle(['name' => $agency->name, 'flat_rate_scheme' => null], $agency->fresh());
    app(SaveTaxAgency::class)->handle(['name' => $agency->name, 'payable_account_id' => $incomeId], $agency->fresh());

    expect($agency->fresh()->payable_account_id)->toBe($incomeId)
        ->and($errorKeys(['flat_rate_scheme' => ['rates' => [['from' => '2026-04-01', 'basis_points' => 1650]]]]))
        ->toBe(['flat_rate_income_account_id'])
        ->and($agency->fresh()->flat_rate_scheme)->toBeNull();
});

it('refuses to file while the payable account is also a scheme account', function () {
    frsJoinScheme();
    frsInvoice('2026-02-10', [[1000000, $this->standard]]);
    $draft = frsDraft();

    // A setup SaveTaxAgency would refuse, written straight to the row.
    $this->agency->forceFill(['flat_rate_income_account_id' => $this->payable->id])->save();

    expect(fn () => app(TaxReturnFiler::class)->file($draft))
        ->toThrow(PostingValidationException::class, 'payable account');

    expect($draft->fresh()->status)->toBe(TaxReturnStatus::Draft)
        ->and(JournalEntry::query()->where('source_type', TaxReturn::class)->exists())->toBeFalse();
});

it('refuses a foreign-currency account as a scheme account', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'EUR');
    $this->company->refresh();

    $euroBank = app(SaveAccount::class)->handle([
        'code' => '1055',
        'name' => 'EUR Bank',
        'subtype' => AccountSubtype::Bank->value,
        'currency_code' => 'EUR',
        'is_active' => true,
    ]);

    expect($euroBank->fresh()->isForeignCurrency())->toBeTrue();

    foreach (['flat_rate_income_account_id', 'flat_rate_expense_account_id'] as $column) {
        try {
            app(SaveTaxAgency::class)->handle([
                'name' => $this->agency->name,
                'flat_rate_scheme' => ['rates' => [['from' => '2026-04-01', 'basis_points' => 1650]]],
                $column => $euroBank->id,
            ], $this->agency);
            $this->fail('The foreign-currency account should have been refused.');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKeys([$column])
                ->and($e->errors()[$column][0])->toContain('foreign-currency');
        }
    }

    expect($this->agency->fresh()->flat_rate_scheme)->toBeNull();
});

it('drops a tick when its document is edited, the way an exclusion is dropped', function () {
    frsJoinScheme();
    $van = frsBill('2026-03-01', [[500000, $this->standard]]);
    $lineId = frsLineIdFor(frsFigures(), Bill::class, $van->id);

    expect(frsFigures([$lineId])->flatRate->outsideInputVatCents())->toBe(100000);

    // Saving an edit reposts the entry in place, and the ledger writes its
    // VAT line again under a new id.
    app(BillPoster::class)->repost($van->fresh());

    $after = frsFigures([$lineId]);

    // Back to the cautious default until the reviewer ticks it again.
    expect(frsLineIdFor($after, Bill::class, $van->id))->not->toBe($lineId)
        ->and($after->flatRate->outsideInputVatCents())->toBe(0)
        ->and($after->flatRate->inputVatNotReclaimedCents())->toBe(100000);
});
