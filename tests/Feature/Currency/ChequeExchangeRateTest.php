<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\SaveAccount;
use App\Actions\Banking\SaveCheque;
use App\Enums\AccountSubtype;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\ExchangeRate;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\ChequePoster;
use App\Support\Currency;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * The Exchange rate field on the cheque form. A cheque is in its bank
 * account's currency and converts at its own rate: filled in with the rate on
 * file for its date, open to another, and dropped when the cheque moves to a
 * bank account in another currency.
 *
 * Fetched rates on file: USD 1.40 (2026-04-01) and 1.42 (2026-04-10), EUR
 * 1.60 (2026-04-01) and 1.62 (2026-04-10). The cheque is 1,000.00, tax-free.
 */

beforeEach(function () {
    // No test here may reach the real rate provider.
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);

    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    app(EnableCompanyCurrency::class)->handle($this->company, 'EUR');
    $this->company->refresh();

    $this->owner = actAsCompanyOwner($this->company);

    $this->homeBank = Account::query()->where('subtype', AccountSubtype::Bank->value)->whereNull('currency_code')->orderBy('code')->first();
    $this->usdBank = app(SaveAccount::class)->handle(['code' => '1015', 'name' => 'USD Chequing', 'subtype' => AccountSubtype::Bank->value, 'currency_code' => 'USD']);
    $this->eurBank = app(SaveAccount::class)->handle(['code' => '1016', 'name' => 'EUR Chequing', 'subtype' => AccountSubtype::Bank->value, 'currency_code' => 'EUR']);
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->first();

    foreach ([['USD', '2026-04-01', '1.40'], ['USD', '2026-04-10', '1.42'], ['EUR', '2026-04-01', '1.60'], ['EUR', '2026-04-10', '1.62']] as [$code, $date, $rate]) {
        ExchangeRate::create([
            'company_id' => null, 'base_code' => $code, 'quote_code' => 'CAD',
            'rate' => $rate, 'rate_date' => $date, 'source' => ExchangeRate::SOURCE_API,
        ]);
    }

    $this->chequeForm = fn (?Cheque $cheque = null) => Livewire::actingAs($this->owner)
        ->test('pages::cheques.form', array_filter(['company' => $this->company, 'cheque' => $cheque]));

    // The form, on the USD account, with a payee and one tax-free 1,000.00 line.
    $this->filledForm = fn (string $date = '2026-04-01', ?Account $bank = null) => ($this->chequeForm)()
        ->set('bank_account_id', ($bank ?? $this->usdBank)->id)
        ->set('cheque_date', $date)
        ->set('payee_name', 'US Supplier')
        ->set('lines.0.account_id', $this->expense->id)
        ->set('lines.0.description', 'Supplies')
        ->set('lines.0.amount', '1000.00');

    // A posted cheque saved through the Action, as the API saves one.
    $this->postedCheque = function (string $date, ?string $rate = null, ?Account $bank = null): Cheque {
        $cheque = app(SaveCheque::class)->handle(array_filter([
            'bank_account_id' => ($bank ?? $this->usdBank)->id,
            'cheque_no' => '501',
            'cheque_date' => $date,
            'payee_name' => 'US Supplier',
            'fx_rate' => $rate,
            'lines' => [['account_id' => $this->expense->id, 'description' => 'Supplies', 'amount_cents' => 100_000]],
        ], fn ($value) => $value !== null));

        app(ChequePoster::class)->post($cheque);

        return $cheque->fresh();
    };

    // The home cents the cheque's entry credits to $bank.
    $this->bankCredit = fn (Cheque $cheque, Account $bank): ?int => $cheque->fresh()->journalEntry->lines
        ->firstWhere('account_id', $bank->id)?->credit_cents;
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('posts a new cheque at the rate typed on it, leaving the rates on file alone', function () {
    ($this->filledForm)()
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->assertSeeHtml('data-test="fx-rate"')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->assertSee('1,000.00 USD is 1,400.00 CAD at this rate.')
        ->set('fx_rate', '1.38')
        ->assertSet('fxRateFollowsFile', false)
        ->assertSee('1 USD = 1.38 CAD')
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->call('postCheque')
        ->assertHasNoErrors();

    $cheque = Cheque::query()->sole();

    expect(Currency::normalizeRate($cheque->fx_rate))->toBe('1.38')
        ->and((int) $cheque->home_amount_cents)->toBe(138_000)
        ->and(($this->bankCredit)($cheque, $this->usdBank))->toBe(138_000)
        // The typed rate is the cheque's alone.
        ->and(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0)
        ->and(ExchangeRate::query()->count())->toBe(4);

    Livewire::actingAs($this->owner)
        ->test('pages::cheques.show', ['company' => $this->company, 'cheque' => $cheque])
        ->assertSeeHtml('data-test="document-exchange-rate"')
        ->assertSee('1 USD = 1.38 CAD')
        ->assertSee('1,380.00 CAD');
});

it('follows the date with a filled-in rate and keeps a typed one', function () {
    $form = ($this->filledForm)()
        ->assertSet('fx_rate', '1.4')
        ->set('cheque_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('fx_rate', '1.38')
        ->set('cheque_date', '2026-04-01')
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->set('cheque_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42');

    // Nothing on file for the date: the field goes blank and asks for a rate.
    $form->set('cheque_date', '2020-01-01')
        ->assertSet('fx_rate', '')
        ->assertSee('No rate on file for this date. Enter one.')
        ->call('postCheque')
        ->assertHasErrors(['fx_rate' => 'required']);

    expect(Cheque::query()->count())->toBe(0);
});

it('follows a new date with a posted cheque\'s filled-in rate, and reposts in place', function () {
    $cheque = ($this->postedCheque)('2026-04-10');
    $entryId = $cheque->journal_entry_id;

    expect(Currency::normalizeRate($cheque->fx_rate))->toBe('1.42');

    ($this->chequeForm)($cheque)
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('cheque_date', '2026-04-01')
        ->assertSet('fx_rate', '1.4')
        ->call('postCheque')
        ->assertHasNoErrors();

    $cheque->refresh();

    expect($cheque->journal_entry_id)->toBe($entryId)
        ->and($cheque->cheque_date->toDateString())->toBe('2026-04-01')
        ->and(Currency::normalizeRate($cheque->fx_rate))->toBe('1.4')
        ->and((int) $cheque->home_amount_cents)->toBe(140_000)
        ->and(($this->bankCredit)($cheque, $this->usdBank))->toBe(140_000);
});

it('keeps a typed rate on a posted cheque when its date changes', function () {
    $cheque = ($this->postedCheque)('2026-04-01', '1.38');

    ($this->chequeForm)($cheque)
        ->assertSet('fx_rate', '1.38')
        ->assertSet('fxRateFollowsFile', false)
        ->set('cheque_date', '2026-04-10')
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.42, fetched automatically (dated 2026-04-10).')
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->set('fx_rate', '1.5')
        ->call('postCheque')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($cheque->fresh()->fx_rate))->toBe('1.5')
        ->and(($this->bankCredit)($cheque, $this->usdBank))->toBe(150_000);
});

it('drops a posted cheque\'s rate when the form moves it to an account in another currency or the home one', function () {
    $cheque = ($this->postedCheque)('2026-04-01', '1.38');

    ($this->chequeForm)($cheque)
        ->assertSet('fx_rate', '1.38')
        // A USD rate means nothing for euros: the EUR rate on file comes in.
        ->set('bank_account_id', $this->eurBank->id)
        ->assertSet('fx_rate', '1.6')
        ->assertSet('fxRateFollowsFile', true)
        ->assertSee('1 EUR = 1.6 CAD')
        // Back on the USD account, the cheque's own rate comes back.
        ->set('bank_account_id', $this->usdBank->id)
        ->assertSet('fx_rate', '1.38')
        ->set('bank_account_id', $this->eurBank->id)
        ->call('postCheque')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($cheque->fresh()->fx_rate))->toBe('1.6')
        ->and(($this->bankCredit)($cheque, $this->eurBank))->toBe(160_000)
        ->and(($this->bankCredit)($cheque, $this->usdBank))->toBeNull();

    // On the home account: no field, and no rate kept.
    ($this->chequeForm)($cheque->fresh())
        ->set('bank_account_id', $this->homeBank->id)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"')
        ->call('postCheque')
        ->assertHasNoErrors();

    expect($cheque->fresh()->fx_rate)->toBeNull()
        ->and(($this->bankCredit)($cheque, $this->homeBank))->toBe(100_000);
});

