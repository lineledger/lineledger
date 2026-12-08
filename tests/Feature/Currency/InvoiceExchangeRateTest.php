<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\FixedExchangeRate;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\ReceiptPoster;
use App\Support\Accounting\DocumentExchangeRate;
use App\Support\Currency;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * The Exchange rate field on the invoice form: an invoice converts at its own
 * rate, filled in with the rate on file for its date and open to another.
 *
 * Fetched rates on file: 1.40 for 2026-04-01 and 1.42 for 2026-04-10. The
 * invoice is 1,000.00 USD, tax-free.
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
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();

    $this->customer = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $this->local = Contact::create(['display_name' => 'Local Customer', 'is_customer' => true]);

    foreach (['2026-04-01' => '1.40', '2026-04-10' => '1.42'] as $date => $rate) {
        ExchangeRate::create([
            'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
            'rate' => $rate, 'rate_date' => $date, 'source' => ExchangeRate::SOURCE_API,
        ]);
    }

    $this->invoiceForm = fn (?Invoice $invoice = null) => Livewire::actingAs($this->owner)
        ->test('pages::invoices.form', array_filter(['company' => $this->company, 'invoice' => $invoice]));

    // The form, with the customer chosen and one tax-free 1,000.00 line.
    $this->filledForm = fn (string $date = '2026-04-01', ?Contact $customer = null) => ($this->invoiceForm)()
        ->set('invoice_date', $date)
        ->call('selectContact', ($customer ?? $this->customer)->id)
        ->set('lines.0.account_id', $this->income->id)
        ->set('lines.0.description', 'Export sale')
        ->set('lines.0.tax_code_id', null)
        ->set('lines.0.quantity', '1')
        ->set('lines.0.unit_price', '1000.00');

    // A posted invoice saved through the Action, as the API saves one.
    $this->postedInvoice = function (string $date, ?string $rate = null): Invoice {
        $invoice = app(SaveInvoice::class)->handle(array_filter([
            'contact_id' => $this->customer->id,
            'invoice_date' => $date,
            'fx_rate' => $rate,
            'lines' => [[
                'account_id' => $this->income->id,
                'description' => 'Export sale',
                'quantity' => '1',
                'unit_price_cents' => 100_000,
            ]],
        ], fn ($value) => $value !== null));

        app(InvoicePoster::class)->post($invoice);

        return $invoice->fresh();
    };

    $this->arDebit = fn (Invoice $invoice): int => (int) $invoice->fresh()->journalEntry->lines
        ->firstWhere('account_id', $this->usd->ar_account_id)->debit_cents;
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('posts a new invoice at the rate typed on it, leaving the rates on file alone', function () {
    ($this->filledForm)()
        // Filled in with the rate on file, and told where it came from.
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
        ->call('postInvoice')
        ->assertHasNoErrors();

    $invoice = Invoice::query()->sole();

    expect($invoice->currency_code)->toBe('USD')
        ->and(Currency::normalizeRate($invoice->fx_rate))->toBe('1.38')
        ->and((int) $invoice->home_total_cents)->toBe(138_000)
        ->and(($this->arDebit)($invoice))->toBe(138_000)
        // The typed rate is the invoice's alone.
        ->and(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0)
        ->and(ExchangeRate::query()->count())->toBe(2);

    Livewire::actingAs($this->owner)
        ->test('pages::invoices.show', ['company' => $this->company, 'invoice' => $invoice])
        ->assertSee('Home equivalent (CAD @ 1.38)');
});

it('keeps the rate on file a new invoice was given when it is saved as a draft and posted later', function () {
    ($this->filledForm)()->call('saveDraft')->assertHasNoErrors();

    $invoice = Invoice::query()->sole();
    expect(Currency::normalizeRate($invoice->fx_rate))->toBe('1.4')
        ->and($invoice->journal_entry_id)->toBeNull();

    app(InvoicePoster::class)->post($invoice);

    expect(($this->arDebit)($invoice))->toBe(140_000);
});

