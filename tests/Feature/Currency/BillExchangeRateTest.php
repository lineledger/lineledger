<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveBillPayment;
use App\Enums\AccountSubtype;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\ExchangeRate;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\FixedExchangeRate;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Support\Currency;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * The Exchange rate field on the bill form: a bill converts at its own rate,
 * filled in with the rate on file for its date and open to another. The
 * payables twin of InvoiceExchangeRateTest.
 *
 * Fetched rates on file: 1.40 for 2026-04-01 and 1.42 for 2026-04-10. The
 * bill is 1,000.00 USD, tax-free.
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
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->first();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();

    $this->vendor = Contact::create(['display_name' => 'US Vendor', 'is_vendor' => true, 'currency_code' => 'USD']);
    $this->local = Contact::create(['display_name' => 'Local Vendor', 'is_vendor' => true]);

    foreach (['2026-04-01' => '1.40', '2026-04-10' => '1.42'] as $date => $rate) {
        ExchangeRate::create([
            'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
            'rate' => $rate, 'rate_date' => $date, 'source' => ExchangeRate::SOURCE_API,
        ]);
    }

    $this->billForm = fn (?Bill $bill = null) => Livewire::actingAs($this->owner)
        ->test('pages::bills.form', array_filter(['company' => $this->company, 'bill' => $bill]));

    // The form, with the vendor chosen and one tax-free 1,000.00 line.
    $this->filledForm = fn (string $date = '2026-04-01', ?Contact $vendor = null) => ($this->billForm)()
        ->set('bill_date', $date)
        ->call('selectContact', ($vendor ?? $this->vendor)->id)
        ->set('lines.0.account_id', $this->expense->id)
        ->set('lines.0.description', 'Imported service')
        ->set('lines.0.tax_code_id', null)
        ->set('lines.0.quantity', '1')
        ->set('lines.0.unit_price', '1000.00');

    $this->billData = fn (string $date, ?string $rate = null, ?Contact $vendor = null): array => array_filter([
        'contact_id' => ($vendor ?? $this->vendor)->id,
        'bill_date' => $date,
        'fx_rate' => $rate,
        'lines' => [[
            'account_id' => $this->expense->id,
            'description' => 'Imported service',
            'quantity' => '1',
            'unit_price_cents' => 100_000,
        ]],
    ], fn ($value) => $value !== null);

    // A posted bill saved through the Action, as the API saves one.
    $this->postedBill = function (string $date, ?string $rate = null): Bill {
        $bill = app(SaveBill::class)->handle(($this->billData)($date, $rate));

        app(BillPoster::class)->post($bill);

        return $bill->fresh();
    };

    $this->apCredit = fn (Bill $bill): int => (int) $bill->fresh()->journalEntry->lines
        ->firstWhere('account_id', $this->usd->ap_account_id)->credit_cents;

    // A posted bill payment of $cents USD applied to $bill.
    $this->payBill = function (Bill $bill, int $cents): BillPayment {
        $payment = app(SaveBillPayment::class)->handle([
            'contact_id' => $this->vendor->id,
            'payment_date' => '2026-04-10',
            'paid_from_account_id' => $this->bank->id,
            'amount_cents' => $cents,
            'applications' => [['bill_id' => $bill->id, 'amount_cents' => $cents]],
        ]);
        app(BillPaymentPoster::class)->post($payment);

        return $payment->fresh();
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('posts a new bill at the rate typed on it, leaving the rates on file alone', function () {
    ($this->filledForm)()
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->assertSeeHtml('data-test="fx-rate"')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->assertSee('1,000.00 USD is 1,400.00 CAD at this rate.')
        ->assertDontSeeHtml('data-test="fx-use-on-file"')
        ->set('fx_rate', '1.38')
        ->assertSet('fxRateFollowsFile', false)
        ->assertSee('1 USD = 1.38 CAD')
        ->assertSee('1,000.00 USD is 1,380.00 CAD at this rate.')
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->call('postBill')
        ->assertHasNoErrors();

    $bill = Bill::query()->sole();

    expect($bill->currency_code)->toBe('USD')
        ->and(Currency::normalizeRate($bill->fx_rate))->toBe('1.38')
        ->and((int) $bill->home_total_cents)->toBe(138_000)
        ->and(($this->apCredit)($bill))->toBe(138_000)
        // The typed rate is the bill's alone.
        ->and(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0)
        ->and(ExchangeRate::query()->count())->toBe(2);

    // The bill's page shows the rate it converts at, payments or not.
    Livewire::actingAs($this->owner)
        ->test('pages::bills.show', ['company' => $this->company, 'bill' => $bill])
        ->assertSeeHtml('data-test="bill-home-equivalent"')
        ->assertSee('Home equivalent (CAD @ 1.38)')
        ->assertSee('1,380.00');
});

it('keeps the rate on file a new bill was given when it is saved as a draft and posted later', function () {
    ($this->filledForm)()->call('saveDraft')->assertHasNoErrors();

    $bill = Bill::query()->sole();
    expect(Currency::normalizeRate($bill->fx_rate))->toBe('1.4')
        ->and($bill->journal_entry_id)->toBeNull();

    app(BillPoster::class)->post($bill);

    expect(($this->apCredit)($bill))->toBe(140_000);
});

it('follows the date with a filled-in bill rate and keeps a typed one', function () {
    $form = ($this->filledForm)()
        ->assertSet('fx_rate', '1.4')
        ->set('bill_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        // A typed rate stays, and the rate on file is offered instead.
        ->set('fx_rate', '1.38')
        ->set('bill_date', '2026-04-01')
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->set('bill_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42');

    // Nothing on file for the date: the field goes blank and asks for a rate.
    $form->set('bill_date', '2020-01-01')
        ->assertSet('fx_rate', '')
        ->assertSee('No rate on file for this date. Enter one.')
        ->call('postBill')
        ->assertHasErrors(['fx_rate' => 'required']);

    expect(Bill::query()->count())->toBe(0);
});

it('suggests the new date\'s rate when a posted bill\'s date changes, and reposts at it', function () {
    // Posted on 2026-04-10 at the rate on file then, 1.42.
    $bill = ($this->postedBill)('2026-04-10');
    $entryId = $bill->journal_entry_id;

    expect(Currency::normalizeRate($bill->fx_rate))->toBe('1.42');

    ($this->billForm)($bill)
        // Its own rate, which is the rate on file for its date, so it follows.
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('bill_date', '2026-04-01')
        ->assertSet('fx_rate', '1.4')
        ->assertSee('1,000.00 USD is 1,400.00 CAD at this rate.')
        ->call('postBill')
        ->assertHasNoErrors();

    $bill->refresh();

    expect($bill->journal_entry_id)->toBe($entryId)
        ->and($bill->bill_date->toDateString())->toBe('2026-04-01')
        ->and(Currency::normalizeRate($bill->fx_rate))->toBe('1.4')
        ->and((int) $bill->home_total_cents)->toBe(140_000)
        ->and(($this->apCredit)($bill))->toBe(140_000);
});

it('keeps a typed rate on a posted bill when its date changes', function () {
    $bill = ($this->postedBill)('2026-04-01', '1.38');

    ($this->billForm)($bill)
        ->assertSet('fx_rate', '1.38')
        ->assertSet('fxRateFollowsFile', false)
        ->set('bill_date', '2026-04-10')
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.42, fetched automatically (dated 2026-04-10).')
        ->assertSeeHtml('data-test="fx-use-on-file"')
        // And can be changed by hand.
        ->set('fx_rate', '1.5')
        ->call('postBill')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($bill->fresh()->fx_rate))->toBe('1.5')
        ->and(($this->apCredit)($bill))->toBe(150_000);
});

it('holds a paid bill\'s rate, because its payments clear it at that rate', function () {
    $bill = ($this->postedBill)('2026-04-01', '1.38');
    $payment = ($this->payBill)($bill, 50_000);

    $reason = 'Payments are applied to this bill at its exchange rate, so the rate can\'t change. Remove the bill from those payments first.';

    ($this->billForm)($bill->fresh())
        ->assertSet('fx_rate', '1.38')
        ->assertSet('fxRateFixed', $reason)
        ->assertSet('fxRateFollowsFile', false)
        ->assertSeeHtml('data-test="fx-rate-fixed"')
        ->assertSee($reason)
        ->assertDontSeeHtml('data-test="fx-use-on-file"')
        // Neither a new date, nor the rate on file, nor a value sent anyway moves it.
        ->set('bill_date', '2026-04-10')
        ->assertSet('fx_rate', '1.38')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.38')
        ->set('fx_rate', '1.5')
        ->assertSet('fx_rate', '1.38')
        ->call('postBill')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($bill->fresh()->fx_rate))->toBe('1.38');

    // The Action refuses a new rate whatever sends it, and takes the same one.
    $save = fn (string $rate) => app(SaveBill::class)->handle(($this->billData)('2026-04-01', $rate), $bill->fresh());

    expect(fn () => $save('1.5'))->toThrow(PostingValidationException::class, $reason);
    expect(Currency::normalizeRate($save('1.38')->fx_rate))->toBe('1.38');

    // Once the payment no longer holds it, the rate is free again.
    BillPayment::query()->whereKey($payment->id)->update(['status' => 'void']);
    expect(app(FixedExchangeRate::class)->reason($bill->fresh()))->toBeNull();
});

