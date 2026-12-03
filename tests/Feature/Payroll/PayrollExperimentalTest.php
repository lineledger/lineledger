<?php

use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Enums\Section;
use App\Models\Company;
use App\Models\User;
use App\Support\Navigation\SidebarNavCatalog;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/*
 * Payroll is marked experimental: an Experimental badge where it can be
 * switched on or reached, a notice on the Payroll overview, and a
 * confirmation the member must tick when a save turns payroll on.
 * Section::isExperimental() is the one switch behind all of it.
 */

beforeEach(function () {
    Cache::forget('site_settings');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    Cache::forget('site_settings');
});

it('treats payroll as the only experimental section', function () {
    foreach (Section::cases() as $section) {
        expect($section->isExperimental())->toBe($section === Section::Payroll);
    }
});

// --- Setup wizard ------------------------------------------------------------

it('asks for the confirmation when the wizard turns payroll on', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::welcome.setup-wizard')
        ->set('country', 'CA')
        ->set('step', 4)
        ->assertDontSeeHtml('wizard-payroll-experimental-ack')
        ->set('featuresPayroll', true)
        ->assertSeeHtml('wizard-payroll-experimental-ack')
        ->assertSeeHtml(__('Experimental'));
});

it('keeps the wizard on the Features step until payroll is confirmed', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::welcome.setup-wizard')
        ->set('country', 'CA')
        ->set('step', 4)
        ->set('featuresPayroll', true)
        ->call('next')
        ->assertHasErrors(['payrollExperimentalAcknowledged' => 'accepted'])
        ->assertSet('step', 4)
        ->set('payrollExperimentalAcknowledged', true)
        ->call('next')
        ->assertHasNoErrors()
        ->assertSet('step', 5);
});

it('refuses to create a Canadian organization with payroll when it is not confirmed', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::welcome.setup-wizard')
        ->set('companyName', 'Unconfirmed Payroll Ltd')
        ->set('country', 'CA')
        ->set('region', 'ON')
        ->set('featuresPayroll', true)
        ->call('createCompany')
        ->assertHasErrors(['payrollExperimentalAcknowledged' => 'accepted']);

    expect(Company::where('name', 'Unconfirmed Payroll Ltd')->exists())->toBeFalse();
});

it('does not ask a wizard organization outside Canada to confirm payroll', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::welcome.setup-wizard')
        ->set('country', 'US')
        ->set('step', 4)
        ->set('featuresPayroll', true)
        ->assertDontSeeHtml('wizard-payroll-experimental-ack')
        ->call('next')
        ->assertHasNoErrors();
});

// --- Organization settings ---------------------------------------------------

it('asks for the confirmation when settings turn payroll on', function () {
    $company = Company::factory()->create(['address_country' => Country::Canada->value, 'features_payroll' => false]);
    actAsCompanyOwner($company);

    Livewire::test('pages::companies.edit', ['company' => $company])
        ->assertDontSeeHtml('company-payroll-experimental-ack')
        ->set('featuresPayroll', true)
        ->assertSeeHtml('company-payroll-experimental-ack')
        ->call('updateCompany')
        ->assertHasErrors(['payrollExperimentalAcknowledged' => 'accepted']);

    expect($company->refresh()->features_payroll)->toBeFalse();
});

it('turns payroll on from settings once it is confirmed', function () {
    $company = Company::factory()->create(['address_country' => Country::Canada->value, 'features_payroll' => false]);
    actAsCompanyOwner($company);

    Livewire::test('pages::companies.edit', ['company' => $company])
        ->set('featuresPayroll', true)
        ->set('payrollExperimentalAcknowledged', true)
        ->call('updateCompany')
        ->assertHasNoErrors()
        ->assertRedirect();

    expect($company->refresh()->features_payroll)->toBeTrue();

    // The save reloads the page: payroll is on now, so the checkbox is gone
    // and later saves aren't asked again.
    Livewire::test('pages::companies.edit', ['company' => $company])
        ->assertDontSeeHtml('company-payroll-experimental-ack')
        ->call('updateCompany')
        ->assertHasNoErrors();
});