it('follows the date with a filled-in rate and keeps a typed one', function () {
    $form = ($this->filledForm)()
        ->assertSet('fx_rate', '1.4')
        ->set('invoice_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        // A typed rate stays, and the rate on file is offered instead.
        ->set('fx_rate', '1.38')
        ->set('invoice_date', '2026-04-01')
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->set('invoice_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42');

    // Nothing on file for the date: the field goes blank and asks for a rate.
    $form->set('invoice_date', '2020-01-01')
        ->assertSet('fx_rate', '')
        ->assertSee('No rate on file for this date. Enter one.')
        ->call('postInvoice')
        ->assertHasErrors(['fx_rate' => 'required']);

    expect(Invoice::query()->count())->toBe(0);
});

it('suggests the new date\'s rate when a posted invoice\'s date changes, and reposts at it', function () {
    // Posted on 2026-04-10 at the rate on file then, 1.42.
    $invoice = ($this->postedInvoice)('2026-04-10');
    $entryId = $invoice->journal_entry_id;

    expect(Currency::normalizeRate($invoice->fx_rate))->toBe('1.42');

    ($this->invoiceForm)($invoice)
        // Its own rate, which is the rate on file for its date, so it follows.
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->set('invoice_date', '2026-04-01')
        ->assertSet('fx_rate', '1.4')
        ->assertSee('1,000.00 USD is 1,400.00 CAD at this rate.')
        ->call('postInvoice')
        ->assertHasNoErrors();

    $invoice->refresh();

    expect($invoice->journal_entry_id)->toBe($entryId)
        ->and($invoice->invoice_date->toDateString())->toBe('2026-04-01')
        ->and(Currency::normalizeRate($invoice->fx_rate))->toBe('1.4')
        ->and((int) $invoice->home_total_cents)->toBe(140_000)
        ->and(($this->arDebit)($invoice))->toBe(140_000);
});

it('offers the rate on file for an invoice whose date moved without its rate', function () {
    // Posted on 2026-04-10 at 1.42, then moved to 2026-04-01 by a caller that
    // sent no rate (the API keeps a saved rate): dated one day, converted at
    // another day's rate.
    $invoice = ($this->postedInvoice)('2026-04-10');

    app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-04-01',
        'lines' => [['account_id' => $this->income->id, 'description' => 'Export sale', 'quantity' => '1', 'unit_price_cents' => 100_000]],
    ], $invoice);
    app(InvoicePoster::class)->repost($invoice->fresh());

    expect(Currency::normalizeRate($invoice->fresh()->fx_rate))->toBe('1.42');

    ($this->invoiceForm)($invoice->fresh())
        // Not the rate on file for its date, so it stays until asked.
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', false)
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.4')
        ->call('postInvoice')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($invoice->fresh()->fx_rate))->toBe('1.4')
        ->and(($this->arDebit)($invoice))->toBe(140_000);
});

it('keeps a typed rate on a posted invoice when its date changes', function () {
    $invoice = ($this->postedInvoice)('2026-04-01', '1.38');

    ($this->invoiceForm)($invoice)
        ->assertSet('fx_rate', '1.38')
        ->assertSet('fxRateFollowsFile', false)
        ->set('invoice_date', '2026-04-10')
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.42, fetched automatically (dated 2026-04-10).')
        ->assertSeeHtml('data-test="fx-use-on-file"')
        // And can be changed by hand.
        ->set('fx_rate', '1.5')
        ->call('postInvoice')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($invoice->fresh()->fx_rate))->toBe('1.5')
        ->and(($this->arDebit)($invoice))->toBe(150_000);
});

it('holds a paid invoice\'s rate, because its payments clear it at that rate', function () {
    $invoice = ($this->postedInvoice)('2026-04-01', '1.38');

    $receipt = app(SaveReceipt::class)->handle([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-04-10',
        'deposit_to_account_id' => $this->bank->id,
        'amount_cents' => 50_000,
        'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => 50_000]],
    ]);
    app(ReceiptPoster::class)->post($receipt);

    $reason = 'Payments are applied to this invoice at its exchange rate, so the rate can\'t change. Remove the invoice from those payments first.';

    ($this->invoiceForm)($invoice->fresh())
        ->assertSet('fx_rate', '1.38')
        ->assertSet('fxRateFixed', $reason)
        ->assertSet('fxRateFollowsFile', false)
        ->assertSeeHtml('data-test="fx-rate-fixed"')
        ->assertSee($reason)
        ->assertDontSeeHtml('data-test="fx-use-on-file"')
        // Neither a new date, nor the rate on file, nor a value sent anyway moves it.
        ->set('invoice_date', '2026-04-10')
        ->assertSet('fx_rate', '1.38')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.38')
        ->set('fx_rate', '1.5')
        ->assertSet('fx_rate', '1.38')
        ->call('postInvoice')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($invoice->fresh()->fx_rate))->toBe('1.38');

    // The Action refuses a new rate whatever sends it, and takes the same one.
    $save = fn (string $rate) => app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-04-01',
        'fx_rate' => $rate,
        'lines' => [['account_id' => $this->income->id, 'description' => 'Export sale', 'quantity' => '1', 'unit_price_cents' => 100_000]],
    ], $invoice->fresh());

    expect(fn () => $save('1.5'))->toThrow(PostingValidationException::class, $reason);
    expect(Currency::normalizeRate($save('1.38')->fx_rate))->toBe('1.38');

    // Once the payment no longer holds it, the rate is free again.
    CustomerReceipt::query()->whereKey($receipt->id)->update(['status' => 'void']);
    expect(app(FixedExchangeRate::class)->reason($invoice->fresh()))->toBeNull();
});

