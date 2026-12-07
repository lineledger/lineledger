<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\ExchangeRate;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Support\Currency;

/*
 * fx_rate on /api/v1/receipts: the rate the bank used on a foreign-currency
 * customer payment, saved on that receipt only. An invoice booked at 1.45, a
 * fetched rate of 1.40 on file for the receipt date.
 */

beforeEach(function () {
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->headers = ['Authorization' => 'Bearer '.$plain];

    app()->instance('current_company', $this->company);

    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $this->customer = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $this->invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');

    ExchangeRate::create([
        'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate' => '1.40', 'rate_date' => '2026-04-01', 'source' => ExchangeRate::SOURCE_API,
    ]);

    $this->payload = fn (array $overrides = []): array => array_merge([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->bank->id,
        'amount_cents' => 100_000,
        'applications' => [['invoice_id' => $this->invoice->id, 'amount_cents' => 100_000]],
    ], $overrides);

    // The home-cents debit the receipt's entry puts on the bank.
    $this->bankDebit = fn (int $receiptId): int => (int) CustomerReceipt::withoutGlobalScopes()->findOrFail($receiptId)
        ->journalEntry->lines->firstWhere('account_id', $this->bank->id)->debit_cents;

    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('creates a receipt at the rate sent with it and reports its currency, rate and home value', function () {
    $response = $this->postJson('/api/v1/receipts', ($this->payload)(['fx_rate' => '1.35']), $this->headers);

    $response->assertStatus(201)
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.amount_cents', 100_000)
        ->assertJsonPath('data.currency_code', 'USD')
        ->assertJsonPath('data.fx_rate', '1.35')
        ->assertJsonPath('data.home_amount_cents', 135_000);

    expect(($this->bankDebit)($response->json('data.id')))->toBe(135_000)
        // The rate stayed on the receipt: nothing was added to the rates on file.
        ->and(ExchangeRate::query()->count())->toBe(1)
        ->and(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0);

    $this->getJson('/api/v1/receipts/'.$response->json('data.id'), $this->headers)
        ->assertStatus(200)
        ->assertJsonPath('data.fx_rate', '1.35')
        ->assertJsonPath('data.home_amount_cents', 135_000);
});

it('accepts the rate as a JSON number', function () {
    $this->postJson('/api/v1/receipts', ($this->payload)(['fx_rate' => 1.35]), $this->headers)
        ->assertStatus(201)
        ->assertJsonPath('data.fx_rate', '1.35')
        ->assertJsonPath('data.home_amount_cents', 135_000);
});

it('locks the rate on file when none is sent, and leaves a draft without one', function () {
    $this->postJson('/api/v1/receipts', ($this->payload)(['post' => false]), $this->headers)
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.currency_code', 'USD')
        ->assertJsonPath('data.fx_rate', null)
        ->assertJsonPath('data.home_amount_cents', null);

    $response = $this->postJson('/api/v1/receipts', ($this->payload)(['applications' => []]), $this->headers);

    $response->assertStatus(201)
        ->assertJsonPath('data.fx_rate', '1.4')
        ->assertJsonPath('data.home_amount_cents', 140_000);

    expect(($this->bankDebit)($response->json('data.id')))->toBe(140_000);
});

it('reposts a posted receipt at a new rate, and keeps the rate when an update sends none', function () {
    $id = $this->postJson('/api/v1/receipts', ($this->payload)(), $this->headers)
        ->assertStatus(201)
        ->assertJsonPath('data.fx_rate', '1.4')
        ->json('data.id');

    $this->patchJson("/api/v1/receipts/{$id}", ($this->payload)(['fx_rate' => '1.5']), $this->headers)
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.fx_rate', '1.5')
        ->assertJsonPath('data.home_amount_cents', 150_000);

    expect(($this->bankDebit)($id))->toBe(150_000);

    // No rate this time, and less money: the 1.5 stays and the home value follows.
    $this->patchJson("/api/v1/receipts/{$id}", ($this->payload)([
        'amount_cents' => 60_000,
        'applications' => [['invoice_id' => $this->invoice->id, 'amount_cents' => 60_000]],
    ]), $this->headers)
        ->assertStatus(200)
        ->assertJsonPath('data.fx_rate', '1.5')
        ->assertJsonPath('data.home_amount_cents', 90_000);

    expect(($this->bankDebit)($id))->toBe(90_000)
        ->and(Currency::normalizeRate(CustomerReceipt::withoutGlobalScopes()->find($id)->fx_rate))->toBe('1.5');
});

it('refuses a rate on a home-currency receipt and reports no currency fields on one', function () {
    app()->instance('current_company', $this->company);
    $local = Contact::create(['display_name' => 'Local Customer', 'is_customer' => true]);
    app()->forgetInstance('current_company');

    $payload = ($this->payload)(['contact_id' => $local->id, 'applications' => []]);

    $this->postJson('/api/v1/receipts', $payload + ['fx_rate' => '1.35'], $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'This payment is in the home currency, so it takes no exchange rate.');

    expect(CustomerReceipt::withoutGlobalScopes()->where('contact_id', $local->id)->count())->toBe(0);

    $this->postJson('/api/v1/receipts', $payload, $this->headers)
        ->assertStatus(201)
        ->assertJsonPath('data.currency_code', null)
        ->assertJsonPath('data.fx_rate', null)
        ->assertJsonPath('data.home_amount_cents', null);
});

it('rejects a rate that is not a positive number with at most 8 decimals', function (mixed $rate) {
    $this->postJson('/api/v1/receipts', ($this->payload)(['fx_rate' => $rate]), $this->headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors('fx_rate');

    $id = $this->postJson('/api/v1/receipts', ($this->payload)(), $this->headers)->json('data.id');

    $this->patchJson("/api/v1/receipts/{$id}", ($this->payload)(['fx_rate' => $rate]), $this->headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors('fx_rate');

    expect(Currency::normalizeRate(CustomerReceipt::withoutGlobalScopes()->find($id)->fx_rate))->toBe('1.4');
})->with([
    'zero' => ['0'],
    'negative' => ['-1.35'],
    'nine decimals' => ['1.123456789'],
    'not a number' => ['abc'],
    'more than ten whole digits' => ['12345678901'],
]);
