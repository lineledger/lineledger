<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\AccountSubtype;
use App\Enums\DepositStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\ExchangeRate;
use App\Models\SalesReceipt;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Support\Api\ProblemType;

/*
 * A sales receipt in a foreign currency over /api/v1/sales-receipts. Its
 * currency is fixed when it is created: currency_code, or else the
 * customer's, or else the home currency. It converts at its own fx_rate, or
 * at the rate on file for its date (1.40 for 2026-04-01) when none is sent.
 *
 * Home currency CAD, USD turned on. The receipt is 1,000.00 USD, tax-free,
 * received straight into the (CAD) bank account.
 */

beforeEach(function () {
    // No test here may reach the real rate provider.
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);

    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();

    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->american = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $this->local = Contact::create(['display_name' => 'Local Customer', 'is_customer' => true]);

    ExchangeRate::create([
        'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate' => '1.40', 'rate_date' => '2026-04-01', 'source' => ExchangeRate::SOURCE_API,
    ]);

    $this->body = fn (array $overrides = []): array => array_merge([
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->bank->id,
        'lines' => [['description' => 'Online order', 'quantity' => '1', 'unit_price_cents' => 100_000, 'account_id' => $this->income->id]],
    ], $overrides);

    // The home cents the receipt's entry debits to the bank.
    $this->bankDebit = fn (int $id): int => (int) SalesReceipt::withoutGlobalScopes()->findOrFail($id)
        ->journalEntry->lines->firstWhere('account_id', $this->bank->id)->debit_cents;

    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('records a foreign sale with no customer at the rate sent with it', function () {
    // Lower case is accepted, as the organization's own codes are upper case.
    $response = $this->postJson('/api/v1/sales-receipts', ($this->body)(['currency_code' => 'usd', 'fx_rate' => '1.35']), $this->h);

    $response->assertCreated()
        ->assertJsonPath('data.contact_id', null)
        ->assertJsonPath('data.currency_code', 'USD')
        ->assertJsonPath('data.fx_rate', '1.35')
        ->assertJsonPath('data.total_cents', 100_000)
        ->assertJsonPath('data.home_total_cents', 135_000);

    expect(($this->bankDebit)($response->json('data.id')))->toBe(135_000)
        // The rate stayed on the receipt: nothing was added to the rates on file.
        ->and(ExchangeRate::query()->count())->toBe(1);
});

it('locks the rate on file for its date when none is sent', function () {
    $draft = $this->postJson('/api/v1/sales-receipts', ($this->body)(['currency_code' => 'USD', 'post' => false]), $this->h);

    $draft->assertCreated()
        ->assertJsonPath('data.currency_code', 'USD')
        ->assertJsonPath('data.fx_rate', null)
        ->assertJsonPath('data.home_total_cents', null);

    $this->postJson('/api/v1/sales-receipts/'.$draft->json('data.id').'/post', [], $this->h)
        ->assertOk()
        ->assertJsonPath('data.fx_rate', '1.4')
        ->assertJsonPath('data.home_total_cents', 140_000);
});

it('takes the customer\'s currency when none is named, and the home currency when it is named', function () {
    $this->postJson('/api/v1/sales-receipts', ($this->body)(['contact_id' => $this->american->id]), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.currency_code', 'USD')
        ->assertJsonPath('data.fx_rate', '1.4');

    $this->postJson('/api/v1/sales-receipts', ($this->body)(['contact_id' => $this->american->id, 'currency_code' => 'CAD']), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.currency_code', null)
        ->assertJsonPath('data.fx_rate', null)
        ->assertJsonPath('data.home_total_cents', null);

    $this->postJson('/api/v1/sales-receipts', ($this->body)(['contact_id' => $this->local->id]), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.currency_code', null);
});

it('refuses a currency the organization has not turned on, and a rate on a home-currency receipt', function () {
    $this->postJson('/api/v1/sales-receipts', ($this->body)(['currency_code' => 'EUR']), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('currency_code');

    assertApiProblem(
        $this->postJson('/api/v1/sales-receipts', ($this->body)(['fx_rate' => '1.35']), $this->h),
        ProblemType::PostingRejected, 422, 'This transaction is in the home currency, so it takes no exchange rate.',
    );

    expect(SalesReceipt::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);
});

it('keeps its currency and its rate through an update, and reposts at a new rate when one is sent', function () {
    $created = $this->postJson('/api/v1/sales-receipts', ($this->body)(['currency_code' => 'USD', 'fx_rate' => '1.35']), $this->h)->assertCreated()->json('data');
    $path = "/api/v1/sales-receipts/{$created['id']}";

    // Sent back as it was read, currency and all: nothing moves.
    $this->putJson($path, $created, $this->h)
        ->assertOk()
        ->assertJsonPath('data.currency_code', 'USD')
        ->assertJsonPath('data.fx_rate', '1.35')
        ->assertJsonPath('data.home_total_cents', 135_000);

    // No rate and a new date: the saved rate stays.
    $this->putJson($path, ($this->body)(['receipt_date' => '2026-04-03']), $this->h)
        ->assertOk()
        ->assertJsonPath('data.currency_code', 'USD')
        ->assertJsonPath('data.fx_rate', '1.35');

    // A new rate replaces it, and the posted receipt is reposted at it.
    $this->putJson($path, ($this->body)(['fx_rate' => '1.5']), $this->h)
        ->assertOk()
        ->assertJsonPath('data.fx_rate', '1.5')
        ->assertJsonPath('data.home_total_cents', 150_000);

    expect(($this->bankDebit)($created['id']))->toBe(150_000);

    // Another currency is refused: a receipt keeps the one it was created in.
    $this->putJson($path, ($this->body)(['currency_code' => 'CAD']), $this->h)
        ->assertStatus(422)
        ->assertJsonPath('errors.currency_code.0', 'A sales receipt keeps the currency it was created in (USD).');

    expect(SalesReceipt::withoutGlobalScopes()->findOrFail($created['id'])->currency_code)->toBe('USD');
});

it('lets a home-currency receipt name its own currency on update, and no other', function () {
    $created = $this->postJson('/api/v1/sales-receipts', ($this->body)(), $this->h)->assertCreated()->json('data');
    $path = "/api/v1/sales-receipts/{$created['id']}";

    $this->putJson($path, ($this->body)(['currency_code' => 'CAD']), $this->h)->assertOk()->assertJsonPath('data.currency_code', null);

    $this->putJson($path, ($this->body)(['currency_code' => 'USD']), $this->h)
        ->assertStatus(422)
        ->assertJsonPath('errors.currency_code.0', 'A sales receipt keeps the currency it was created in (CAD).');
});

it('refuses a new rate while a deposit holds the receipt', function () {
    $created = $this->postJson('/api/v1/sales-receipts', ($this->body)(['currency_code' => 'USD', 'fx_rate' => '1.35']), $this->h)->assertCreated()->json('data');

    app()->instance('current_company', $this->company);
    $deposit = Deposit::create([
        'bank_account_id' => $this->bank->id,
        'deposit_no' => 'DEP-1',
        'deposit_date' => '2026-04-02',
        'amount_cents' => 100_000,
        'status' => DepositStatus::Posted,
    ]);
    $deposit->lines()->create(['sales_receipt_id' => $created['id'], 'amount_cents' => 100_000, 'line_order' => 0]);
    app()->forgetInstance('current_company');

    assertApiProblem(
        $this->putJson("/api/v1/sales-receipts/{$created['id']}", ($this->body)(['fx_rate' => '1.5']), $this->h),
        ProblemType::PostingRejected, 422, 'This sales receipt is in a deposit, so its exchange rate can\'t change. Take it off the deposit first.',
    );

    // The same rate sent again is no change at all.
    $this->putJson("/api/v1/sales-receipts/{$created['id']}", ($this->body)(['fx_rate' => '1.35']), $this->h)
        ->assertOk()
        ->assertJsonPath('data.fx_rate', '1.35');
});

it('refuses an exchange rate that gives the receipt no home value, and takes a very small one that does', function () {
    // 100.00 USD at 0.00000001 is nothing at all in CAD: it used to post an entry of zeros.
    $this->postJson('/api/v1/sales-receipts', ($this->body)(['currency_code' => 'USD', 'fx_rate' => '0.00000001', 'lines' => [['quantity' => '1', 'unit_price_cents' => 10000, 'account_id' => $this->income->id]]]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['fx_rate' => 'At this exchange rate the document comes to less than 0.01 in the home currency.']);

    // And one that makes it more than the ledger holds.
    $this->postJson('/api/v1/sales-receipts', ($this->body)(['currency_code' => 'USD', 'fx_rate' => '9999999999', 'lines' => [['quantity' => '1', 'unit_price_cents' => 999999999999, 'account_id' => $this->income->id]]]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['fx_rate' => 'At this exchange rate the document comes to more than 9,999,999,999,999.99 in the home currency.']);

    expect(SalesReceipt::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);

    // A rate under 0.0001 is a real one for a weak currency. SQLite hands it back
    // as a float that prints as "5.0E-5", which the conversion has to read.
    $response = $this->postJson('/api/v1/sales-receipts', ($this->body)(['currency_code' => 'USD', 'fx_rate' => '0.00005', 'lines' => [['quantity' => '1', 'unit_price_cents' => 100_000_000, 'account_id' => $this->income->id]]]), $this->h);

    $response->assertCreated()
        ->assertJsonPath('data.fx_rate', '0.00005')
        ->assertJsonPath('data.total_cents', 100_000_000)
        ->assertJsonPath('data.home_total_cents', 5000);

    expect(($this->bankDebit)($response->json('data.id')))->toBe(5000);

    // Reposted at the saved rate, read back from the database.
    $this->postJson('/api/v1/sales-receipts/'.$response->json('data.id').'/post', [], $this->h)
        ->assertOk()
        ->assertJsonPath('data.home_total_cents', 5000);
});