it('drops the saved rate when a caller that sends none moves a cheque to another currency', function () {
    $cheque = ($this->postedCheque)('2026-04-01', '1.38');

    $move = function (Account $bank) use ($cheque): Cheque {
        $saved = app(SaveCheque::class)->handle([
            'bank_account_id' => $bank->id,
            'cheque_no' => '501',
            'cheque_date' => '2026-04-01',
            'payee_name' => 'US Supplier',
            'lines' => [['account_id' => $this->expense->id, 'description' => 'Supplies', 'amount_cents' => 100_000]],
        ], $cheque->fresh());

        app(ChequePoster::class)->repost($saved);

        return $saved->fresh();
    };

    // Same currency: the saved rate stays.
    $usd2 = app(SaveAccount::class)->handle(['code' => '1017', 'name' => 'USD Savings', 'subtype' => AccountSubtype::Bank->value, 'currency_code' => 'USD']);
    expect(Currency::normalizeRate($move($usd2)->fx_rate))->toBe('1.38');

    // Another currency: the rate on file for it is locked at the repost.
    $moved = $move($this->eurBank);
    expect(Currency::normalizeRate($moved->fx_rate))->toBe('1.6')
        ->and(($this->bankCredit)($moved, $this->eurBank))->toBe(160_000);

    // The home currency: no rate at all.
    expect($move($this->homeBank)->fx_rate)->toBeNull();
});

