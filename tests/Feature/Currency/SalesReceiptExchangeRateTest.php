<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\ExchangeRate;
use App\Models\SalesReceipt;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\FixedExchangeRate;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\SalesReceiptPoster;
use App\Support\Currency;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * The Exchange rate field on the sales receipt form: a sales receipt converts
 * at its own rate, filled in with the rate on file for its date and open to
 * another, until a deposit holds it (the deposit clears Undeposited Funds by
 * the receipt's home amount at that rate).
 *
 * Fetched rates on file: 1.40 for 2026-04-01 and 1.42 for 2026-04-10. The
 * receipt is 1,000.00 USD, tax-free, deposited straight to the bank.
 */

beforeEach(function () {
    // No test here may reach the real rate provider.
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);

    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();

    $this->owner = actAsCompanyOwner($this->company);

    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();

    $this->customer = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $this->local = Contact::create(['display_name' => 'Local Customer', 'is_customer' => true]);

    foreach (['2026-04-01' => '1.40', '2026-04-10' => '1.42'] as $date => $rate) {
        ExchangeRate::create([
            'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
            'rate' => $rate, 'rate_date' => $date, 'source' => ExchangeRate::SOURCE_API,
        ]);
    }

    $this->receiptForm = fn (?SalesReceipt $receipt = null) => Livewire::actingAs($this->owner)
        ->test('pages::sales-receipts.form', array_filter(['company' => $this->company, 'receipt' => $receipt]));

    // The form, with the customer chosen and one tax-free 1,000.00 line.
    $this->filledForm = fn (string $date = '2026-04-01', ?Contact $customer = null) => ($this->receiptForm)()
        ->set('receipt_date', $date)
        ->call('selectContact', ($customer ?? $this->customer)->id)
        ->set('deposit_to_account_id', $this->bank->id)
        ->set('lines.0.account_id', $this->income->id)
        ->set('lines.0.description', 'Counter sale')
        ->set('lines.0.tax_code_ids', [])
        ->set('lines.0.tax_code_id', null)
        ->set('lines.0.quantity', '1')
        ->set('lines.0.unit_price', '1000.00');

    $this->receiptData = fn (string $date, ?string $rate = null, ?Contact $customer = null): array => array_filter([
        'contact_id' => ($customer ?? $this->customer)->id,
        'receipt_date' => $date,
        'deposit_to_account_id' => $this->bank->id,
        'fx_rate' => $rate,
        'lines' => [[
            'account_id' => $this->income->id,
            'description' => 'Counter sale',
            'quantity' => '1',
            'unit_price_cents' => 100_000,
        ]],
    ], fn ($value) => $value !== null);

    // A posted sales receipt saved through the Action.
    $this->postedReceipt = function (string $date, ?string $rate = null): SalesReceipt {
        $receipt = app(SaveSalesReceipt::class)->handle(($this->receiptData)($date, $rate));

        app(SalesReceiptPoster::class)->post($receipt);

        return $receipt->fresh();
    };

    // The home cents the receipt's entry debits to the bank.
    $this->bankDebit = fn (SalesReceipt $receipt): int => (int) $receipt->fresh()->journalEntry->lines
        ->firstWhere('account_id', $this->bank->id)->debit_cents;
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('posts a new sales receipt at the rate typed on it, leaving the rates on file alone', function () {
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
        ->call('post')
        ->assertHasNoErrors();

    $receipt = SalesReceipt::query()->sole();

    expect($receipt->currency_code)->toBe('USD')
        ->and(Currency::normalizeRate($receipt->fx_rate))->toBe('1.38')
        ->and((int) $receipt->home_total_cents)->toBe(138_000)
        ->and(($this->bankDebit)($receipt))->toBe(138_000)
        ->and(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0)
        ->and(ExchangeRate::query()->count())->toBe(2);

    Livewire::actingAs($this->owner)
        ->test('pages::sales-receipts.show', ['company' => $this->company, 'receipt' => $receipt])
        ->assertSeeHtml('data-test="document-exchange-rate"')
        ->assertSee('1 USD = 1.38 CAD')
        ->assertSee('1,380.00 CAD');
});

it('keeps the rate a draft sales receipt was saved with when it posts later', function () {
    ($this->filledForm)()->call('saveDraft')->assertHasNoErrors();

    $receipt = SalesReceipt::query()->sole();
    expect(Currency::normalizeRate($receipt->fx_rate))->toBe('1.4')
        ->and($receipt->journal_entry_id)->toBeNull();

    // The page shows the saved rate before it posts.
    Livewire::actingAs($this->owner)
        ->test('pages::sales-receipts.show', ['company' => $this->company, 'receipt' => $receipt])
        ->assertSee('1 USD = 1.4 CAD');

    app(SalesReceiptPoster::class)->post($receipt);

    expect(($this->bankDebit)($receipt))->toBe(140_000);
});

it('follows the date with a filled-in sales receipt rate and keeps a typed one', function () {
    $form = ($this->filledForm)()
        ->assertSet('fx_rate', '1.4')
        ->set('receipt_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('fx_rate', '1.38')
        ->set('receipt_date', '2026-04-01')
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->set('receipt_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42');

    // Nothing on file for the date: the field goes blank and asks for a rate.
    $form->set('receipt_date', '2020-01-01')
        ->assertSet('fx_rate', '')
        ->assertSee('No rate on file for this date. Enter one.')
        ->call('post')
        ->assertHasErrors(['fx_rate' => 'required']);

    expect(SalesReceipt::query()->count())->toBe(0);
});

it('suggests the new date\'s rate when a posted sales receipt\'s date changes, and reposts at it', function () {
    $receipt = ($this->postedReceipt)('2026-04-10');
    $entryId = $receipt->journal_entry_id;

    expect(Currency::normalizeRate($receipt->fx_rate))->toBe('1.42');

    ($this->receiptForm)($receipt)
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('receipt_date', '2026-04-01')
        ->assertSet('fx_rate', '1.4')
        ->call('post')
        ->assertHasNoErrors();

    $receipt->refresh();

    expect($receipt->journal_entry_id)->toBe($entryId)
        ->and($receipt->receipt_date->toDateString())->toBe('2026-04-01')
        ->and(Currency::normalizeRate($receipt->fx_rate))->toBe('1.4')
        ->and((int) $receipt->home_total_cents)->toBe(140_000)
        ->and(($this->bankDebit)($receipt))->toBe(140_000);
});

it('keeps a typed rate on a posted sales receipt when its date changes', function () {
    $receipt = ($this->postedReceipt)('2026-04-01', '1.38');

    ($this->receiptForm)($receipt)
        ->assertSet('fx_rate', '1.38')
        ->assertSet('fxRateFollowsFile', false)
        ->set('receipt_date', '2026-04-10')
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.42, fetched automatically (dated 2026-04-10).')
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->set('fx_rate', '1.5')
        ->call('post')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($receipt->fresh()->fx_rate))->toBe('1.5')
        ->and(($this->bankDebit)($receipt))->toBe(150_000);
});

it('holds the rate of a sales receipt a deposit holds', function () {
    $receipt = ($this->postedReceipt)('2026-04-01', '1.38');

    $deposit = Deposit::create([
        'bank_account_id' => $this->bank->id,
        'deposit_no' => 'DEP-1',
        'deposit_date' => '2026-04-02',
        'amount_cents' => 100_000,
        'status' => 'posted',
    ]);
    $deposit->lines()->create(['sales_receipt_id' => $receipt->id, 'amount_cents' => 100_000, 'line_order' => 0]);

    $reason = 'This sales receipt is in a deposit, so its exchange rate can\'t change. Take it off the deposit first.';

    expect(app(FixedExchangeRate::class)->reason($receipt->fresh()))->toBe($reason);

    ($this->receiptForm)($receipt->fresh())
        ->assertSet('fx_rate', '1.38')
        ->assertSet('fxRateFixed', $reason)
        ->assertSet('fxRateFollowsFile', false)
        ->assertSeeHtml('data-test="fx-rate-fixed"')
        ->assertSee($reason)
        ->assertDontSeeHtml('data-test="fx-use-on-file"')
        // Neither a new date, nor the rate on file, nor a value sent anyway moves it.
        ->set('receipt_date', '2026-04-10')
        ->assertSet('fx_rate', '1.38')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.38')
        ->set('fx_rate', '1.5')
        ->assertSet('fx_rate', '1.38')
        ->call('post')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($receipt->fresh()->fx_rate))->toBe('1.38')
        ->and(($this->bankDebit)($receipt))->toBe(138_000);

    // The Action refuses a new rate whatever sends it, and takes the same one.
    expect(fn () => app(SaveSalesReceipt::class)->handle(($this->receiptData)('2026-04-01', '1.5'), $receipt->fresh()))
        ->toThrow(PostingValidationException::class, $reason);
    expect(Currency::normalizeRate(app(SaveSalesReceipt::class)->handle(($this->receiptData)('2026-04-01', '1.38'), $receipt->fresh())->fx_rate))
        ->toBe('1.38');

    // A void deposit holds nothing, so the rate is free again.
    $deposit->forceFill(['status' => 'void'])->save();
    expect(app(FixedExchangeRate::class)->reason($receipt->fresh()))->toBeNull();
});

it('keeps what the server worked out about a sales receipt\'s rate out of the browser\'s reach', function (string $property, mixed $value) {
    ($this->filledForm)()->set($property, $value);
})->with([
    'follows file' => ['fxRateFollowsFile', false],
    'currency' => ['fxRateCurrency', 'EUR'],
    'rate on file' => ['fxRateOnFile', ['rate' => '9', 'source' => 'manual', 'date' => '2026-04-01']],
    'fixed' => ['fxRateFixed', 'held'],
])->throws(CannotUpdateLockedPropertyException::class);

it('shows no rate field for a home-currency or walk-in sale, and the Action refuses a rate there', function () {
    ($this->filledForm)('2026-04-01', $this->local)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"')
        ->call('post')
        ->assertHasNoErrors();

    $receipt = SalesReceipt::query()->sole();
    expect($receipt->fx_rate)->toBeNull();

    Livewire::actingAs($this->owner)
        ->test('pages::sales-receipts.show', ['company' => $this->company, 'receipt' => $receipt])
        ->assertDontSeeHtml('data-test="document-exchange-rate"');

    // A walk-in sale (no customer) is in the home currency too.
    ($this->receiptForm)()
        ->set('receipt_date', '2026-04-01')
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"');

    expect(fn () => app(SaveSalesReceipt::class)->handle(($this->receiptData)('2026-04-01', '1.35', $this->local)))
        ->toThrow(PostingValidationException::class, 'This transaction is in the home currency, so it takes no exchange rate.');
});

it('takes a rate with an explicit currency and no customer', function () {
    $receipt = app(SaveSalesReceipt::class)->handle([
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->bank->id,
        'currency_code' => 'usd',
        'fx_rate' => '1.38',
        'lines' => [['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 100_000]],
    ]);

    app(SalesReceiptPoster::class)->post($receipt);

    expect($receipt->fresh()->currency_code)->toBe('USD')
        ->and(Currency::normalizeRate($receipt->fresh()->fx_rate))->toBe('1.38')
        ->and(($this->bankDebit)($receipt))->toBe(138_000);
});
