<?php

use App\Actions\Charity\SaveDonationReceipt;
use App\Enums\DonationReceiptStatus;
use App\Enums\JurisdictionCapability;
use App\Enums\LegalStructure;
use App\Enums\OrganizationType;
use App\Enums\TaxForm;
use App\Mcp\Prompts\YearEndTaxPrepChecklistPrompt;
use App\Models\Company;
use App\Models\DonationReceipt;
use App\Services\Charity\DonationReceiptIssuer;
use App\Services\Deadlines\Suggestions\DeadlineSuggester;
use App\Services\Deadlines\Suggestions\SuggestionChoices;
use App\Support\Mcp\CompanyProfilePresenter;
use App\Support\Navigation\SidebarNavCatalog;
use App\Support\Reporting\ReportCatalog;
use App\Support\Tax\FilingProfile;
use Laravel\Mcp\Request;
use Livewire\Livewire;

/*
 * One rule says whether an organization is a registered charity, and the filing
 * profile, the T3010, the donation receipts, the menus and the AI tools follow it.
 */

const REGISTERED_CHARITY_RULE_NUMBER = '123456789RR0001';

afterEach(fn () => app()->forgetInstance('current_company'));

function registeredCharityRuleCompany(?OrganizationType $type, ?LegalStructure $structure, ?string $number, string $country = 'CA'): Company
{
    $company = Company::factory()->create([
        'address_country' => $country,
        'organization_type' => $type?->value,
        'legal_structure' => $structure?->value,
        'charity_registration_number' => $number,
        'features_fundraising' => true,
        'fiscal_year_start_month' => 1,
    ]);
    app()->instance('current_company', $company);
    actAsCompanyOwner($company);

    return $company;
}

function registeredCharityRuleReceipt(): DonationReceipt
{
    return app(SaveDonationReceipt::class)->handle([
        'donor_name' => 'Jane Donor',
        'gift_type' => 'cash',
        'gift_date' => '2026-03-01',
        'amount_cents' => 25000,
    ]);
}

/** Organization type × legal structure × registration number × country, and whether that is a registered charity. */
dataset('organizations', function () {
    $types = [OrganizationType::Corporation, OrganizationType::Club, OrganizationType::NonProfit, OrganizationType::Charity, null];
    $structures = [...LegalStructure::cases(), null];

    foreach ($types as $type) {
        foreach ($structures as $structure) {
            foreach ([REGISTERED_CHARITY_RULE_NUMBER, null] as $number) {
                $charity = $number !== null && ($type === OrganizationType::Charity
                    || (in_array($type, [OrganizationType::Club, OrganizationType::NonProfit], true) && $structure === LegalStructure::RegisteredCharity));

                $name = implode(', ', [$type->value ?? 'no type', $structure->value ?? 'no structure', $number === null ? 'no number' : 'number']);

                yield $name === 'charity, non_profit_corporation, number' ? 'an incorporated registered charity' : $name => [$type, $structure, $number, 'CA', $charity];
            }
        }
    }

    yield 'a charity in the United States' => [OrganizationType::Charity, LegalStructure::RegisteredCharity, REGISTERED_CHARITY_RULE_NUMBER, 'US', false];
    yield 'a charity in the United Kingdom' => [OrganizationType::Charity, LegalStructure::RegisteredCharity, REGISTERED_CHARITY_RULE_NUMBER, 'GB', false];
});

it('gives every page the same answer', function (?OrganizationType $type, ?LegalStructure $structure, ?string $number, string $country, bool $charity) {
    $company = registeredCharityRuleCompany($type, $structure, $number, $country);
    $profile = FilingProfile::for($company);
    $user = auth()->user();

    expect([
        'rule' => $company->isRegisteredCharity(),
        'filing profile' => $profile->filesT3010(),
        'primary return' => $profile->primaryForm() === TaxForm::T3010,
        'T3010 capability' => $company->supports(JurisdictionCapability::T3010),
        'receipts capability' => $company->supports(JurisdictionCapability::CharityDonationReceipts),
        'report list' => array_key_exists('reports.t3010', ReportCatalog::flatten($company, $user)),
        'sidebar' => array_key_exists('fundraising.donation_receipts', SidebarNavCatalog::flattenKeys($company, $user)),
        'T3010 page' => $this->get(route('reports.t3010', ['company' => $company->slug]))->status() === 200,
        'receipts page' => $this->get(route('donation-receipts.index', ['company' => $company->slug]))->status() === 200,
        'new receipt page' => $this->get(route('donation-receipts.create', ['company' => $company->slug]))->status() === 200,
        'nothing to change' => $profile->whyNotRegisteredCharity() === null,
    ])->each->toBe($charity);

    // A registered charity files the T3010 and nothing its legal structure would add.
    if ($charity) {
        expect(array_column($profile->forms(), 'form'))->toBe([TaxForm::T3010])
            ->and($profile->mapsGifiCodes())->toBeFalse()
            ->and($profile->charityNotice())->toBeNull();
    }
})->with('organizations');

