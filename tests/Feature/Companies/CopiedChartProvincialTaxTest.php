<?php

use App\Actions\Companies\CreateCompany;
use App\Enums\Country;
use App\Models\Account;
use App\Models\Company;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\User;
use App\Support\Defaults\ChartTemplateBuilder;
use Livewire\Livewire;

/*
 * A chart copied from another organization brings its own provincial sales tax
 * account (2210). The new organization's province takes that account over only
 * when it is for the same tax.
 */

afterEach(fn () => app()->forgetInstance('current_company'));

/** Copy $source's chart into a new organization in $region, as the setup wizard does. */
function copiedChartProvincialTaxOrganization(Company $source, string $region): Company
{
    $accounts = Account::withoutGlobalScopes()->where('company_id', $source->id)->orderBy('code')->get();
    $rows = ChartTemplateBuilder::fromCompanyAccounts($accounts);

    return app(CreateCompany::class)->handle(
        user: User::factory()->create(),
        name: 'Copied Chart Ltd',
        country: Country::Canada,
        regionCode: $region,
        pendingChartAccounts: ChartTemplateBuilder::toSeedRows($rows, array_column($rows, 'code')),
    );
}

/** @return array{0: string, 1: list<string>, 2: list<string>} account 2210's name, its agencies and their codes */
function copiedChartProvincialTaxSetup(Company $company): array
{
    $account = Account::withoutGlobalScopes()->where('company_id', $company->id)->where('code', '2210')->firstOrFail();
    $agencies = TaxAgency::withoutGlobalScopes()->where('company_id', $company->id)->where('payable_account_id', $account->id)->pluck('name', 'id');

    return [
        $account->name,
        $agencies->values()->all(),
        TaxCode::withoutGlobalScopes()->whereIn('agency_id', $agencies->keys())->pluck('code')->all(),
    ];
}

/** An organization in $region that has renamed its provincial tax account and agency. */
function copiedChartProvincialTaxRenamedSource(string $region, string $accountName, string $agencyName): Company
{
    $source = Company::factory()->forCountry(Country::Canada, $region)->create();
    $account = Account::withoutGlobalScopes()->where('company_id', $source->id)->where('code', '2210')->firstOrFail();
    $account->update(['name' => $accountName]);
    TaxAgency::withoutGlobalScopes()->where('payable_account_id', $account->id)->update(['name' => $agencyName]);

    return $source;
}

it('does not put another province\'s tax on a copied account', function (string $from, string $name, string $to) {
    $source = Company::factory()->forCountry(Country::Canada, $from)->create();
    Account::withoutGlobalScopes()->where('company_id', $source->id)->where('code', '2210')->update(['name' => $name]);

    $copy = copiedChartProvincialTaxOrganization($source, $to);

    expect(copiedChartProvincialTaxSetup($copy))->toBe([$name, [], []])
        ->and($copy->provincialTaxAgency())->toBeNull()
        // The GST/HST agency and its codes come over as before.
        ->and(TaxAgency::withoutGlobalScopes()->where('company_id', $copy->id)->pluck('name')->all())->toBe(['Canada Revenue Agency'])
        ->and(TaxCode::withoutGlobalScopes()->where('company_id', $copy->id)->where('code', 'GST')->exists())->toBeTrue();
})->with([
    'BC PST into Manitoba' => ['BC', 'PST Payable', 'MB'],
    'BC PST into Quebec' => ['BC', 'PST Payable', 'QC'],
    'QST into BC' => ['QC', 'QST Payable', 'BC'],
]);

it('sets up the province\'s tax on a copied account that is for that tax', function (string $from, string $name, string $to, string $agency, string $code) {
    $source = Company::factory()->forCountry(Country::Canada, $from)->create();
    Account::withoutGlobalScopes()->where('company_id', $source->id)->where('code', '2210')->update(['name' => $name]);

    expect(copiedChartProvincialTaxSetup(copiedChartProvincialTaxOrganization($source, $to)))->toBe([$name, [$agency], [$code]]);
})->with([
    'the same province' => ['BC', 'PST Payable', 'BC', 'BC Ministry of Finance', 'PST-BC'],
    'the same province, account renamed' => ['BC', 'Provincial tax owing', 'BC', 'BC Ministry of Finance', 'PST-BC'],
    'the same province, older account name' => ['MB', 'PST Payable', 'MB', 'Manitoba Finance', 'RST-MB'],
    'another province whose tax has the same name' => ['BC', 'PST Payable', 'SK', 'Saskatchewan Ministry of Finance', 'PST-SK'],
]);

it('sets up the tax on a chart copied within the province, whatever the account and agency are called', function (string $region, string $account, string $agency, string $seededAgency, string $code) {
    $source = copiedChartProvincialTaxRenamedSource($region, $account, $agency);

    expect(copiedChartProvincialTaxSetup(copiedChartProvincialTaxOrganization($source, $region)))->toBe([$account, [$seededAgency], [$code]]);
})->with([
    'BC' => ['BC', 'PST payable', 'Minister of Finance (BC)', 'BC Ministry of Finance', 'PST-BC'],
    'Quebec' => ['QC', 'TVQ à payer', 'Revenu Quebec', 'Revenu Québec', 'QST-QC'],
]);

it('still goes by the names when a chart is copied between provinces', function () {
    $source = copiedChartProvincialTaxRenamedSource('BC', 'PST payable', 'Minister of Finance (BC)');

    expect(copiedChartProvincialTaxSetup(copiedChartProvincialTaxOrganization($source, 'MB')))->toBe(['PST payable', [], []]);
});

it('keeps the provincial number typed in the wizard when the chart is copied within the province', function () {
    $source = copiedChartProvincialTaxRenamedSource('BC', 'PST payable', 'Minister of Finance (BC)');
    $owner = actAsCompanyOwner($source);

    Livewire::actingAs($owner)->test('pages::welcome.setup-wizard')
        ->set('companyName', 'Copied In BC')
        ->set('country', 'CA')
        ->set('region', 'BC')
        ->set('chartMode', 'copy')
        ->set('sourceCompanyId', $source->id)
        ->set('pstNumber', 'PST-1234-5678')
        ->call('createCompany')
        ->assertHasNoErrors();

    $copy = Company::query()->where('name', 'Copied In BC')->firstOrFail();

    expect($copy->provincialTaxNumber())->toBe('PST-1234-5678')
        ->and(copiedChartProvincialTaxSetup($copy))->toBe(['PST payable', ['BC Ministry of Finance'], ['PST-BC']]);
});
