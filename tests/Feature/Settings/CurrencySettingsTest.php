<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\PredefinedRole;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\CompanyCurrency;
use App\Models\Contact;
use App\Models\CurrencyRevaluation;
use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Currency\ExchangeRateService;
use App\Services\Posting\InvoicePoster;
use Carbon\CarbonImmutable;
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

describe('a revaluation dated in a closed period', function () {
    beforeEach(function () {
        app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
        $customer = Contact::create(['display_name' => 'US Co', 'is_customer' => true, 'currency_code' => 'USD']);
        $income = Account::query()->where('subtype', AccountSubtype::Income->value)->firstOrFail();
        $invoice = Invoice::create([
            'contact_id' => $customer->id, 'invoice_no' => 'INV-1', 'invoice_date' => '2026-03-01', 'due_date' => '2026-03-31',
            'currency_code' => 'USD', 'fx_rate' => '1.35',
        ]);
        $invoice->lines()->create([
            'account_id' => $income->id, 'description' => 'Sale', 'quantity' => '1', 'unit_price_cents' => 100_000,
            'line_subtotal_cents' => 100_000, 'line_tax_cents' => 0, 'line_total_cents' => 100_000, 'line_order' => 0,
        ]);
        app(InvoicePoster::class)->post($invoice);
        app(ExchangeRateService::class)->setManualRate($this->company, 'USD', '1.42', CarbonImmutable::parse('2026-03-31'));
        $this->company->update(['lock_date' => '2026-03-31']);

        $this->run = fn (User $user) => Livewire::actingAs($user)
            ->test('pages::settings.currencies', ['company' => $this->company->fresh()])
            ->set('reval_date', '2026-03-31')
            ->call('runRevaluation');
    });

    it('shows why to someone who can\'t change a closed period', function () {
        $accountant = predefinedRoleMember($this->company, PredefinedRole::Accountant);

        ($this->run)($accountant)
            ->assertHasErrors('reval_date')
            ->assertSet('periodLockRetryAction', null);

        expect(CurrencyRevaluation::query()->count())->toBe(0);
    });

    it('runs once an owner confirms, and records the override', function () {
        $page = ($this->run)($this->user)
            ->assertHasNoErrors()
            ->assertSet('periodLockRetryAction', 'runRevaluation');
        expect(CurrencyRevaluation::query()->count())->toBe(0);

        $page->set('periodLockPassword', 'password')->call('confirmPeriodLockOverride')->assertHasNoErrors();

        expect(CurrencyRevaluation::query()->sole()->as_of_date->toDateString())->toBe('2026-03-31')
            ->and(AccountingAuditLog::withoutGlobalScopes()->where('action', AuditAction::PeriodLockOverridden)->sole()->payload['dates'])->toBe(['2026-03-31']);
    });
});

it('says where rates come from: fetched, or entered by hand when fetching is off', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    config()->set('services.exchange_rates.driver', 'frankfurter');

    Livewire::test('pages::settings.currencies', ['company' => $this->company])
        ->assertSee('Daily rates are fetched automatically');

    config()->set('services.exchange_rates.driver', null);

    Livewire::test('pages::settings.currencies', ['company' => $this->company])
        ->assertDontSee('Daily rates are fetched automatically')
        ->assertSee('Automatic rates are turned off on this server');
});
