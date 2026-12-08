<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\SaveAccount;
use App\Actions\Banking\SaveDeposit;
use App\Enums\AccountSubtype;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Deposit;
use App\Models\ExchangeRate;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\DepositPoster;
use App\Support\Currency;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * The Exchange rate field on the deposit form. A deposit is in its bank
 * account's currency and converts at its own rate: filled in with the rate on
 * file for its date, open to another, and dropped when the deposit moves to a
 * bank account in another currency.
 *
 * Fetched rates on file: USD 1.40 (2026-04-01) and 1.42 (2026-04-10), EUR
 * 1.60 (2026-04-01). The deposit is one 1,000.00 owner contribution.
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
    $this->equity = Account::query()->where('subtype', AccountSubtype::Equity->value)->orderBy('code')->first();

    foreach ([['USD', '2026-04-01', '1.40'], ['USD', '2026-04-10', '1.42'], ['EUR', '2026-04-01', '1.60']] as [$code, $date, $rate]) {
        ExchangeRate::create([
            'company_id' => null, 'base_code' => $code, 'quote_code' => 'CAD',
            'rate' => $rate, 'rate_date' => $date, 'source' => ExchangeRate::SOURCE_API,
        ]);
    }

    $this->depositForm = fn (?Deposit $deposit = null) => Livewire::actingAs($this->owner)
        ->test('pages::deposits.form', array_filter(['company' => $this->company, 'deposit' => $deposit]));

    // The form, into the USD account, with one 1,000.00 owner contribution.
    $this->filledForm = fn (string $date = '2026-04-01', ?Account $bank = null) => ($this->depositForm)()
        ->set('bank_account_id', ($bank ?? $this->usdBank)->id)
        ->set('deposit_date', $date)
        ->call('addOtherLine')
        ->set('otherLines.0.account_id', $this->equity->id)
        ->set('otherLines.0.description', 'Owner contribution')
        ->set('otherLines.0.amount', '1000.00');

    // A posted deposit saved through the Action, as the API saves one.
    $this->postedDeposit = function (string $date, ?string $rate = null): Deposit {
        $deposit = app(SaveDeposit::class)->handle(array_filter([
            'bank_account_id' => $this->usdBank->id,
            'deposit_date' => $date,
            'fx_rate' => $rate,
            'lines' => [['account_id' => $this->equity->id, 'description' => 'Owner contribution', 'amount_cents' => 100_000]],
        ], fn ($value) => $value !== null));

        app(DepositPoster::class)->post($deposit);

        return $deposit->fresh();
    };

    // The home cents the deposit's entry debits to $bank.
    $this->bankDebit = fn (Deposit $deposit, Account $bank): ?int => $deposit->fresh()->journalEntry->lines
        ->firstWhere('account_id', $bank->id)?->debit_cents;
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('posts a new deposit at the rate typed on it, leaving the rates on file alone', function () {
    ($this->filledForm)()
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->assertSeeHtml('data-test="fx-rate"')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->assertSee('1,000.00 USD is 1,400.00 CAD at this rate.')
        ->set('fx_rate', '1.38')
        ->assertSet('fxRateFollowsFile', false)
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->call('save')
        ->assertHasNoErrors();

    $deposit = Deposit::query()->sole();

    expect(Currency::normalizeRate($deposit->fx_rate))->toBe('1.38')
        ->and((int) $deposit->home_amount_cents)->toBe(138_000)
        ->and(($this->bankDebit)($deposit, $this->usdBank))->toBe(138_000)
        ->and(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0)
        ->and(ExchangeRate::query()->count())->toBe(3);

    Livewire::actingAs($this->owner)
        ->test('pages::deposits.show', ['company' => $this->company, 'deposit' => $deposit])
        ->assertSeeHtml('data-test="document-exchange-rate"')
        ->assertSee('1 USD = 1.38 CAD')
        ->assertSee('1,380.00 CAD');
});