it('shows no rate field on a home-currency account, and the Action refuses a rate there', function () {
    ($this->filledForm)('2026-04-01', $this->homeBank)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"')
        ->call('postCheque')
        ->assertHasNoErrors();

    expect(Cheque::query()->sole()->fx_rate)->toBeNull();

    expect(fn () => app(SaveCheque::class)->handle([
        'bank_account_id' => $this->homeBank->id,
        'cheque_no' => '502',
        'cheque_date' => '2026-04-01',
        'payee_name' => 'Local Supplier',
        'fx_rate' => '1.35',
        'lines' => [['account_id' => $this->expense->id, 'amount_cents' => 100_000]],
    ]))->toThrow(PostingValidationException::class, 'This transaction is in the home currency, so it takes no exchange rate.');
});

it('keeps what the server worked out about a cheque\'s rate out of the browser\'s reach', function (string $property, mixed $value) {
    ($this->filledForm)()->set($property, $value);
})->with([
    'follows file' => ['fxRateFollowsFile', false],
    'currency' => ['fxRateCurrency', 'EUR'],
    'rate on file' => ['fxRateOnFile', ['rate' => '9', 'source' => 'manual', 'date' => '2026-04-01']],
    'fixed' => ['fxRateFixed', 'held'],
])->throws(CannotUpdateLockedPropertyException::class);

// ── The API ─────────────────────────────────────────────────────────────────

describe('the cheque API', function () {
    beforeEach(function () {
        ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
        $this->headers = ['Authorization' => 'Bearer '.$plain];

        $this->apiPayload = fn (array $overrides = []): array => array_merge([
            'bank_account_id' => $this->usdBank->id,
            'cheque_no' => '601',
            'cheque_date' => '2026-04-01',
            'payee_name' => 'US Supplier',
            'lines' => [['account_id' => $this->expense->id, 'description' => 'Supplies', 'amount_cents' => 100_000]],
        ], $overrides);

        app()->forgetInstance('current_company');
    });

    afterEach(function () {
        app()->forgetInstance('current_api_key');
    });

    it('creates a cheque at the rate sent and reports its currency, rate and home amount', function () {
        $this->postJson('/api/v1/cheques', ($this->apiPayload)(['fx_rate' => '1.38']), $this->headers)
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.currency_code', 'USD')
            ->assertJsonPath('data.fx_rate', '1.38')
            ->assertJsonPath('data.home_amount_cents', 138_000);

        // Without a rate, the rate on file for the date is locked at posting.
        $this->postJson('/api/v1/cheques', ($this->apiPayload)(['cheque_no' => '602', 'cheque_date' => '2026-04-10']), $this->headers)
            ->assertStatus(201)
            ->assertJsonPath('data.fx_rate', '1.42')
            ->assertJsonPath('data.home_amount_cents', 142_000);

        // A home-currency cheque reports no currency, rate or home amount.
        $this->postJson('/api/v1/cheques', ($this->apiPayload)(['cheque_no' => '603', 'bank_account_id' => $this->homeBank->id]), $this->headers)
            ->assertStatus(201)
            ->assertJsonPath('data.currency_code', null)
            ->assertJsonPath('data.fx_rate', null)
            ->assertJsonPath('data.home_amount_cents', null);
    });

    it('replaces the rate on update when one is sent, and keeps it when none is', function () {
        $id = $this->postJson('/api/v1/cheques', ($this->apiPayload)(['fx_rate' => '1.38']), $this->headers)->json('data.id');

        $this->putJson('/api/v1/cheques/'.$id, ($this->apiPayload)(['cheque_date' => '2026-04-10']), $this->headers)
            ->assertStatus(200)
            ->assertJsonPath('data.cheque_date', '2026-04-10')
            ->assertJsonPath('data.fx_rate', '1.38');

        $this->putJson('/api/v1/cheques/'.$id, ($this->apiPayload)(['fx_rate' => 1.5]), $this->headers)
            ->assertStatus(200)
            ->assertJsonPath('data.fx_rate', '1.5')
            ->assertJsonPath('data.home_amount_cents', 150_000);
    });

    it('refuses a rate on a home-currency cheque and a bad rate', function () {
        $this->postJson('/api/v1/cheques', ($this->apiPayload)(['bank_account_id' => $this->homeBank->id, 'fx_rate' => '1.35']), $this->headers)
            ->assertStatus(422);

        $this->postJson('/api/v1/cheques', ($this->apiPayload)(['fx_rate' => '0']), $this->headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors('fx_rate');

        expect(Cheque::withoutGlobalScopes()->count())->toBe(0);
    });
});
