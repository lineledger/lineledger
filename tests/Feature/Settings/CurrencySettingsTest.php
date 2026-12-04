<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\CompanyCurrency;
use App\Models\ExchangeRate;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);

    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('renders the currencies settings page', function () {
    $this->get(route('settings.currencies', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSee('Currencies');
});

it('enables a foreign currency from the page', function () {
    Livewire::test('pages::settings.currencies', ['company' => $this->company])
        ->set('f_currency_code', 'USD')
        ->call('enable')
        ->assertHasNoErrors();

    expect(CompanyCurrency::withoutGlobalScopes()->where('company_id', $this->company->id)->where('currency_code', 'USD')->where('is_active', true)->exists())->toBeTrue()
        ->and($this->company->fresh()->multicurrency_enabled)->toBeTrue();
});

it('saves a manual exchange rate', function () {
    Livewire::test('pages::settings.currencies', ['company' => $this->company])
        ->set('f_currency_code', 'USD')
        ->call('enable')
        ->set('r_currency_code', 'USD')
        ->set('r_rate', '1.38')
        ->set('r_date', '2026-05-01')
        ->call('saveRate')
        ->assertHasNoErrors();

    expect(ExchangeRate::query()->where('company_id', $this->company->id)->where('base_code', 'USD')->where('quote_code', 'CAD')->where('source', 'manual')->exists())->toBeTrue();
});

it('reactivates a deactivated foreign currency with its original control accounts', function () {
    $page = Livewire::test('pages::settings.currencies', ['company' => $this->company])
        ->set('f_currency_code', 'USD')
        ->call('enable');

    $usd = CompanyCurrency::withoutGlobalScopes()->where('company_id', $this->company->id)->where('currency_code', 'USD')->sole();

    $page->call('deactivate', $usd->id)
        ->assertSee('Reactivate')
        ->call('reactivate', $usd->id)
        ->assertHasNoErrors();

    $rows = CompanyCurrency::withoutGlobalScopes()->where('company_id', $this->company->id)->where('currency_code', 'USD')->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->is_active)->toBeTrue()
        ->and($rows->first()->ar_account_id)->toBe($usd->ar_account_id)
        ->and($rows->first()->ap_account_id)->toBe($usd->ap_account_id);
});

it('does not reactivate the home currency or another organization\'s currency', function () {
    Livewire::test('pages::settings.currencies', ['company' => $this->company])
        ->set('f_currency_code', 'USD')
        ->call('enable');

    $home = CompanyCurrency::withoutGlobalScopes()->where('company_id', $this->company->id)->where('is_home', true)->sole();

    $other = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $other);
    app(EnableCompanyCurrency::class)->handle($other, 'EUR');
    app()->instance('current_company', $this->company);
    $foreign = CompanyCurrency::withoutGlobalScopes()->where('company_id', $other->id)->where('currency_code', 'EUR')->sole();
    $foreign->forceFill(['is_active' => false])->save();

    Livewire::test('pages::settings.currencies', ['company' => $this->company])
        ->call('reactivate', $home->id)
        ->assertNotFound();

    Livewire::test('pages::settings.currencies', ['company' => $this->company])
        ->call('reactivate', $foreign->id)
        ->assertNotFound();

    expect($foreign->fresh()->is_active)->toBeFalse();
});
