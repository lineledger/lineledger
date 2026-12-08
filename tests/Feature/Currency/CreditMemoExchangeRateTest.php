<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Sales\SaveCreditMemo;
use App\Enums\AccountSubtype;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\ExchangeRate;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\FixedExchangeRate;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\CreditMemoPoster;
use App\Support\Currency;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * The Exchange rate field on the credit memo form: a credit memo converts at
 * its own rate, filled in with the rate on file for its date and open to
 * another. Nothing else converts at a credit memo's rate (its refunds convert
 * at their own), so the rate is never held fixed.
 *
 * Fetched rates on file: 1.40 for 2026-04-01 and 1.42 for 2026-04-10. The
 * credit memo is 1,000.00 USD, tax-free.
 */

beforeEach(function () {
    // No test here may reach the real rate provider.
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);

    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();

    $this->owner = actAsCompanyOwner($this->company);

    $this->usd = $this->company->currencies()->where('currency_code', 'USD')->first();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();

    $this->customer = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $this->local = Contact::create(['display_name' => 'Local Customer', 'is_customer' => true]);

    foreach (['2026-04-01' => '1.40', '2026-04-10' => '1.42'] as $date => $rate) {
        ExchangeRate::create([
            'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
            'rate' => $rate, 'rate_date' => $date, 'source' => ExchangeRate::SOURCE_API,
        ]);
    }

    $this->memoForm = fn (?CreditMemo $memo = null) => Livewire::actingAs($this->owner)
        ->test('pages::credit-memos.form', array_filter(['company' => $this->company, 'credit_memo' => $memo]));

    // The form, with the customer chosen and one tax-free 1,000.00 line.
    $this->filledForm = fn (string $date = '2026-04-01', ?Contact $customer = null) => ($this->memoForm)()
        ->set('credit_memo_date', $date)
        ->call('selectContact', ($customer ?? $this->customer)->id)
        ->set('lines.0.account_id', $this->income->id)
        ->set('lines.0.description', 'Returned goods')
        ->set('lines.0.tax_code_ids', [])
        ->set('lines.0.quantity', '1')
        ->set('lines.0.unit_price', '1000.00');

    $this->memoLines = [[
        'account_id' => $this->income->id,
        'description' => 'Returned goods',
        'quantity' => '1',
        'unit_price_cents' => 100_000,
    ]];

    // A posted credit memo saved through the Action, as the API saves one.
    $this->postedMemo = function (string $date, ?string $rate = null): CreditMemo {
        $memo = app(SaveCreditMemo::class)->handle(array_filter([
            'contact_id' => $this->customer->id,
            'credit_memo_date' => $date,
            'fx_rate' => $rate,
            'lines' => $this->memoLines,
        ], fn ($value) => $value !== null));

        app(CreditMemoPoster::class)->post($memo);

        return $memo->fresh();
    };

    // The home cents the memo's entry credits to the USD receivable.
    $this->arCredit = fn (CreditMemo $memo): int => (int) $memo->fresh()->journalEntry->lines
        ->firstWhere('account_id', $this->usd->ar_account_id)->credit_cents;
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('posts a new credit memo at the rate typed on it, leaving the rates on file alone', function () {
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
        ->call('postCreditMemo')
        ->assertHasNoErrors();

    $memo = CreditMemo::query()->sole();

    expect($memo->currency_code)->toBe('USD')
        ->and(Currency::normalizeRate($memo->fx_rate))->toBe('1.38')
        ->and((int) $memo->home_total_cents)->toBe(138_000)
        ->and(($this->arCredit)($memo))->toBe(138_000)
        ->and(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0)
        ->and(ExchangeRate::query()->count())->toBe(2)
        ->and(app(FixedExchangeRate::class)->reason($memo))->toBeNull();

    Livewire::actingAs($this->owner)
        ->test('pages::credit-memos.show', ['company' => $this->company, 'credit_memo' => $memo])
        ->assertSeeHtml('data-test="document-exchange-rate"')
        ->assertSee('1 USD = 1.38 CAD')
        ->assertSee('1,380.00 CAD');
});

it('follows the date with a filled-in credit memo rate and keeps a typed one', function () {
    $form = ($this->filledForm)()
        ->assertSet('fx_rate', '1.4')
        ->set('credit_memo_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('fx_rate', '1.38')
        ->set('credit_memo_date', '2026-04-01')
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->set('credit_memo_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42');

    // Nothing on file for the date: the field goes blank and asks for a rate.
    $form->set('credit_memo_date', '2020-01-01')
        ->assertSet('fx_rate', '')
        ->assertSee('No rate on file for this date. Enter one.')
        ->call('postCreditMemo')
        ->assertHasErrors(['fx_rate' => 'required']);

    expect(CreditMemo::query()->count())->toBe(0);
});

it('suggests the new date\'s rate when a posted credit memo\'s date changes, and reposts at it', function () {
    $memo = ($this->postedMemo)('2026-04-10');
    $entryId = $memo->journal_entry_id;

    expect(Currency::normalizeRate($memo->fx_rate))->toBe('1.42');

    ($this->memoForm)($memo)
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('credit_memo_date', '2026-04-01')
        ->assertSet('fx_rate', '1.4')
        ->call('postCreditMemo')
        ->assertHasNoErrors();

    $memo->refresh();

    expect($memo->journal_entry_id)->toBe($entryId)
        ->and($memo->credit_memo_date->toDateString())->toBe('2026-04-01')
        ->and(Currency::normalizeRate($memo->fx_rate))->toBe('1.4')
        ->and((int) $memo->home_total_cents)->toBe(140_000)
        ->and(($this->arCredit)($memo))->toBe(140_000);
});

it('keeps a typed rate on a posted credit memo when its date changes', function () {
    $memo = ($this->postedMemo)('2026-04-01', '1.38');

    ($this->memoForm)($memo)
        ->assertSet('fx_rate', '1.38')
        ->assertSet('fxRateFollowsFile', false)
        ->set('credit_memo_date', '2026-04-10')
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.42, fetched automatically (dated 2026-04-10).')
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->set('fx_rate', '1.5')
        ->call('postCreditMemo')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($memo->fresh()->fx_rate))->toBe('1.5')
        ->and(($this->arCredit)($memo))->toBe(150_000);
});

it('keeps what the server worked out about a credit memo\'s rate out of the browser\'s reach', function (string $property, mixed $value) {
    ($this->filledForm)()->set($property, $value);
})->with([
    'follows file' => ['fxRateFollowsFile', false],
    'currency' => ['fxRateCurrency', 'EUR'],
    'rate on file' => ['fxRateOnFile', ['rate' => '9', 'source' => 'manual', 'date' => '2026-04-01']],
    'fixed' => ['fxRateFixed', 'held'],
])->throws(CannotUpdateLockedPropertyException::class);

it('shows no rate field for a home-currency customer, and the Action refuses a rate there', function () {
    ($this->filledForm)('2026-04-01', $this->local)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"')
        ->call('postCreditMemo')
        ->assertHasNoErrors();

    $memo = CreditMemo::query()->sole();
    expect($memo->fx_rate)->toBeNull();

    Livewire::actingAs($this->owner)
        ->test('pages::credit-memos.show', ['company' => $this->company, 'credit_memo' => $memo])
        ->assertDontSeeHtml('data-test="document-exchange-rate"');

    expect(fn () => app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->local->id,
        'credit_memo_date' => '2026-04-01',
        'fx_rate' => '1.35',
        'lines' => $this->memoLines,
    ]))->toThrow(PostingValidationException::class, 'This transaction is in the home currency, so it takes no exchange rate.');
});

