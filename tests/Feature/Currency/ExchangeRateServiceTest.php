<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\ExchangeRateService;
use App\Services\Currency\MissingExchangeRateException;
use App\Services\Currency\Providers\FrankfurterProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    $this->provider = new NullExchangeRateProvider;
    $this->service = new ExchangeRateService($this->provider);
});

it('returns 1 for the home currency', function () {
    expect($this->service->rateFor($this->company, 'CAD', CarbonImmutable::parse('2026-01-01')))->toBe('1');
});

it('uses a stored global rate, most recent on or before the date', function () {
    ExchangeRate::create([
        'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate' => '1.30', 'rate_date' => '2026-01-01', 'source' => ExchangeRate::SOURCE_API,
    ]);
    ExchangeRate::create([
        'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate' => '1.40', 'rate_date' => '2026-01-10', 'source' => ExchangeRate::SOURCE_API,
    ]);

    // As of the 5th, the 1st's rate applies (10th is in the future).
    expect((float) $this->service->rateFor($this->company, 'USD', CarbonImmutable::parse('2026-01-05')))->toBe(1.30)
        ->and((float) $this->service->rateFor($this->company, 'USD', CarbonImmutable::parse('2026-01-15')))->toBe(1.40);
});

it('prefers a company manual override over the global rate', function () {
    ExchangeRate::create([
        'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate' => '1.40', 'rate_date' => '2026-01-10', 'source' => ExchangeRate::SOURCE_API,
    ]);

    $this->service->setManualRate($this->company, 'USD', '1.50', CarbonImmutable::parse('2026-01-10'));

    expect((float) $this->service->rateFor($this->company, 'USD', CarbonImmutable::parse('2026-01-10')))->toBe(1.50);
});

it('falls back to the provider and caches the fetched rate as a global row', function () {
    $this->provider->set('USD', ['CAD' => '1.37']);

    $rate = $this->service->rateFor($this->company, 'USD', CarbonImmutable::parse('2026-02-01'));

    expect((float) $rate)->toBe(1.37);

    $this->assertDatabaseHas('exchange_rates', [
        'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate_date' => '2026-02-01', 'source' => ExchangeRate::SOURCE_API,
    ]);
});

it('throws when no rate can be resolved', function () {
    $this->service->rateFor($this->company, 'GBP', CarbonImmutable::parse('2026-02-01'));
})->throws(MissingExchangeRateException::class);

it('has no rate when the provider fails, and reports why', function (Closure $answer, string $error) {
    Exceptions::fake();
    Http::fake($answer);
    $service = new ExchangeRateService(new FrankfurterProvider('https://rates.invalid/v1'));
    $date = CarbonImmutable::parse('2026-02-01');

    expect(fn () => $service->rateFor($this->company, 'USD', $date))
        ->toThrow(MissingExchangeRateException::class, 'No exchange rate available for USD→CAD on or before 2026-02-01.')
        ->and($service->quoteFor($this->company, 'USD', $date))->toBeNull()
        ->and(ExchangeRate::query()->count())->toBe(0);

    Exceptions::assertReported($error);
})->with([
    'an outage' => [fn () => Http::response('upstream error', 503), RequestException::class],
    'a currency it does not publish' => [fn () => Http::response(['message' => 'not found'], 404), RequestException::class],
    'a timeout' => [fn () => throw new ConnectionException('Operation timed out'), ConnectionException::class],
]);

it('refuses an invoice with the missing-rate message when the provider is down, until a rate is sent', function () {
    Http::fake(fn () => Http::response('upstream error', 503));
    app()->instance(ExchangeRateProvider::class, new FrankfurterProvider('https://rates.invalid/v1'));

    app()->instance('current_company', $this->company);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $customer = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->firstOrFail();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    app()->forgetInstance('current_company');

    $send = fn (array $extra = []) => $this->postJson('/api/v1/invoices', [
        'contact_id' => $customer->id, 'invoice_date' => '2026-02-01',
        'lines' => [['account_id' => $income->id, 'description' => 'Export', 'quantity' => 1, 'unit_price_cents' => 10_000]], ...$extra,
    ], ['Authorization' => "Bearer {$plain}"]);

    $send()->assertStatus(422)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, '/posting-rejected'))
        ->assertJsonPath('detail', 'No exchange rate available for USD→CAD on or before 2026-02-01.');
    expect(Invoice::withoutGlobalScopes()->count())->toBe(0);

    $send(['fx_rate' => '1.35'])->assertStatus(201);
});
