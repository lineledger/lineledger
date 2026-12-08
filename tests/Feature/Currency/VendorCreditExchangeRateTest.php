<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Enums\AccountSubtype;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\ExchangeRate;
use App\Models\VendorCredit;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\VendorCreditPoster;
use App\Support\Currency;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * The Exchange rate field on the vendor credit form, and the rate on the
 * credit's page. A vendor credit converts at its own rate, filled in with the
 * rate on file for its date and open to another. Nothing else clears payables
 * at a credit's rate, so it can always change.
 *
 * Fetched rates on file: 1.40 for 2026-04-01 and 1.42 for 2026-04-10. The
 * credit is 1,000.00 USD, tax-free.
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

    $this->vendor = Contact::create(['display_name' => 'US Vendor', 'is_vendor' => true, 'currency_code' => 'USD']);
    $this->local = Contact::create(['display_name' => 'Local Vendor', 'is_vendor' => true]);

    foreach (['2026-04-01' => '1.40', '2026-04-10' => '1.42'] as $date => $rate) {
        ExchangeRate::create([
            'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
            'rate' => $rate, 'rate_date' => $date, 'source' => ExchangeRate::SOURCE_API,
        ]);
    }

    $this->creditForm = fn (?VendorCredit $credit = null) => Livewire::actingAs($this->owner)
        ->test('pages::vendor-credits.form', array_filter(['company' => $this->company, 'vendor_credit' => $credit]));

    // The form, with the vendor chosen and one tax-free 1,000.00 line.
    $this->filledForm = fn (string $date = '2026-04-01', ?Contact $vendor = null) => ($this->creditForm)()
        ->set('vendor_credit_date', $date)
        ->call('selectContact', ($vendor ?? $this->vendor)->id)
        ->set('lines.0.account_id', $this->expense->id)
        ->set('lines.0.description', 'Returned goods')
        ->set('lines.0.tax_code_id', null)
        ->set('lines.0.quantity', '1')
        ->set('lines.0.unit_price', '1000.00');

    $this->creditData = fn (string $date, ?string $rate = null, ?Contact $vendor = null): array => array_filter([
        'contact_id' => ($vendor ?? $this->vendor)->id,
        'vendor_credit_date' => $date,
        'fx_rate' => $rate,
        'lines' => [[
            'account_id' => $this->expense->id,
            'description' => 'Returned goods',
            'quantity' => '1',
            'unit_price_cents' => 100_000,
        ]],
    ], fn ($value) => $value !== null);

    // A posted vendor credit saved through the Action, as other callers save one.
    $this->postedCredit = function (string $date, ?string $rate = null): VendorCredit {
        $credit = app(SaveVendorCredit::class)->handle(($this->creditData)($date, $rate));

        app(VendorCreditPoster::class)->post($credit);

        return $credit->fresh();
    };

    $this->apDebit = fn (VendorCredit $credit): int => (int) $credit->fresh()->journalEntry->lines
        ->firstWhere('account_id', $this->usd->ap_account_id)->debit_cents;
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('posts a new vendor credit at the rate typed on it, and shows that rate on its page', function () {
    ($this->filledForm)()
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->assertSeeHtml('data-test="fx-rate"')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->assertSee('1,000.00 USD is 1,400.00 CAD at this rate.')
        ->set('fx_rate', '1.38')
        ->assertSet('fxRateFollowsFile', false)
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->call('postVendorCredit')
        ->assertHasNoErrors();

    $credit = VendorCredit::query()->sole();

    expect($credit->currency_code)->toBe('USD')
        ->and(Currency::normalizeRate($credit->fx_rate))->toBe('1.38')
        ->and((int) $credit->home_total_cents)->toBe(138_000)
        ->and(($this->apDebit)($credit))->toBe(138_000)
        ->and(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0);

    Livewire::actingAs($this->owner)
        ->test('pages::vendor-credits.show', ['company' => $this->company, 'vendor_credit' => $credit])
        ->assertSeeHtml('data-test="document-exchange-rate"')
        ->assertSee('1 USD = 1.38 CAD')
        ->assertSee('1,380.00 CAD');
});

