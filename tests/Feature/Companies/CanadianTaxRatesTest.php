<?php

use App\Enums\Country;
use App\Models\Account;
use App\Models\Company;
use App\Models\TaxCode;
use App\Support\Tax\ProvincialSalesTax;

/*
 * The tax codes a new Canadian organization starts with, pinned to the rates the
 * governments publish. Checked 2026-12-20 against:
 *
 * - GST, HST and every provincial rate: CRA, "GST/HST calculator (and rates)",
 *   table "on or after April 1, 2025"
 *   https://www.canada.ca/en/revenue-agency/services/tax/businesses/topics/gst-hst-businesses/charge-collect-which-rate/calculator.html
 * - Nova Scotia, 14% from April 1, 2025 (15% before): CRA, GST/HST Notice 342
 *   https://www.canada.ca/en/revenue-agency/services/forms-publications/publications/notice342/nova-scotia-hst-rate-decrease-questions-answers-general-transitional-rules-personal-property-services.html
 * - BC PST 7%: https://www2.gov.bc.ca/gov/content/taxes/sales-taxes/pst
 * - Saskatchewan PST 6%: https://www.saskatchewan.ca/business/taxes-licensing-and-reporting/provincial-taxes-policies-and-bulletins/provincial-sales-tax
 * - Manitoba RST 7%: https://www.gov.mb.ca/finance/taxation/taxes/retail.html
 * - Quebec QST 9.975% since January 1, 2013: https://www.revenuquebec.ca/en/businesses/consumption-taxes/gsthst-and-qst/basic-rules-for-applying-the-gsthst-and-qst/tables-of-gst-and-qst-rates/
 *
 * When a rate changes, existing organizations keep their codes: a code has one
 * rate, and older documents use it.
 */

/** @var array<string, array{0: string, 1: float, 2: bool}> code => [name, basis points, recoverable] */
const CANADIAN_TAX_RATES_FEDERAL = [
    'GST' => ['GST (5%)', 500.0, true],
    'HST-ON' => ['HST Ontario (13%)', 1300.0, true],
    'HST-NS' => ['HST Nova Scotia (14%)', 1400.0, true],
    'HST-NB' => ['HST New Brunswick (15%)', 1500.0, true],
    'HST-NL' => ['HST Newfoundland and Labrador (15%)', 1500.0, true],
    'HST-PE' => ['HST Prince Edward Island (15%)', 1500.0, true],
    'ZR' => ['Zero-rated (0%)', 0.0, true],
    'EX' => ['Exempt', 0.0, false],
];

/** @var array<string, array{0: string, 1: string, 2: float, 3: bool}> province => [code, name, basis points, recoverable] */
const CANADIAN_TAX_RATES_PROVINCIAL = [
    'BC' => ['PST-BC', 'PST (7%)', 700.0, false],
    'SK' => ['PST-SK', 'PST (6%)', 600.0, false],
    'MB' => ['RST-MB', 'RST (7%)', 700.0, false],
    'QC' => ['QST-QC', 'QST (9.975%)', 997.5, true],
];

it('starts a new organization in :dataset with the tax codes at the published rates', function (string $region) {
    $company = Company::factory()->forCountry(Country::Canada, $region)->create();

    $expected = CANADIAN_TAX_RATES_FEDERAL;

    if (isset(CANADIAN_TAX_RATES_PROVINCIAL[$region])) {
        [$code, $name, $basisPoints, $recoverable] = CANADIAN_TAX_RATES_PROVINCIAL[$region];
        $expected[$code] = [$name, $basisPoints, $recoverable];
    }

    $seeded = TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->where('is_active', true)->get()
        ->mapWithKeys(fn (TaxCode $code) => [$code->code => [$code->name, (float) $code->rate_basis_points, $code->is_recoverable]])
        ->all();

    ksort($expected);
    ksort($seeded);

    expect($seeded)->toBe($expected);
})->with(array_keys(Country::Canada->regions()));

it('collects every HST code on the GST/HST agency', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'PE')->create();
    $gstPayable = Account::withoutGlobalScopes()->where('company_id', $company->id)->where('code', '2200')->firstOrFail();

    $hst = TaxCode::withoutGlobalScopes()->with(['agency' => fn ($agency) => $agency->withoutGlobalScopes()])
        ->where('company_id', $company->id)->where('code', 'like', 'HST-%')->get();

    expect($hst)->toHaveCount(5)
        ->and($hst->pluck('agency.name')->unique()->all())->toBe(['Canada Revenue Agency'])
        ->and($hst->pluck('agency.payable_account_id')->unique()->all())->toBe([$gstPayable->id]);
});

it('names each HST code after its own province', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'NB')->create();
    $provinces = Country::Canada->regions();

    $hst = TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->where('code', 'like', 'HST-%')->pluck('name', 'code');

    expect($hst->keys()->all())->toEqualCanonicalizing(['HST-ON', 'HST-NS', 'HST-NB', 'HST-NL', 'HST-PE']);

    foreach ($hst as $code => $name) {
        expect($name)->toStartWith('HST '.$provinces[substr($code, 4)].' (');
    }
});

it('charges 140.00 HST on a 1,000.00 sale in Nova Scotia', function () {
    $company = Company::factory()->forCountry(Country::Canada, 'NS')->create();

    $code = TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->where('code', 'HST-NS')->firstOrFail();

    expect($code->taxFor(100000))->toBe(14000);
});

it('has a pinned rate for every province that levies its own sales tax', function () {
    expect(array_map(fn (ProvincialSalesTax $tax) => $tax->value, ProvincialSalesTax::cases()))
        ->toEqualCanonicalizing(array_keys(CANADIAN_TAX_RATES_PROVINCIAL));
});

it('shows the new codes in French', function () {
    app()->setLocale('fr');

    expect(new TaxCode(['code' => 'HST-NB', 'name' => 'HST New Brunswick (15%)']))
        ->label()->toBe('TVH-N.-B.')
        ->displayName()->toBe('TVH Nouveau-Brunswick (15 %)')
        ->and((new TaxCode(['name' => 'HST Nova Scotia (14%)']))->displayName())->toBe('TVH Nouvelle-Écosse (14 %)')
        // Organizations set up earlier still have the old name.
        ->and((new TaxCode(['name' => 'HST Nova Scotia (15%)']))->displayName())->toBe('TVH Nouvelle-Écosse (15 %)');
});