it('follows the date with a filled-in rate and keeps a typed one', function () {
    $form = ($this->filledForm)()
        ->set('deposit_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('fx_rate', '1.38')
        ->set('deposit_date', '2026-04-01')
        ->assertSet('fx_rate', '1.38')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.4')
        ->set('deposit_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42');

    $form->set('deposit_date', '2020-01-01')
        ->assertSet('fx_rate', '')
        ->assertSee('No rate on file for this date. Enter one.')
        ->call('save')
        ->assertHasErrors(['fx_rate' => 'required']);

    expect(Deposit::query()->count())->toBe(0);
});

it('follows a new date with a posted deposit\'s filled-in rate, and reposts in place', function () {
    $deposit = ($this->postedDeposit)('2026-04-10');
    $entryId = $deposit->journal_entry_id;

    expect(Currency::normalizeRate($deposit->fx_rate))->toBe('1.42');

    ($this->depositForm)($deposit)
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('deposit_date', '2026-04-01')
        ->assertSet('fx_rate', '1.4')
        ->call('save')
        ->assertHasNoErrors();

    $deposit->refresh();

    expect($deposit->journal_entry_id)->toBe($entryId)
        ->and($deposit->deposit_date->toDateString())->toBe('2026-04-01')
        ->and(Currency::normalizeRate($deposit->fx_rate))->toBe('1.4')
        ->and((int) $deposit->home_amount_cents)->toBe(140_000)
        ->and(($this->bankDebit)($deposit, $this->usdBank))->toBe(140_000);
});

it('keeps a typed rate on a posted deposit when its date changes', function () {
    $deposit = ($this->postedDeposit)('2026-04-01', '1.38');

    ($this->depositForm)($deposit)
        ->assertSet('fx_rate', '1.38')
        ->assertSet('fxRateFollowsFile', false)
        ->set('deposit_date', '2026-04-10')
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.42, fetched automatically (dated 2026-04-10).')
        ->set('fx_rate', '1.5')
        ->call('save')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($deposit->fresh()->fx_rate))->toBe('1.5')
        ->and(($this->bankDebit)($deposit, $this->usdBank))->toBe(150_000);
});

it('drops a posted deposit\'s rate when it moves to an account in another currency or the home one', function () {
    $deposit = ($this->postedDeposit)('2026-04-01', '1.38');

    ($this->depositForm)($deposit)
        ->set('bank_account_id', $this->eurBank->id)
        ->assertSet('fx_rate', '1.6')
        ->assertSee('1 EUR = 1.6 CAD')
        ->set('bank_account_id', $this->usdBank->id)
        ->assertSet('fx_rate', '1.38')
        ->set('bank_account_id', $this->eurBank->id)
        ->call('save')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($deposit->fresh()->fx_rate))->toBe('1.6')
        ->and(($this->bankDebit)($deposit, $this->eurBank))->toBe(160_000);

    // A caller that sends no rate: the home account takes none, and nothing is kept.
    $moved = app(SaveDeposit::class)->handle([
        'bank_account_id' => $this->homeBank->id,
        'deposit_date' => '2026-04-01',
        'lines' => [['account_id' => $this->equity->id, 'description' => 'Owner contribution', 'amount_cents' => 100_000]],
    ], $deposit->fresh());
    app(DepositPoster::class)->repost($moved);

    expect($moved->fresh()->fx_rate)->toBeNull()
        ->and(($this->bankDebit)($moved, $this->homeBank))->toBe(100_000);
});

it('shows no rate field on a home-currency account, and the Action refuses a rate there', function () {
    ($this->filledForm)('2026-04-01', $this->homeBank)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"')
        ->call('save')
        ->assertHasNoErrors();

    expect(Deposit::query()->sole()->fx_rate)->toBeNull();

    expect(fn () => app(SaveDeposit::class)->handle([
        'bank_account_id' => $this->homeBank->id,
        'deposit_date' => '2026-04-01',
        'fx_rate' => '1.35',
        'lines' => [['account_id' => $this->equity->id, 'amount_cents' => 100_000]],
    ]))->toThrow(PostingValidationException::class, 'This transaction is in the home currency, so it takes no exchange rate.');
});