it('shows a draft vendor credit\'s rate as the one it was saved with, or none yet', function () {
    ($this->filledForm)()->call('saveDraft')->assertHasNoErrors();

    $credit = VendorCredit::query()->sole();
    expect(Currency::normalizeRate($credit->fx_rate))->toBe('1.4')
        ->and($credit->journal_entry_id)->toBeNull();

    // A draft saved by a caller that sent no rate has none until it posts.
    $bare = app(SaveVendorCredit::class)->handle(($this->creditData)('2026-04-01'));
    expect($bare->fx_rate)->toBeNull();

    Livewire::actingAs($this->owner)
        ->test('pages::vendor-credits.show', ['company' => $this->company, 'vendor_credit' => $bare])
        ->assertSeeHtml('data-test="document-exchange-rate"')
        ->assertSee('The rate on file for the date is locked when this is posted.');

    app(VendorCreditPoster::class)->post($credit);
    expect(($this->apDebit)($credit))->toBe(140_000);
});

it('follows the date with a filled-in vendor credit rate and keeps a typed one', function () {
    ($this->filledForm)()
        ->assertSet('fx_rate', '1.4')
        ->set('vendor_credit_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('fx_rate', '1.38')
        ->set('vendor_credit_date', '2026-04-01')
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->set('vendor_credit_date', '2020-01-01')
        ->assertSet('fx_rate', '')
        ->call('postVendorCredit')
        ->assertHasErrors(['fx_rate' => 'required']);

    expect(VendorCredit::query()->count())->toBe(0);
});

it('suggests the new date\'s rate when a posted vendor credit\'s date changes, and reposts at it', function () {
    $credit = ($this->postedCredit)('2026-04-10');
    $entryId = $credit->journal_entry_id;

    expect(Currency::normalizeRate($credit->fx_rate))->toBe('1.42');

    ($this->creditForm)($credit)
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('vendor_credit_date', '2026-04-01')
        ->assertSet('fx_rate', '1.4')
        ->call('postVendorCredit')
        ->assertHasNoErrors();

    $credit->refresh();

    expect($credit->journal_entry_id)->toBe($entryId)
        ->and($credit->vendor_credit_date->toDateString())->toBe('2026-04-01')
        ->and(Currency::normalizeRate($credit->fx_rate))->toBe('1.4')
        ->and((int) $credit->home_total_cents)->toBe(140_000)
        ->and(($this->apDebit)($credit))->toBe(140_000);
});

it('keeps a typed rate on a posted vendor credit when its date changes', function () {
    $credit = ($this->postedCredit)('2026-04-01', '1.38');

    ($this->creditForm)($credit)
        ->assertSet('fx_rate', '1.38')
        ->assertSet('fxRateFollowsFile', false)
        ->assertSet('fxRateFixed', null)
        ->set('vendor_credit_date', '2026-04-10')
        ->assertSet('fx_rate', '1.38')
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->set('fx_rate', '1.5')
        ->call('postVendorCredit')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($credit->fresh()->fx_rate))->toBe('1.5')
        ->and(($this->apDebit)($credit))->toBe(150_000);

    // A caller that sends no rate keeps the saved one, even with a new date.
    $kept = app(SaveVendorCredit::class)->handle(($this->creditData)('2026-04-01'), $credit->fresh());
    expect(Currency::normalizeRate($kept->fx_rate))->toBe('1.5');
});

it('keeps what the server worked out about a vendor credit\'s rate out of the browser\'s reach', function (string $property, mixed $value) {
    ($this->filledForm)()->set($property, $value);
})->with([
    'follows file' => ['fxRateFollowsFile', false],
    'currency' => ['fxRateCurrency', 'EUR'],
    'rate on file' => ['fxRateOnFile', ['rate' => '9', 'source' => 'manual', 'date' => '2026-04-01']],
    'fixed' => ['fxRateFixed', 'held'],
])->throws(CannotUpdateLockedPropertyException::class);

it('shows no rate for a home-currency vendor credit, and the Action refuses one there', function () {
    ($this->filledForm)('2026-04-01', $this->local)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"')
        ->call('postVendorCredit')
        ->assertHasNoErrors();

    $credit = VendorCredit::query()->sole();
    expect($credit->fx_rate)->toBeNull();

    Livewire::actingAs($this->owner)
        ->test('pages::vendor-credits.show', ['company' => $this->company, 'vendor_credit' => $credit])
        ->assertDontSeeHtml('data-test="document-exchange-rate"');

    expect(fn () => app(SaveVendorCredit::class)->handle(($this->creditData)('2026-04-01', '1.35', $this->local)))
        ->toThrow(PostingValidationException::class, 'This transaction is in the home currency, so it takes no exchange rate.');
});