it('lets a non-profit that registers with the CRA later use the T3010 and issue receipts', function () {
    $company = registeredCharityRuleCompany(OrganizationType::NonProfit, LegalStructure::NonProfitCorporation, null);

    Livewire::test('pages::companies.edit', ['company' => $company])
        ->set('legalStructure', LegalStructure::RegisteredCharity->value)
        ->set('charityRegistrationNumber', REGISTERED_CHARITY_RULE_NUMBER)
        ->call('updateCompany')
        ->assertHasNoErrors();

    $company->refresh();
    app()->instance('current_company', $company);

    Livewire::test('pages::settings.tax-and-filing', ['company' => $company])->assertSee('T3010')->assertSeeHtml('data-test="filing-form-report"')->assertDontSeeHtml('charity-notice');
    $this->get(route('reports.t3010', ['company' => $company->slug]))->assertOk();

    $receipt = registeredCharityRuleReceipt();
    app(DonationReceiptIssuer::class)->issue($receipt);

    expect($receipt->fresh()->status)->toBe(DonationReceiptStatus::Issued)
        ->and($company->organization_type)->toBe(OrganizationType::NonProfit);
});

it('treats an incorporated charity as a registered charity everywhere', function () {
    $company = registeredCharityRuleCompany(OrganizationType::Charity, LegalStructure::NonProfitCorporation, REGISTERED_CHARITY_RULE_NUMBER);

    Livewire::test('pages::settings.tax-and-filing', ['company' => $company])
        ->assertSeeHtml('data-test="filing-form-report"')->assertSee('T3010')->assertDontSee('T1044')->assertDontSeeHtml('charity-notice');
    Livewire::test('pages::donations.form', ['company' => $company])->assertSeeHtml('donation-issue-receipt')->assertDontSeeHtml('charity-notice');
    // Its number has to be in reach, whatever the legal structure.
    Livewire::test('pages::companies.edit', ['company' => $company])->assertSeeHtml('company-charity-number-input');

    $receipt = registeredCharityRuleReceipt();
    app(DonationReceiptIssuer::class)->issue($receipt);

    $deadlines = array_column(DeadlineSuggester::for($company, new SuggestionChoices), 'key');
    $prompt = (string) (new YearEndTaxPrepChecklistPrompt)->handle(new Request([]))->content();
    $profile = app(CompanyProfilePresenter::class)->render($company);

    expect($receipt->fresh()->status)->toBe(DonationReceiptStatus::Issued)
        ->and(array_values(array_intersect($deadlines, ['ca.t3010', 'ca.t1044', 'ca.t2.return', 'ca.t2.balance', 'ca.t2.instalments'])))->toBe(['ca.t3010'])
        ->and($prompt)->toContain('T3010')->not->toContain('T1044')
        ->and($prompt)->not->toContain('GIFI')
        ->and($profile)->toContain('T3010')->not->toContain('T1044');
});

it('keeps the T1044 for an incorporated charity with no number, and says what the number would change', function () {
    $company = registeredCharityRuleCompany(OrganizationType::Charity, LegalStructure::NonProfitCorporation, null);

    Livewire::test('pages::settings.tax-and-filing', ['company' => $company])
        ->assertSee('No CRA charity registration number is on file')
        ->assertDontSee('change the legal structure')
        ->assertSee('If not, the T1044 may apply instead.')
        ->assertSee('T1044 Non-Profit');

    // The CRA may not have registered it, and then it can't file a T3010.
    expect(array_values(array_intersect(array_column(DeadlineSuggester::for($company, new SuggestionChoices), 'key'), ['ca.t3010', 'ca.t1044', 'ca.t2.return'])))
        ->toBe(['ca.t1044']);

    Livewire::test('pages::companies.edit', ['company' => $company])
        ->set('charityRegistrationNumber', REGISTERED_CHARITY_RULE_NUMBER)
        ->call('updateCompany')
        ->assertHasNoErrors();

    expect($company->fresh()->isRegisteredCharity())->toBeTrue()
        ->and($company->fresh()->legal_structure)->toBe(LegalStructure::NonProfitCorporation);
});