it('keeps what the server worked out about a deposit\'s rate out of the browser\'s reach', function (string $property, mixed $value) {
    ($this->filledForm)()->set($property, $value);
})->with([
    'follows file' => ['fxRateFollowsFile', false],
    'currency' => ['fxRateCurrency', 'EUR'],
    'rate on file' => ['fxRateOnFile', ['rate' => '9', 'source' => 'manual', 'date' => '2026-04-01']],
    'fixed' => ['fxRateFixed', 'held'],
])->throws(CannotUpdateLockedPropertyException::class);

// ── The API ─────────────────────────────────────────────────────────────────

describe('the deposit API', function () {
    beforeEach(function () {
        ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
        $this->headers = ['Authorization' => 'Bearer '.$plain];

        $this->apiPayload = fn (array $overrides = []): array => array_merge([
            'bank_account_id' => $this->usdBank->id,
            'deposit_date' => '2026-04-01',
            'lines' => [['account_id' => $this->equity->id, 'description' => 'Owner contribution', 'amount_cents' => 100_000]],
        ], $overrides);

        app()->forgetInstance('current_company');
    });

    afterEach(function () {
        app()->forgetInstance('current_api_key');
    });

    it('creates a deposit at the rate sent and reports its currency, rate and home amount', function () {
        $this->postJson('/api/v1/deposits', ($this->apiPayload)(['fx_rate' => '1.38']), $this->headers)
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.currency_code', 'USD')
            ->assertJsonPath('data.fx_rate', '1.38')
            ->assertJsonPath('data.home_amount_cents', 138_000);

        // Without a rate, the rate on file for the date is locked at posting.
        $this->postJson('/api/v1/deposits', ($this->apiPayload)(['deposit_date' => '2026-04-10']), $this->headers)
            ->assertStatus(201)
            ->assertJsonPath('data.fx_rate', '1.42')
            ->assertJsonPath('data.home_amount_cents', 142_000);

        // A home-currency deposit reports no currency, rate or home amount.
        $this->postJson('/api/v1/deposits', ($this->apiPayload)(['bank_account_id' => $this->homeBank->id]), $this->headers)
            ->assertStatus(201)
            ->assertJsonPath('data.currency_code', null)
            ->assertJsonPath('data.fx_rate', null)
            ->assertJsonPath('data.home_amount_cents', null);
    });

    it('replaces the rate on update when one is sent, and keeps it when none is', function () {
        $id = $this->postJson('/api/v1/deposits', ($this->apiPayload)(['fx_rate' => '1.38']), $this->headers)->json('data.id');

        $this->putJson('/api/v1/deposits/'.$id, ($this->apiPayload)(['deposit_date' => '2026-04-10']), $this->headers)
            ->assertStatus(200)
            ->assertJsonPath('data.deposit_date', '2026-04-10')
            ->assertJsonPath('data.fx_rate', '1.38');

        $this->putJson('/api/v1/deposits/'.$id, ($this->apiPayload)(['fx_rate' => 1.5]), $this->headers)
            ->assertStatus(200)
            ->assertJsonPath('data.fx_rate', '1.5')
            ->assertJsonPath('data.home_amount_cents', 150_000);
    });

    it('refuses a rate on a home-currency deposit and a bad rate', function () {
        $this->postJson('/api/v1/deposits', ($this->apiPayload)(['bank_account_id' => $this->homeBank->id, 'fx_rate' => '1.35']), $this->headers)
            ->assertStatus(422);

        $this->postJson('/api/v1/deposits', ($this->apiPayload)(['fx_rate' => '0']), $this->headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors('fx_rate');

        expect(Deposit::withoutGlobalScopes()->count())->toBe(0);
    });
});