it('keeps what the server worked out about an invoice\'s rate out of the browser\'s reach', function (string $property, mixed $value) {
    ($this->filledForm)()->set($property, $value);
})->with([
    'follows file' => ['fxRateFollowsFile', false],
    'currency' => ['fxRateCurrency', 'EUR'],
    'rate on file' => ['fxRateOnFile', ['rate' => '9', 'source' => 'manual', 'date' => '2026-04-01']],
    'fixed' => ['fxRateFixed', null],
])->throws(CannotUpdateLockedPropertyException::class);

it('shows no rate field for a home-currency customer, and the Action refuses a rate there', function () {
    ($this->filledForm)('2026-04-01', $this->local)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"')
        ->call('postInvoice')
        ->assertHasNoErrors();

    expect(Invoice::query()->sole()->fx_rate)->toBeNull();

    expect(fn () => app(SaveInvoice::class)->handle([
        'contact_id' => $this->local->id,
        'invoice_date' => '2026-04-01',
        'fx_rate' => '1.35',
        'lines' => [['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 100_000]],
    ]))->toThrow(PostingValidationException::class, 'This transaction is in the home currency, so it takes no exchange rate.');
});

it('drops a typed rate when the customer changes to another currency or the home one', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'EUR');
    $this->company->refresh();
    ExchangeRate::create([
        'company_id' => null, 'base_code' => 'EUR', 'quote_code' => 'CAD',
        'rate' => '1.60', 'rate_date' => '2026-04-01', 'source' => ExchangeRate::SOURCE_API,
    ]);
    $euro = Contact::create(['display_name' => 'EU Customer', 'is_customer' => true, 'currency_code' => 'EUR']);

    ($this->filledForm)()
        ->set('fx_rate', '1.38')
        ->call('selectContact', $euro->id)
        ->assertSet('fx_rate', '1.6')
        ->assertSee('1 EUR = 1.6 CAD')
        ->call('selectContact', $this->local->id)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"');
});

it('shows the invoice rate field in French', function () {
    app()->setLocale('fr');

    ($this->filledForm)()
        ->assertSee('Taux de change')
        ->assertSee('Rempli avec le taux enregistré pour cette date.');
});

it('works out the rate a document saves from the rate sent and the one stored', function () {
    // Foreign, a rate sent: it replaces the stored one, normalized.
    expect(DocumentExchangeRate::columns(true, '1.3800', null))->toBe(['fx_rate' => '1.38'])
        ->and(DocumentExchangeRate::columns(true, 1.5, '1.38000000'))->toBe(['fx_rate' => '1.5'])
        // The same rate again is not rewritten.
        ->and(DocumentExchangeRate::columns(true, '1.38', '1.38000000'))->toBe([])
        // Nothing sent: the stored rate stays.
        ->and(DocumentExchangeRate::columns(true, null, '1.38000000'))->toBe([])
        ->and(DocumentExchangeRate::columns(true, '', null))->toBe([])
        // A stored rate for another currency, or on a home document, goes.
        ->and(DocumentExchangeRate::columns(true, null, '1.38000000', storedApplies: false))->toBe(['fx_rate' => null])
        ->and(DocumentExchangeRate::columns(false, null, '1.38000000'))->toBe(['fx_rate' => null])
        ->and(DocumentExchangeRate::columns(false, null, null))->toBe([])
        // A rate for another currency is replaced even while the old one is fixed.
        ->and(DocumentExchangeRate::columns(true, '1.6', '1.38000000', storedApplies: false, fixedReason: 'held'))->toBe(['fx_rate' => '1.6'])
        // A fixed rate takes itself again.
        ->and(DocumentExchangeRate::columns(true, '1.38', '1.38000000', fixedReason: 'held'))->toBe([]);

    expect(fn () => DocumentExchangeRate::columns(true, '1.5', '1.38000000', fixedReason: 'held'))
        ->toThrow(PostingValidationException::class, 'held');
    expect(fn () => DocumentExchangeRate::columns(false, '1.38', null))
        ->toThrow(PostingValidationException::class, 'This transaction is in the home currency, so it takes no exchange rate.');

    foreach (['0', '-1', '1.123456789', 'abc'] as $bad) {
        expect(fn () => DocumentExchangeRate::columns(true, $bad, null))
            ->toThrow(PostingValidationException::class, 'Enter an exchange rate above zero, with at most 8 decimal places.');
    }
});

