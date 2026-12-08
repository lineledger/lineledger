<?php

use App\Actions\MasterData\SaveTaxAgency;
use App\Enums\BillType;
use App\Enums\Country;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\TaxCode;
use App\Services\Insights\Detectors\SalesTaxSetAsideDetector;
use App\Services\Posting\BillPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\TaxCalculator;
use Carbon\CarbonImmutable;

/*
|--------------------------------------------------------------------------
| "Sales tax to set aside" under the UK VAT Flat Rate Scheme (issue #323)
|--------------------------------------------------------------------------
|
| A business on the scheme owes a flat percentage of its VAT-inclusive turnover
| and reclaims no input VAT, so the insight takes its figure from the tax
| return's own sums. An agency that is not on the scheme is netted from the
| ledger exactly as before. Detectors run without the current_company binding.
|
*/

afterEach(fn () => app()->forgetInstance('current_company'));

/**
 * A UK company with £10,000 + £2,000 VAT invoiced and a £1,000 + £200 VAT bill,
 * both in May 2026. Left bound as the current company.
 */
function frsInsightCompany(string $name, int $invoiceNetPence = 1000000): Company
{
    $company = Company::factory()->forCountry(Country::UnitedKingdom)->create([
        'name' => $name,
        'address_region' => 'ENG',
        'fiscal_year_start_month' => 4,
    ]);
    app()->instance('current_company', $company);

    $vat = TaxCode::where('code', 'VAT')->firstOrFail();
    $line = function (int $netPence, string $accountCode) use ($vat): array {
        $totals = app(TaxCalculator::class)->line('1', $netPence, $vat);

        return [
            'account_id' => Account::query()->where('code', $accountCode)->firstOrFail()->id,
            'description' => 'Standard rated',
            'quantity' => '1',
            'unit_price_cents' => $netPence,
            'tax_code_id' => $vat->id,
            'line_subtotal_cents' => $totals['subtotal_cents'],
            'line_tax_cents' => $totals['tax_cents'],
            'line_total_cents' => $totals['total_cents'],
            'line_order' => 0,
        ];
    };

    $invoice = Invoice::create([
        'contact_id' => Contact::create(['display_name' => 'Customer Ltd', 'is_customer' => true])->id,
        'invoice_no' => 'INV-'.uniqid(),
        'invoice_date' => '2026-05-10',
        'due_date' => '2026-05-10',
    ]);
    $invoice->lines()->create($line($invoiceNetPence, '4000'));
    app(InvoicePoster::class)->post($invoice);

    $bill = Bill::create([
        'contact_id' => Contact::create(['display_name' => 'Supplier Ltd', 'is_vendor' => true])->id,
        'bill_type' => BillType::Vendor->value,
        'bill_no' => 'B-'.uniqid(),
        'bill_date' => '2026-05-12',
        'due_date' => '2026-05-12',
    ]);
    $bill->lines()->create($line(100000, '6040'));
    app(BillPoster::class)->post($bill);

    return $company;
}

/**
 * Put the bound company's VAT agency on the scheme at 16.5% from April 2025.
 */
function frsInsightJoinScheme(): void
{
    $agency = TaxCode::where('code', 'VAT')->firstOrFail()->agency;

    app(SaveTaxAgency::class)->handle([
        'name' => $agency->name,
        'flat_rate_scheme' => ['rates' => [['from' => '2025-04-01', 'basis_points' => 1650]], 'left_on' => null],
    ], $agency);
}

/**
 * Run the detector the way the daily job does: with no company bound.
 */
function frsInsightDetect(Company $company): array
{
    app()->forgetInstance('current_company');

    return app(SalesTaxSetAsideDetector::class)->detect($company, CarbonImmutable::parse('2026-06-30', $company->timezone ?: 'UTC'));
}

it('nets collected against input credits for an agency that is not on the scheme, as before', function () {
    $company = frsInsightCompany('Standard VAT Ltd');

    $candidates = frsInsightDetect($company);

    expect($candidates)->toHaveCount(1)
        // £2,000 collected less £200 of input VAT, and no key the insight
        // did not carry before (the date's display format is not under test).
        ->and($candidates[0]->facts)->toBe([
            'net_cents' => 180000,
            'net_display' => '£1,800',
            'agency_name' => 'HM Revenue & Customs',
            'since_date' => '2026-04-01',
            'since_date_display' => $candidates[0]->facts['since_date_display'],
        ])
        ->and($candidates[0]->body)->toContain('tax collected has exceeded input credits by £1,800')
        ->and($candidates[0]->body)->not->toContain('Flat Rate Scheme');
});

it('sets aside the flat rate VAT for an agency on the scheme', function () {
    $company = frsInsightCompany('Flat Rate Ltd');
    frsInsightJoinScheme();

    $candidates = frsInsightDetect($company);

    expect($candidates)->toHaveCount(1)
        ->and($candidates[0]->key)->toBe('sales-tax-set-aside')
        // 16.5% of £12,000 turnover; the £200 of input VAT is not reclaimed.
        ->and($candidates[0]->facts['net_cents'])->toBe(198000)
        ->and($candidates[0]->facts['net_display'])->toBe('£1,980')
        ->and($candidates[0]->facts['flat_rate_scheme'])->toBeTrue()
        ->and($candidates[0]->headline)->toContain('£1,980')
        ->and($candidates[0]->body)->toContain('the VAT you owe under the Flat Rate Scheme has reached £1,980')
        ->and($candidates[0]->body)->not->toContain('input credits');
});

it('reads only the organization’s own books when nothing is bound', function () {
    // Another organization on the scheme, with five times the sales.
    frsInsightCompany('Other Flat Rate Ltd', 5000000);
    frsInsightJoinScheme();

    $company = frsInsightCompany('Flat Rate Ltd');
    frsInsightJoinScheme();

    $candidates = frsInsightDetect($company);

    expect($candidates)->toHaveCount(1)
        ->and($candidates[0]->facts['net_cents'])->toBe(198000);
});

it('speaks up where collected less input credits alone would stay under the threshold', function () {
    // £2,600 + £520 VAT invoiced, £200 of input VAT: £320 by the old sum.
    $company = frsInsightCompany('Small Flat Rate Ltd', 260000);

    expect(frsInsightDetect($company))->toBe([]);

    // On the scheme the £200 is not reclaimed: 16.5% of £3,120 is £514.80.
    app()->instance('current_company', $company);
    frsInsightJoinScheme();

    $candidates = frsInsightDetect($company);

    expect($candidates)->toHaveCount(1)
        ->and($candidates[0]->facts['net_cents'])->toBe(51480);
});