it('says what to change when the legal structure of a non-profit is not Registered charity', function () {
    $company = registeredCharityRuleCompany(OrganizationType::NonProfit, LegalStructure::NonProfitCorporation, REGISTERED_CHARITY_RULE_NUMBER);
    $message = 'your legal structure is Non-profit corporation. If the CRA has registered your organization as a charity, change the legal structure to Registered charity';

    Livewire::test('pages::settings.tax-and-filing', ['company' => $company])->assertSee($message)->assertDontSeeHtml('reports/t3010');
    Livewire::test('pages::donations.form', ['company' => $company])->assertSee($message)->assertDontSeeHtml('donation-issue-receipt');
    $this->get(route('donation-receipts.index', ['company' => $company->slug]))->assertForbidden()->assertSee($message);
    $this->get(route('reports.t3010', ['company' => $company->slug]))->assertForbidden()->assertSee($message);
});

it('says the registration number is missing, and doesn\'t offer a report that would refuse', function () {
    $company = registeredCharityRuleCompany(OrganizationType::Charity, LegalStructure::RegisteredCharity, null);
    $message = 'No CRA charity registration number is on file';

    Livewire::test('pages::settings.tax-and-filing', ['company' => $company])
        ->assertSee($message)
        ->assertDontSee('No CRA income-tax return is generated')
        ->assertDontSeeHtml('data-test="filing-form-report"');
    $this->get(route('donation-receipts.index', ['company' => $company->slug]))->assertForbidden()->assertSee($message);

    expect(app(CompanyProfilePresenter::class)->render($company))->toContain('no charity registration number is on file');
});

it('doesn\'t mention charities to a non-profit with no sign of being one', function () {
    $company = registeredCharityRuleCompany(OrganizationType::NonProfit, LegalStructure::NonProfitCorporation, null);

    Livewire::test('pages::settings.tax-and-filing', ['company' => $company])->assertDontSeeHtml('charity-notice');
    Livewire::test('pages::donations.form', ['company' => $company])->assertDontSeeHtml('charity-notice');
});

it('keeps receipts on file open when the organization is no longer a registered charity, but issues none', function () {
    $company = registeredCharityRuleCompany(OrganizationType::NonProfit, LegalStructure::RegisteredCharity, REGISTERED_CHARITY_RULE_NUMBER);
    $issued = registeredCharityRuleReceipt();
    app(DonationReceiptIssuer::class)->issue($issued);
    $draft = registeredCharityRuleReceipt();

    $company->update(['legal_structure' => LegalStructure::NonProfitCorporation->value]);
    app()->instance('current_company', $company->fresh());
    $company = app('current_company');

    $this->get(route('donation-receipts.index', ['company' => $company->slug]))->assertOk()
        ->assertSee($issued->receipt_no)->assertSeeHtml('charity-notice')->assertDontSeeHtml('new-donation-receipt-button');
    $this->get(route('donation-receipts.print', ['company' => $company->slug, 'donationReceipt' => $issued]))->assertOk();
    $this->get(route('donation-receipts.edit', ['company' => $company->slug, 'donationReceipt' => $draft]))->assertOk();
    $this->get(route('donation-receipts.create', ['company' => $company->slug]))->assertForbidden();

    Livewire::test('pages::donation-receipts.show', ['company' => $company, 'donationReceipt' => $draft])
        ->assertSeeHtml('charity-notice')
        ->assertDontSeeHtml('donation-receipt-issue-button')
        ->call('issue');
    expect($draft->fresh()->status)->toBe(DonationReceiptStatus::Draft);

    $page = Livewire::test('pages::donation-receipts.show', ['company' => $company, 'donationReceipt' => $issued])
        ->assertDontSeeHtml('donation-receipt-reissue-button')
        ->call('reissue');
    expect($issued->fresh()->status)->toBe(DonationReceiptStatus::Issued);

    $page->set('voidReason', 'Issued in error')->call('void')->assertHasNoErrors();
    expect($issued->fresh()->status)->toBe(DonationReceiptStatus::Void);
});

it('refuses to issue a receipt for an organization that isn\'t a registered charity', function () {
    registeredCharityRuleCompany(OrganizationType::NonProfit, LegalStructure::NonProfitCorporation, null);
    $receipt = registeredCharityRuleReceipt();

    expect(fn () => app(DonationReceiptIssuer::class)->issue($receipt))->toThrow(InvalidArgumentException::class, 'only for registered charities')
        ->and($receipt->fresh()->status)->toBe(DonationReceiptStatus::Draft);
});