it('keeps what the server worked out about a bill\'s rate out of the browser\'s reach', function (string $property, mixed $value) {
    ($this->filledForm)()->set($property, $value);
})->with([
    'follows file' => ['fxRateFollowsFile', false],
    'currency' => ['fxRateCurrency', 'EUR'],
    'rate on file' => ['fxRateOnFile', ['rate' => '9', 'source' => 'manual', 'date' => '2026-04-01']],
    'fixed' => ['fxRateFixed', null],
])->throws(CannotUpdateLockedPropertyException::class);

it('shows no rate field for a home-currency vendor, and the Action refuses a rate there', function () {
    ($this->filledForm)('2026-04-01', $this->local)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"')
        ->call('postBill')
        ->assertHasNoErrors();

    $bill = Bill::query()->sole();
    expect($bill->fx_rate)->toBeNull();

    Livewire::actingAs($this->owner)
        ->test('pages::bills.show', ['company' => $this->company, 'bill' => $bill])
        ->assertDontSeeHtml('data-test="bill-home-equivalent"');

    expect(fn () => app(SaveBill::class)->handle(($this->billData)('2026-04-01', '1.35', $this->local)))
        ->toThrow(PostingValidationException::class, 'This transaction is in the home currency, so it takes no exchange rate.');
});