it('holds the rate of a customer payment a deposit holds', function () {
    $invoice = ($this->postedInvoice)('2026-04-01', '1.38');

    $receipt = app(SaveReceipt::class)->handle([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->bank->id,
        'amount_cents' => 100_000,
        'fx_rate' => '1.35',
        'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => 100_000]],
    ]);
    app(ReceiptPoster::class)->post($receipt);

    $deposit = Deposit::create([
        'bank_account_id' => $this->bank->id,
        'deposit_no' => 'DEP-1',
        'deposit_date' => '2026-04-02',
        'amount_cents' => 100_000,
        'status' => 'posted',
    ]);
    $deposit->lines()->create(['customer_receipt_id' => $receipt->id, 'amount_cents' => 100_000, 'line_order' => 0]);

    $reason = 'This payment is in a deposit, so its exchange rate can\'t change. Take it off the deposit first.';

    expect(app(FixedExchangeRate::class)->reason($receipt->fresh()))->toBe($reason);

    Livewire::actingAs($this->owner)
        ->test('pages::receipts.form', ['company' => $this->company, 'receipt' => $receipt->fresh()])
        ->assertSet('fx_rate', '1.35')
        ->assertSet('fxRateFixed', $reason)
        ->assertSee($reason);

    expect(fn () => app(SaveReceipt::class)->handle([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->bank->id,
        'amount_cents' => 100_000,
        'fx_rate' => '1.5',
        'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => 100_000]],
    ], $receipt->fresh()))->toThrow(PostingValidationException::class, $reason);

    // A void deposit holds nothing.
    $deposit->forceFill(['status' => 'void'])->save();
    expect(app(FixedExchangeRate::class)->reason($receipt->fresh()))->toBeNull();
});

// ── The API ─────────────────────────────────────────────────────────────────

describe('the invoice API', function () {
    beforeEach(function () {
        ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
        $this->headers = ['Authorization' => 'Bearer '.$plain];

        $this->apiPayload = fn (array $overrides = []): array => array_merge([
            'contact_id' => $this->customer->id,
            'invoice_date' => '2026-04-01',
            'lines' => [['account_id' => $this->income->id, 'description' => 'Export sale', 'quantity' => 1, 'unit_price_cents' => 100_000]],
        ], $overrides);

        app()->forgetInstance('current_company');
    });

    afterEach(function () {
        app()->forgetInstance('current_api_key');
    });

    it('creates an invoice at the rate sent and reports its currency, rate and home total', function () {
        $response = $this->postJson('/api/v1/invoices', ($this->apiPayload)(['fx_rate' => '1.38']), $this->headers);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.currency_code', 'USD')
            ->assertJsonPath('data.fx_rate', '1.38')
            ->assertJsonPath('data.home_total_cents', 138_000);

        // Without a rate, the rate on file for the date is locked at posting.
        $this->postJson('/api/v1/invoices', ($this->apiPayload)(['invoice_date' => '2026-04-10']), $this->headers)
            ->assertStatus(201)
            ->assertJsonPath('data.fx_rate', '1.42')
            ->assertJsonPath('data.home_total_cents', 142_000);
    });

    it('replaces the rate on update when one is sent, and keeps it when none is', function () {
        $id = $this->postJson('/api/v1/invoices', ($this->apiPayload)(['fx_rate' => '1.38']), $this->headers)->json('data.id');

        $this->putJson('/api/v1/invoices/'.$id, ($this->apiPayload)(['invoice_date' => '2026-04-10']), $this->headers)
            ->assertStatus(200)
            ->assertJsonPath('data.invoice_date', '2026-04-10')
            ->assertJsonPath('data.fx_rate', '1.38');

        $this->putJson('/api/v1/invoices/'.$id, ($this->apiPayload)(['fx_rate' => 1.5]), $this->headers)
            ->assertStatus(200)
            ->assertJsonPath('data.fx_rate', '1.5')
            ->assertJsonPath('data.home_total_cents', 150_000);
    });

    it('refuses a rate on a home-currency invoice, a bad rate, and a new rate on a paid invoice', function () {
        $this->postJson('/api/v1/invoices', ($this->apiPayload)(['contact_id' => $this->local->id, 'fx_rate' => '1.35']), $this->headers)
            ->assertStatus(422);

        $this->postJson('/api/v1/invoices', ($this->apiPayload)(['fx_rate' => '0']), $this->headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors('fx_rate');

        app()->instance('current_company', $this->company);
        $invoice = ($this->postedInvoice)('2026-04-01', '1.38');
        $receipt = app(SaveReceipt::class)->handle([
            'contact_id' => $this->customer->id,
            'receipt_date' => '2026-04-10',
            'deposit_to_account_id' => $this->bank->id,
            'amount_cents' => 50_000,
            'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => 50_000]],
        ]);
        app(ReceiptPoster::class)->post($receipt);
        app()->forgetInstance('current_company');

        $this->putJson('/api/v1/invoices/'.$invoice->id, ($this->apiPayload)(['fx_rate' => '1.5']), $this->headers)
            ->assertStatus(422);

        expect(Currency::normalizeRate(Invoice::withoutGlobalScopes()->find($invoice->id)->fx_rate))->toBe('1.38');
    });
});