it('fills in the rate on file for a credit memo prefilled from a foreign invoice', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45', '2026-04-01');

    // The memo is dated today, so the rate on file is the latest one: 1.42.
    $this->travelTo('2026-04-15 12:00:00');

    Livewire::actingAs($this->owner)
        ->withQueryParams(['invoice' => $invoice->id])
        ->test('pages::credit-memos.form', ['company' => $this->company])
        ->assertSet('contact_id', $this->customer->id)
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true);
});

// ── The API ─────────────────────────────────────────────────────────────────

describe('the credit memo API', function () {
    beforeEach(function () {
        ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
        $this->headers = ['Authorization' => 'Bearer '.$plain];

        $this->apiPayload = fn (array $overrides = []): array => array_merge([
            'contact_id' => $this->customer->id,
            'credit_memo_date' => '2026-04-01',
            'lines' => [['account_id' => $this->income->id, 'description' => 'Returned goods', 'quantity' => 1, 'unit_price_cents' => 100_000]],
        ], $overrides);

        app()->forgetInstance('current_company');
    });

    afterEach(function () {
        app()->forgetInstance('current_api_key');
    });

    it('creates a credit memo at the rate sent and reports its currency, rate and home total', function () {
        $this->postJson('/api/v1/credit-memos', ($this->apiPayload)(['fx_rate' => '1.38']), $this->headers)
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.currency_code', 'USD')
            ->assertJsonPath('data.fx_rate', '1.38')
            ->assertJsonPath('data.home_total_cents', 138_000);

        // Without a rate, the rate on file for the date is locked at posting.
        $this->postJson('/api/v1/credit-memos', ($this->apiPayload)(['credit_memo_date' => '2026-04-10']), $this->headers)
            ->assertStatus(201)
            ->assertJsonPath('data.fx_rate', '1.42')
            ->assertJsonPath('data.home_total_cents', 142_000);

        // A draft has no rate and no home total yet.
        $this->postJson('/api/v1/credit-memos', ($this->apiPayload)(['post' => false]), $this->headers)
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.fx_rate', null)
            ->assertJsonPath('data.home_total_cents', null);
    });

    it('replaces a credit memo\'s rate on update when one is sent, and keeps it when none is', function () {
        $id = $this->postJson('/api/v1/credit-memos', ($this->apiPayload)(['fx_rate' => '1.38']), $this->headers)->json('data.id');

        $this->putJson('/api/v1/credit-memos/'.$id, ($this->apiPayload)(['credit_memo_date' => '2026-04-10']), $this->headers)
            ->assertStatus(200)
            ->assertJsonPath('data.credit_memo_date', '2026-04-10')
            ->assertJsonPath('data.fx_rate', '1.38');

        $this->putJson('/api/v1/credit-memos/'.$id, ($this->apiPayload)(['fx_rate' => 1.5]), $this->headers)
            ->assertStatus(200)
            ->assertJsonPath('data.fx_rate', '1.5')
            ->assertJsonPath('data.home_total_cents', 150_000);
    });

    it('refuses a rate on a home-currency credit memo and a bad rate', function () {
        $this->postJson('/api/v1/credit-memos', ($this->apiPayload)(['contact_id' => $this->local->id, 'fx_rate' => '1.35']), $this->headers)
            ->assertStatus(422);

        $this->postJson('/api/v1/credit-memos', ($this->apiPayload)(['fx_rate' => '0']), $this->headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors('fx_rate');

        expect(CreditMemo::withoutGlobalScopes()->count())->toBe(0);
    });
});