it('drops a typed bill rate when the vendor changes to another currency or the home one', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'EUR');
    $this->company->refresh();
    ExchangeRate::create([
        'company_id' => null, 'base_code' => 'EUR', 'quote_code' => 'CAD',
        'rate' => '1.60', 'rate_date' => '2026-04-01', 'source' => ExchangeRate::SOURCE_API,
    ]);
    $euro = Contact::create(['display_name' => 'EU Vendor', 'is_vendor' => true, 'currency_code' => 'EUR']);

    ($this->filledForm)()
        ->set('fx_rate', '1.38')
        ->call('selectContact', $euro->id)
        ->assertSet('fx_rate', '1.6')
        ->assertSee('1 EUR = 1.6 CAD')
        ->call('selectContact', $this->local->id)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"');
});

it('fills in the rate when a bill is copied from a foreign vendor\'s bill', function () {
    $source = ($this->postedBill)('2026-04-01', '1.38');

    Livewire::withQueryParams(['from' => $source->id])
        ->actingAs($this->owner)
        ->test('pages::bills.form', ['company' => $this->company])
        ->assertSet('contact_id', $this->vendor->id)
        // The copy is a new bill: the rate on file for its own date, not the
        // source's typed 1.38, and it follows the date.
        ->assertSet('fxRateFollowsFile', true)
        ->set('bill_date', '2026-04-01')
        ->assertSet('fx_rate', '1.4');
});

// ── The API ─────────────────────────────────────────────────────────────────

describe('the bill API', function () {
    beforeEach(function () {
        ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
        $this->headers = ['Authorization' => 'Bearer '.$plain];

        $this->apiPayload = fn (array $overrides = []): array => array_merge([
            'contact_id' => $this->vendor->id,
            'bill_date' => '2026-04-01',
            'lines' => [['account_id' => $this->expense->id, 'description' => 'Imported service', 'quantity' => 1, 'unit_price_cents' => 100_000]],
        ], $overrides);

        app()->forgetInstance('current_company');
    });

    afterEach(function () {
        app()->forgetInstance('current_api_key');
    });

    it('creates a bill at the rate sent and reports its currency, rate and home total', function () {
        $response = $this->postJson('/api/v1/bills', ($this->apiPayload)(['fx_rate' => '1.38']), $this->headers);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.currency_code', 'USD')
            ->assertJsonPath('data.fx_rate', '1.38')
            ->assertJsonPath('data.home_total_cents', 138_000);

        // Without a rate, the rate on file for the date is locked at posting.
        $this->postJson('/api/v1/bills', ($this->apiPayload)(['bill_date' => '2026-04-10']), $this->headers)
            ->assertStatus(201)
            ->assertJsonPath('data.fx_rate', '1.42')
            ->assertJsonPath('data.home_total_cents', 142_000);
    });

    it('replaces a bill\'s rate on update when one is sent, and keeps it when none is', function () {
        $id = $this->postJson('/api/v1/bills', ($this->apiPayload)(['fx_rate' => '1.38']), $this->headers)->json('data.id');

        $this->putJson('/api/v1/bills/'.$id, ($this->apiPayload)(['bill_date' => '2026-04-10']), $this->headers)
            ->assertStatus(200)
            ->assertJsonPath('data.bill_date', '2026-04-10')
            ->assertJsonPath('data.fx_rate', '1.38');

        $this->putJson('/api/v1/bills/'.$id, ($this->apiPayload)(['fx_rate' => 1.5]), $this->headers)
            ->assertStatus(200)
            ->assertJsonPath('data.fx_rate', '1.5')
            ->assertJsonPath('data.home_total_cents', 150_000);
    });

    it('refuses a rate on a home-currency bill, a bad rate, and a new rate on a paid bill', function () {
        $this->postJson('/api/v1/bills', ($this->apiPayload)(['contact_id' => $this->local->id, 'fx_rate' => '1.35']), $this->headers)
            ->assertStatus(422);

        $this->postJson('/api/v1/bills', ($this->apiPayload)(['fx_rate' => '0']), $this->headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors('fx_rate');

        app()->instance('current_company', $this->company);
        $bill = ($this->postedBill)('2026-04-01', '1.38');
        ($this->payBill)($bill, 50_000);
        app()->forgetInstance('current_company');

        $this->putJson('/api/v1/bills/'.$bill->id, ($this->apiPayload)(['fx_rate' => '1.5']), $this->headers)
            ->assertStatus(422);

        expect(Currency::normalizeRate(Bill::withoutGlobalScopes()->find($bill->id)->fx_rate))->toBe('1.38');
    });
});