it('does not ask an organization that already has payroll', function () {
    $company = Company::factory()->create(['address_country' => Country::Canada->value, 'features_payroll' => true]);
    actAsCompanyOwner($company);

    Livewire::test('pages::companies.edit', ['company' => $company])
        ->assertSet('featuresPayroll', true)
        ->assertDontSeeHtml('company-payroll-experimental-ack')
        ->call('updateCompany')
        ->assertHasNoErrors();
});

it('does not ask an organization the site admin granted payroll to', function () {
    $company = Company::factory()->create([
        'address_country' => Country::Canada->value,
        'features_payroll' => false,
        'payroll_admin_enabled_at' => now(),
    ]);
    actAsCompanyOwner($company);

    Livewire::test('pages::companies.edit', ['company' => $company])
        ->set('featuresPayroll', true)
        ->assertDontSeeHtml('company-payroll-experimental-ack')
        ->call('updateCompany')
        ->assertHasNoErrors();

    expect($company->refresh()->features_payroll)->toBeTrue();
});

// --- Overview notice and badges ----------------------------------------------

it('shows the experimental notice on the payroll overview only', function () {
    $company = Company::factory()->create(['address_country' => Country::Canada->value, 'features_payroll' => true]);
    actAsCompanyOwner($company);
    app()->instance('current_company', $company);

    $this->get(route('payroll.index', $company))
        ->assertOk()
        ->assertSee('data-test="payroll-experimental-notice"', escape: false)
        ->assertSee('data-test="payroll-experimental-calculation-check"', escape: false);

    $this->get(route('pay-runs.index', $company))
        ->assertOk()
        ->assertDontSee('data-test="payroll-experimental-notice"', escape: false);
});

it('badges the payroll overview link in the sidebar', function () {
    $company = Company::factory()->create(['address_country' => Country::Canada->value, 'features_payroll' => true]);
    $owner = User::factory()->create();
    $company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);

    $payroll = collect(SidebarNavCatalog::forUser($company, $owner))->firstWhere('key', 'payroll');
    $overview = collect($payroll['items'])->firstWhere('key', 'payroll.overview');

    expect($overview['badge'] ?? null)->toBe(__('Experimental'));

    // No other sidebar link carries a badge.
    $badged = collect(SidebarNavCatalog::forUser($company, $owner))
        ->flatMap(fn (array $group): array => $group['items'])
        ->filter(fn (array $item): bool => isset($item['badge']))
        ->pluck('key')
        ->all();

    expect($badged)->toBe(['payroll.overview']);
});

it('renders the sidebar badge for a Canadian payroll organization but not elsewhere', function () {
    $canadian = Company::factory()->create(['address_country' => Country::Canada->value, 'features_payroll' => true]);
    $owner = actAsCompanyOwner($canadian);
    app()->instance('current_company', $canadian);

    $this->get(route('dashboard', $canadian))
        ->assertOk()
        ->assertSee('data-sidebar-group="payroll"', escape: false)
        ->assertSee(__('Experimental'));

    $american = Company::factory()->create(['address_country' => Country::UnitedStates->value, 'features_payroll' => true]);
    actAsCompanyOwner($american, $owner);
    app()->instance('current_company', $american);

    $this->get(route('dashboard', $american))
        ->assertOk()
        ->assertDontSee('data-sidebar-group="payroll"', escape: false)
        ->assertDontSee(__('Experimental'));
});

it('badges payroll on the site admin pages', function () {
    $company = Company::factory()->create(['address_country' => Country::Canada->value]);
    $this->actingAs(User::factory()->siteAdmin()->create());

    Livewire::test('pages::admin.settings')
        ->assertSeeHtml('section-experimental-payroll')
        ->assertDontSeeHtml('section-experimental-banking');

    Livewire::test('pages::admin.company-show', ['company' => $company])
        ->assertSeeHtml('payroll-access-experimental');
});
