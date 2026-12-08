<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Enums\InvoiceStatus;
use App\Enums\PermissionAction;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\ExchangeRate;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\ExchangeRateService;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\ReceiptPoster;
use App\Support\Access\Grant;
use App\Support\Accounting\RealizedExchange;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * The Exchange rate field on Receive payment and Pay bills, the pages that
 * show what a payment converted at, and removing a manual rate in Settings.
 *
 * The case these start from, as PaymentExchangeRateTest does: an invoice (or
 * bill) booked at 1.45, a fetched rate of 1.40 on file for the payment date,
 * and a bank that actually used 1.35.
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
    $this->exchangeAccountId = (int) $this->company->exchange_gain_loss_account_id;
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();

    $this->customer = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $this->vendor = Contact::create(['display_name' => 'US Vendor', 'is_vendor' => true, 'currency_code' => 'USD']);

    // The rates on file: fetched, not typed by anyone.
    $fetched = fn (string $rate, string $date): ExchangeRate => ExchangeRate::create([
        'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate' => $rate, 'rate_date' => $date, 'source' => ExchangeRate::SOURCE_API,
    ]);
    $this->fetched = $fetched('1.40', '2026-04-01');
    $this->fetchedLater = $fetched('1.42', '2026-04-10');

    $this->receiptForm = fn (?CustomerReceipt $receipt = null) => Livewire::actingAs($this->owner)
        ->test('pages::receipts.form', array_filter(['company' => $this->company, 'receipt' => $receipt]));

    $this->paymentForm = fn (?BillPayment $payment = null) => Livewire::actingAs($this->owner)
        ->test('pages::bill-payments.form', array_filter(['company' => $this->company, 'payment' => $payment]));

    // A customer payment of 1,000.00 USD on 2026-04-01, posted through the Action.
    $this->postedReceipt = function ($invoice, ?string $rate = null): CustomerReceipt {
        $receipt = app(SaveReceipt::class)->handle(array_filter([
            'contact_id' => $invoice->contact_id,
            'receipt_date' => '2026-04-01',
            'deposit_to_account_id' => $this->bank->id,
            'amount_cents' => 100_000,
            'fx_rate' => $rate,
            'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => 100_000]],
        ], fn ($value) => $value !== null));

        app(ReceiptPoster::class)->post($receipt);

        return $receipt->fresh();
    };

    // Its payables twin.
    $this->postedPayment = function ($bill, ?string $rate = null): BillPayment {
        $payment = app(SaveBillPayment::class)->handle(array_filter([
            'contact_id' => $bill->contact_id,
            'payment_date' => '2026-04-01',
            'paid_from_account_id' => $this->bank->id,
            'amount_cents' => 100_000,
            'fx_rate' => $rate,
            'applications' => [['bill_id' => $bill->id, 'amount_cents' => 100_000]],
        ], fn ($value) => $value !== null));

        app(BillPaymentPoster::class)->post($payment);

        return $payment->fresh();
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

// ── Receive payment ──────────────────────────────────────────────────────────

it('takes the bank\'s rate on Receive payment and shows the loss on the invoice and the payment', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45'); // 1,000.00 USD booked at 1,450.00 CAD

    $form = ($this->receiptForm)()
        ->set('receipt_date', '2026-04-01')
        ->call('selectContact', $this->customer->id)
        // Prefilled with the rate on file, and told where that rate came from.
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->assertSeeHtml('data-test="fx-rate"')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->assertDontSeeHtml('data-test="fx-use-on-file"')
        ->set('amount', '1000.00')
        ->assertSee('1,000.00 USD is 1,400.00 CAD at this rate.')
        // The bank used 1.35.
        ->set('fx_rate', '1.35')
        ->assertSet('fxRateFollowsFile', false)
        ->assertSee('1 USD = 1.35 CAD')
        ->assertSee('1,000.00 USD is 1,350.00 CAD at this rate.')
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->set('deposit_to_account_id', $this->bank->id)
        ->call('save')
        ->assertHasNoErrors();

    $receipt = CustomerReceipt::query()->sole();
    $form->assertRedirect(route('receipts.show', ['company' => $this->company->slug, 'receipt' => $receipt->id]));

    // The receipt carries its own rate and the home value it gives.
    expect($receipt->currency_code)->toBe('USD')
        ->and(Currency::normalizeRate($receipt->fx_rate))->toBe('1.35')
        ->and($receipt->home_amount_cents)->toBe(135_000);

    // So does the entry: the bank at 1.35, receivables at the invoice's 1.45,
    // and the 100.00 CAD between them as a loss.
    $lines = $receipt->journalEntry->lines;
    $exchangeLine = $lines->firstWhere('account_id', $this->exchangeAccountId);

    expect($lines->firstWhere('account_id', $this->bank->id)->debit_cents)->toBe(135_000)
        ->and($lines->firstWhere('account_id', $this->usd->ar_account_id)->credit_cents)->toBe(145_000)
        ->and($exchangeLine->debit_cents)->toBe(10_000)
        ->and($exchangeLine->memo)->toBe('Realized exchange loss')
        ->and(RealizedExchange::bookedCents($lines, $this->exchangeAccountId))->toBe(-10_000);

    // The typed rate is the payment's alone: Settings has no new rate, and
    // the fetched ones are as they were.
    expect(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0)
        ->and(ExchangeRate::query()->count())->toBe(2)
        ->and(Currency::normalizeRate($this->fetched->fresh()->rate))->toBe('1.4');

    // The invoice is paid, still booked at 1.45, and its payment row says
    // what the payment converted at and what that cost.
    $invoice->refresh();
    expect($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and(Currency::normalizeRate($invoice->fx_rate))->toBe('1.45');

    Livewire::actingAs($this->owner)
        ->test('pages::invoices.show', ['company' => $this->company, 'invoice' => $invoice])
        ->assertSee('Home equivalent (CAD @ 1.45)')
        ->assertSeeHtml('data-test="invoice-payment-row"')
        ->assertSee('Paid at 1.35')
        ->assertSee('Exchange loss: 100.00 CAD')
        ->assertDontSee('Exchange gain');

    // The payment's own page: rate, home value and the loss as booked.
    Livewire::actingAs($this->owner)
        ->test('pages::receipts.show', ['company' => $this->company, 'receipt' => $receipt])
        ->assertSeeHtml('data-test="receipt-exchange"')
        ->assertSee('1 USD = 1.35 CAD')
        ->assertSee('1,350.00 CAD')
        ->assertSee('Exchange loss')
        ->assertSee('100.00 CAD')
        ->assertDontSee('Exchange gain');
});

it('refreshes a prefilled receipt rate when the date changes and keeps a typed one', function () {
    paymentRateForeignInvoice($this->customer, 100_000, '1.45');

    $form = ($this->receiptForm)()
        ->set('receipt_date', '2026-04-01')
        ->call('selectContact', $this->customer->id)
        ->assertSet('fx_rate', '1.4')
        // A prefilled rate follows the date.
        ->set('receipt_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42')
        ->assertSet('fxRateFollowsFile', true)
        ->assertSee('The rate on file for this date is 1.42, fetched automatically (dated 2026-04-10).')
        // A typed one stays, and the rate on file is offered instead.
        ->set('fx_rate', '1.35')
        ->set('receipt_date', '2026-04-01')
        ->assertSet('fx_rate', '1.35')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->assertDontSeeHtml('data-test="fx-use-on-file"')
        // Having taken the rate on file, the field follows the date again.
        ->set('receipt_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42');

    // A date with nothing on file: the field goes blank and asks for a rate.
    $form->set('receipt_date', '2020-01-01')
        ->assertSet('fx_rate', '')
        ->assertSet('fxRateOnFile', null)
        ->assertSee('No rate on file for this date. Enter one.')
        ->set('amount', '1000.00')
        ->set('deposit_to_account_id', $this->bank->id)
        ->call('save')
        ->assertHasErrors(['fx_rate' => 'required']);

    expect(CustomerReceipt::query()->count())->toBe(0);
});

it('says when the rate on file was entered by hand in Settings', function () {
    app(ExchangeRateService::class)->setManualRate($this->company, 'USD', '1.38', CarbonImmutable::parse('2026-03-20'));
    paymentRateForeignInvoice($this->customer, 100_000, '1.45');

    // The organization's manual rate comes before the fetched one.
    ($this->receiptForm)()
        ->set('receipt_date', '2026-04-01')
        ->call('selectContact', $this->customer->id)
        ->assertSet('fx_rate', '1.38')
        ->assertSee('The rate on file for this date is 1.38, entered by hand in Settings (dated 2026-03-20).');
});

it('refuses a receipt rate that is not a positive rate with at most 8 decimals', function (string $rate) {
    paymentRateForeignInvoice($this->customer, 100_000, '1.45');

    ($this->receiptForm)()
        ->set('receipt_date', '2026-04-01')
        ->call('selectContact', $this->customer->id)
        ->set('amount', '1000.00')
        ->set('deposit_to_account_id', $this->bank->id)
        ->set('fx_rate', $rate)
        ->call('save')
        ->assertHasErrors('fx_rate')
        ->assertSee('Enter an exchange rate above zero, with at most 8 decimal places.');

    expect(CustomerReceipt::query()->count())->toBe(0);
})->with(['0', '-1.35', '1.123456789', 'abc']);

it('loads a posted receipt\'s own rate on edit, and reposts when it changes', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');
    $receipt = ($this->postedReceipt)($invoice, '1.35');
    $entryId = $receipt->journal_entry_id;

    ($this->receiptForm)($receipt)
        // Its own rate, not the 1.40 on file, which is offered beside it.
        ->assertSet('fx_rate', '1.35')
        ->assertSet('fxRateFollowsFile', false)
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->assertSeeHtml('data-test="fx-use-on-file"')
        // A new date does not quietly move a saved rate.
        ->set('receipt_date', '2026-04-10')
        ->assertSet('fx_rate', '1.35')
        ->assertSee('The rate on file for this date is 1.42, fetched automatically (dated 2026-04-10).')
        // The bank statement says 1.50: a gain where there was a loss.
        ->set('fx_rate', '1.5')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('receipts.show', ['company' => $this->company->slug, 'receipt' => $receipt->id]));

    $receipt->refresh();
    $lines = $receipt->journalEntry->lines;

    expect($receipt->journal_entry_id)->toBe($entryId)
        ->and($receipt->receipt_date->toDateString())->toBe('2026-04-10')
        ->and(Currency::normalizeRate($receipt->fx_rate))->toBe('1.5')
        ->and($receipt->home_amount_cents)->toBe(150_000)
        ->and($lines->firstWhere('account_id', $this->bank->id)->debit_cents)->toBe(150_000)
        ->and($lines->firstWhere('account_id', $this->usd->ar_account_id)->credit_cents)->toBe(145_000)
        ->and($lines->firstWhere('account_id', $this->exchangeAccountId)->memo)->toBe('Realized exchange gain')
        ->and(RealizedExchange::bookedCents($lines, $this->exchangeAccountId))->toBe(5_000)
        ->and($this->bank->fresh()->balance_cents)->toBe(150_000)
        ->and(Currency::normalizeRate($invoice->fresh()->fx_rate))->toBe('1.45')
        ->and(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0);

    Livewire::actingAs($this->owner)
        ->test('pages::invoices.show', ['company' => $this->company, 'invoice' => $invoice->fresh()])
        ->assertSee('Paid at 1.5')
        ->assertSee('Exchange gain: 50.00 CAD')
        ->assertDontSee('Exchange loss');

    Livewire::actingAs($this->owner)
        ->test('pages::receipts.show', ['company' => $this->company, 'receipt' => $receipt])
        ->assertSee('1 USD = 1.5 CAD')
        ->assertSee('1,500.00 CAD')
        ->assertSee('Exchange gain')
        ->assertSee('50.00 CAD')
        ->assertDontSee('Exchange loss');
});

it('takes the rate on file on an edit only when asked to', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');
    $receipt = ($this->postedReceipt)($invoice, '1.35');

    ($this->receiptForm)($receipt)
        ->assertSet('fx_rate', '1.35')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.4')
        ->call('save')
        ->assertHasNoErrors();

    $receipt->refresh();

    expect(Currency::normalizeRate($receipt->fx_rate))->toBe('1.4')
        ->and($receipt->home_amount_cents)->toBe(140_000)
        ->and(RealizedExchange::bookedCents($receipt->journalEntry->lines, $this->exchangeAccountId))->toBe(-5_000);
});

it('brings the new date\'s rate to a posted payment saved at the rate on file for its date', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');
    // Posted with no rate of its own: it locked the 1.40 on file.
    $receipt = ($this->postedReceipt)($invoice);

    expect(Currency::normalizeRate($receipt->fx_rate))->toBe('1.4');

    ($this->receiptForm)($receipt)
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->set('receipt_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42')
        // Still the user's to change.
        ->set('fx_rate', '1.41')
        ->set('receipt_date', '2026-04-01')
        ->assertSet('fx_rate', '1.41')
        ->call('save')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($receipt->fresh()->fx_rate))->toBe('1.41')
        ->and($receipt->fresh()->home_amount_cents)->toBe(141_000);
});

it('fills in the rate on file for a draft receipt that has no rate of its own yet', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');

    // Saved through the API without a rate and never posted.
    $draft = app(SaveReceipt::class)->handle([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->bank->id,
        'amount_cents' => 100_000,
        'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => 100_000]],
    ]);

    expect($draft->fx_rate)->toBeNull();

    ($this->receiptForm)($draft)
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->set('receipt_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42')
        ->call('save')
        ->assertHasNoErrors();

    expect(Currency::normalizeRate($draft->fresh()->fx_rate))->toBe('1.42')
        ->and($draft->fresh()->home_amount_cents)->toBe(142_000)
        ->and($draft->fresh()->journal_entry_id)->not->toBeNull();
});

it('keeps the rate on a voided payment\'s page but claims no gain or loss for it', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');
    $receipt = ($this->postedReceipt)($invoice, '1.35');

    app(ReceiptPoster::class)->void($receipt);

    Livewire::actingAs($this->owner)
        ->test('pages::receipts.show', ['company' => $this->company, 'receipt' => $receipt->fresh()])
        ->assertSee('1 USD = 1.35 CAD')
        ->assertSee('1,350.00 CAD')
        ->assertDontSeeHtml('data-test="receipt-exchange-result"')
        ->assertDontSee('Exchange loss');

    // Nor does the invoice list it among its payments any more.
    Livewire::actingAs($this->owner)
        ->test('pages::invoices.show', ['company' => $this->company, 'invoice' => $invoice->fresh()])
        ->assertDontSee('Paid at');
});

it('shows a payment\'s home value as its amount at its rate, whatever an older save left behind', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');
    $receipt = ($this->postedReceipt)($invoice, '1.35');

    // Before this release an edited amount could leave the column stale.
    CustomerReceipt::query()->whereKey($receipt->id)->update(['home_amount_cents' => 99_999]);

    Livewire::actingAs($this->owner)
        ->test('pages::receipts.show', ['company' => $this->company, 'receipt' => $receipt->fresh()])
        ->assertSee('1,350.00 CAD')
        ->assertDontSee('999.99');
});

it('shows the rate field and its notes in French', function () {
    paymentRateForeignInvoice($this->customer, 100_000, '1.45');
    app()->setLocale('fr');

    ($this->receiptForm)()
        ->set('receipt_date', '2026-04-01')
        ->call('selectContact', $this->customer->id)
        ->set('amount', '1000.00')
        ->assertSee('Taux de change')
        ->assertSee('Le taux enregistré pour cette date est 1.4, récupéré automatiquement (daté du 2026-04-01).')
        ->assertSee('1,000.00 USD équivaut à 1,400.00 CAD à ce taux.')
        ->set('fx_rate', '1.35')
        ->assertSee('Utiliser le taux enregistré')
        ->set('fx_rate', '')
        ->set('deposit_to_account_id', $this->bank->id)
        ->call('save')
        ->assertHasErrors(['fx_rate' => 'required'])
        ->assertSee('Saisissez le taux de change.');
});

it('shows no rate field for a home-currency customer and saves as before', function () {
    $customer = Contact::create(['display_name' => 'Local Customer', 'is_customer' => true]);
    $invoice = overpaymentInvoice($customer, 100_000, '2026-03-01');

    ($this->receiptForm)()
        ->set('receipt_date', '2026-04-01')
        ->call('selectContact', $customer->id)
        ->assertSet('fx_rate', '')
        ->assertSet('fxRateOnFile', null)
        ->assertDontSeeHtml('data-test="fx-rate-field"')
        ->assertDontSee('Exchange rate')
        ->set('amount', '1000.00')
        // A browser that sets the hidden field anyway sends no rate.
        ->set('fx_rate', '1.35')
        ->set('deposit_to_account_id', $this->bank->id)
        ->call('save')
        ->assertHasNoErrors();

    $receipt = CustomerReceipt::query()->sole();

    expect($receipt->currency_code)->toBeNull()
        ->and($receipt->fx_rate)->toBeNull()
        ->and($receipt->home_amount_cents)->toBeNull()
        ->and($receipt->journalEntry->lines)->toHaveCount(2)
        ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Paid);

    // Neither its page nor the invoice's mentions a rate.
    Livewire::actingAs($this->owner)
        ->test('pages::receipts.show', ['company' => $this->company, 'receipt' => $receipt])
        ->assertDontSeeHtml('data-test="receipt-exchange"')
        ->assertDontSee('Exchange rate')
        ->assertDontSee('Home value');

    Livewire::actingAs($this->owner)
        ->test('pages::invoices.show', ['company' => $this->company, 'invoice' => $invoice->fresh()])
        ->assertSeeHtml('data-test="invoice-payment-row"')
        ->assertDontSeeHtml('data-test="invoice-payment-rate"')
        ->assertDontSee('Paid at');
});

it('drops a typed rate when the customer changes to another currency', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'EUR');
    ExchangeRate::create([
        'company_id' => null, 'base_code' => 'EUR', 'quote_code' => 'CAD',
        'rate' => '1.60', 'rate_date' => '2026-04-01', 'source' => ExchangeRate::SOURCE_API,
    ]);

    $other = Contact::create(['display_name' => 'Second US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $euro = Contact::create(['display_name' => 'Euro Customer', 'is_customer' => true, 'currency_code' => 'EUR']);
    $local = Contact::create(['display_name' => 'Local Customer', 'is_customer' => true]);

    ($this->receiptForm)()
        ->set('receipt_date', '2026-04-01')
        ->call('selectContact', $this->customer->id)
        ->set('fx_rate', '1.35')
        // Same currency: the bank's rate is still the bank's rate.
        ->call('selectContact', $other->id)
        ->assertSet('fx_rate', '1.35')
        // Another currency: a USD rate means nothing for euros.
        ->call('selectContact', $euro->id)
        ->assertSet('fx_rate', '1.6')
        ->assertSet('fxRateFollowsFile', true)
        ->assertSee('1 EUR = 1.6 CAD')
        // The home currency: no rate at all.
        ->call('selectContact', $local->id)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"')
        ->call('clearContact')
        ->assertSet('fx_rate', '');
});

it('keeps what the server worked out about the rate out of the browser\'s reach', function (string $property, mixed $value) {
    $form = ($this->receiptForm)()
        ->set('receipt_date', '2026-04-01')
        ->call('selectContact', $this->customer->id);

    expect(fn () => $form->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    'whether the rate was prefilled' => ['fxRateFollowsFile', false],
    'the currency the rate is for' => ['fxRateCurrency', 'EUR'],
    'the rate on file' => ['fxRateOnFile', ['rate' => '9', 'source' => 'manual', 'date' => '2026-04-01']],
]);

// ── Pay bills ────────────────────────────────────────────────────────────────

it('takes the bank\'s rate on Pay bills and shows the gain on the bill and the payment', function () {
    $bill = paymentRateForeignBill($this->vendor, 100_000, '1.45'); // 1,000.00 USD booked at 1,450.00 CAD

    $form = ($this->paymentForm)()
        ->set('payment_date', '2026-04-01')
        ->set('contact_id', $this->vendor->id)
        ->assertSet('fx_rate', '1.4')
        ->assertSet('fxRateFollowsFile', true)
        ->assertSeeHtml('data-test="fx-rate"')
        ->assertSee('The rate on file for this date is 1.4, fetched automatically (dated 2026-04-01).')
        ->set('applyTable.0.apply', '1000.00')
        ->assertSee('1,000.00 USD is 1,400.00 CAD at this rate.')
        ->set('fx_rate', '1.35')
        ->assertSee('1,000.00 USD is 1,350.00 CAD at this rate.')
        ->set('paid_from_account_id', $this->bank->id)
        ->call('save')
        ->assertHasNoErrors();

    $payment = BillPayment::query()->sole();
    $form->assertRedirect(route('bill-payments.show', ['company' => $this->company->slug, 'payment' => $payment->id]));

    expect($payment->currency_code)->toBe('USD')
        ->and(Currency::normalizeRate($payment->fx_rate))->toBe('1.35')
        ->and($payment->home_amount_cents)->toBe(135_000);

    // The bank paid out at 1.35, payables cleared at the bill's 1.45: paying
    // fewer home dollars than were booked is a gain.
    $lines = $payment->journalEntry->lines;
    $exchangeLine = $lines->firstWhere('account_id', $this->exchangeAccountId);

    expect($lines->firstWhere('account_id', $this->bank->id)->credit_cents)->toBe(135_000)
        ->and($lines->firstWhere('account_id', $this->usd->ap_account_id)->debit_cents)->toBe(145_000)
        ->and($exchangeLine->credit_cents)->toBe(10_000)
        ->and($exchangeLine->memo)->toBe('Realized exchange gain')
        ->and(RealizedExchange::bookedCents($lines, $this->exchangeAccountId))->toBe(10_000)
        ->and(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0)
        ->and(ExchangeRate::query()->count())->toBe(2);

    $bill->refresh();
    expect($bill->status)->toBe(BillStatus::Paid)
        ->and(Currency::normalizeRate($bill->fx_rate))->toBe('1.45');

    Livewire::actingAs($this->owner)
        ->test('pages::bills.show', ['company' => $this->company, 'bill' => $bill])
        ->assertSeeHtml('data-test="bill-payment-applications"')
        ->assertSee('This bill was booked at 1 USD = 1.45 CAD.')
        ->assertSee('Paid at 1.35')
        ->assertSee('Exchange gain: 100.00 CAD')
        ->assertDontSee('Exchange loss');

    Livewire::actingAs($this->owner)
        ->test('pages::bill-payments.show', ['company' => $this->company, 'payment' => $payment])
        ->assertSeeHtml('data-test="payment-exchange"')
        ->assertSee('1 USD = 1.35 CAD')
        ->assertSee('1,350.00 CAD')
        ->assertSee('Exchange gain')
        ->assertSee('100.00 CAD')
        ->assertDontSee('Exchange loss');
});

it('refreshes a prefilled bill payment rate when the date changes and keeps a typed one', function () {
    paymentRateForeignBill($this->vendor, 100_000, '1.45');

    ($this->paymentForm)()
        ->set('payment_date', '2026-04-01')
        ->set('contact_id', $this->vendor->id)
        ->assertSet('fx_rate', '1.4')
        ->set('payment_date', '2026-04-10')
        ->assertSet('fx_rate', '1.42')
        ->set('fx_rate', '1.35')
        ->set('payment_date', '2026-04-01')
        ->assertSet('fx_rate', '1.35')
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->call('useExchangeRateOnFile')
        ->assertSet('fx_rate', '1.4')
        // Nothing on file: the field goes blank and a rate is required.
        ->set('payment_date', '2020-01-01')
        ->assertSet('fx_rate', '')
        ->assertSee('No rate on file for this date. Enter one.')
        ->set('applyTable.0.apply', '1000.00')
        ->set('paid_from_account_id', $this->bank->id)
        ->call('save')
        ->assertHasErrors(['fx_rate' => 'required']);

    expect(BillPayment::query()->count())->toBe(0);
});

it('loads a posted bill payment\'s own rate on edit, and reposts when it changes', function () {
    $bill = paymentRateForeignBill($this->vendor, 100_000, '1.45');
    $payment = ($this->postedPayment)($bill, '1.35');
    $entryId = $payment->journal_entry_id;

    ($this->paymentForm)($payment)
        ->assertSet('fx_rate', '1.35')
        ->assertSet('fxRateFollowsFile', false)
        ->assertSeeHtml('data-test="fx-use-on-file"')
        ->set('payment_date', '2026-04-10')
        ->assertSet('fx_rate', '1.35')
        // The bank statement says 1.50: a loss where there was a gain.
        ->set('fx_rate', '1.5')
        ->call('save')
        ->assertHasNoErrors();

    $payment->refresh();
    $lines = $payment->journalEntry->lines;

    expect($payment->journal_entry_id)->toBe($entryId)
        ->and(Currency::normalizeRate($payment->fx_rate))->toBe('1.5')
        ->and($payment->home_amount_cents)->toBe(150_000)
        ->and($lines->firstWhere('account_id', $this->bank->id)->credit_cents)->toBe(150_000)
        ->and($lines->firstWhere('account_id', $this->usd->ap_account_id)->debit_cents)->toBe(145_000)
        ->and($lines->firstWhere('account_id', $this->exchangeAccountId)->memo)->toBe('Realized exchange loss')
        ->and(RealizedExchange::bookedCents($lines, $this->exchangeAccountId))->toBe(-5_000)
        ->and(Currency::normalizeRate($bill->fresh()->fx_rate))->toBe('1.45');

    Livewire::actingAs($this->owner)
        ->test('pages::bills.show', ['company' => $this->company, 'bill' => $bill->fresh()])
        ->assertSee('Paid at 1.5')
        ->assertSee('Exchange loss: 50.00 CAD')
        ->assertDontSee('Exchange gain:');

    Livewire::actingAs($this->owner)
        ->test('pages::bill-payments.show', ['company' => $this->company, 'payment' => $payment])
        ->assertSee('1 USD = 1.5 CAD')
        ->assertSee('1,500.00 CAD')
        ->assertSee('Exchange loss')
        ->assertSee('50.00 CAD');
});

it('shows no rate field for a home-currency vendor and saves as before', function () {
    $vendor = Contact::create(['display_name' => 'Local Vendor', 'is_vendor' => true]);
    $expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();

    $bill = Bill::create([
        'contact_id' => $vendor->id,
        'bill_type' => BillType::Vendor,
        'bill_no' => 'BILL-LOCAL',
        'bill_date' => '2026-03-01',
        'due_date' => '2026-03-01',
    ]);
    $bill->lines()->create([
        'account_id' => $expense->id,
        'description' => 'Local service',
        'quantity' => '1',
        'unit_price_cents' => 100_000,
        'line_subtotal_cents' => 100_000,
        'line_tax_cents' => 0,
        'line_total_cents' => 100_000,
        'line_order' => 0,
    ]);
    app(BillPoster::class)->post($bill);

    ($this->paymentForm)()
        ->set('payment_date', '2026-04-01')
        ->set('contact_id', $vendor->id)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"')
        ->assertDontSee('Exchange rate')
        ->set('applyTable.0.apply', '1000.00')
        // A browser that sets the hidden field anyway sends no rate.
        ->set('fx_rate', '1.35')
        ->set('paid_from_account_id', $this->bank->id)
        ->call('save')
        ->assertHasNoErrors();

    $payment = BillPayment::query()->sole();

    expect($payment->currency_code)->toBeNull()
        ->and($payment->fx_rate)->toBeNull()
        ->and($payment->home_amount_cents)->toBeNull()
        ->and($payment->journalEntry->lines)->toHaveCount(2)
        ->and($bill->fresh()->status)->toBe(BillStatus::Paid);

    Livewire::actingAs($this->owner)
        ->test('pages::bill-payments.show', ['company' => $this->company, 'payment' => $payment])
        ->assertDontSeeHtml('data-test="payment-exchange"')
        ->assertDontSee('Exchange rate')
        ->assertDontSee('Home value');

    Livewire::actingAs($this->owner)
        ->test('pages::bills.show', ['company' => $this->company, 'bill' => $bill->fresh()])
        ->assertSeeHtml('data-test="bill-payment-application-row"')
        ->assertDontSeeHtml('data-test="bill-payment-rate"')
        ->assertDontSeeHtml('data-test="bill-booked-rate"')
        ->assertDontSee('Paid at');
});

it('clears the bill payment rate when the payee is cleared or the role changes', function () {
    paymentRateForeignBill($this->vendor, 100_000, '1.45');

    ($this->paymentForm)()
        ->set('payment_date', '2026-04-01')
        ->set('contact_id', $this->vendor->id)
        ->set('fx_rate', '1.35')
        ->set('contactRole', 'employee')
        ->assertSet('contact_id', null)
        ->assertSet('fx_rate', '')
        ->assertDontSeeHtml('data-test="fx-rate-field"');
});

// ── Both forms: a date still being typed ─────────────────────────────────────

it('asks the rate provider nothing while the year of a payment date is being typed', function () {
    // A provider with nothing that far back refuses, as the live one does.
    $provider = new class implements ExchangeRateProvider
    {
        /** @var list<string> the dates it was asked about */
        public array $asked = [];

        public function rates(string $base, array $quotes, ?CarbonImmutable $date = null): array
        {
            $this->asked[] = (string) $date?->toDateString();

            throw new RuntimeException('No rates for that date.');
        }
    };
    app()->instance(ExchangeRateProvider::class, $provider);
    Exceptions::fake();

    paymentRateForeignInvoice($this->customer, 100_000, '1.45');
    paymentRateForeignBill($this->vendor, 100_000, '1.45');

    $forms = [
        'receipt_date' => ($this->receiptForm)()->set('receipt_date', '2026-04-01')->call('selectContact', $this->customer->id),
        'payment_date' => ($this->paymentForm)()->set('payment_date', '2026-04-01')->set('contact_id', $this->vendor->id),
    ];

    // The date box reports every keystroke of a year as a date of its own:
    // retyping 2026 sends 0002, 0020 and 0202 on the way.
    foreach ($forms as $dateField => $form) {
        $form->assertSet('fx_rate', '1.4')
            ->set($dateField, '0002-04-01')
            ->assertSet('fxRateOnFile', null)
            ->assertSee('No rate on file for this date. Enter one.')
            ->set($dateField, '0020-04-01')
            ->set($dateField, '0202-04-01')
            // The whole date is back, and so is the rate on file for it.
            ->set($dateField, '2026-04-01')
            ->assertSet('fx_rate', '1.4')
            ->assertSet('fxRateFollowsFile', true);
    }

    expect($provider->asked)->toBe([]);
    Exceptions::assertNothingReported();

    // A whole date with nothing on file is still looked up, and a provider
    // that fails leaves the field for the user to fill.
    foreach ($forms as $dateField => $form) {
        $form->set($dateField, '2020-01-01')
            ->assertSet('fx_rate', '')
            ->assertSee('No rate on file for this date. Enter one.');
    }

    expect($provider->asked)->toBe(['2020-01-01', '2020-01-01']);
    Exceptions::assertReportedCount(2);
});

// ── Settings → Currencies ────────────────────────────────────────────────────

it('explains when a manual rate applies and removes one of the organization\'s own', function () {
    $manual = app(ExchangeRateService::class)->setManualRate($this->company, 'USD', '1.35', CarbonImmutable::parse('2026-04-01'));

    $page = Livewire::actingAs($this->owner)
        ->test('pages::settings.currencies', ['company' => $this->company])
        ->assertSee('A manual rate applies from its date until you enter a newer one, and only to transactions entered after you save it.')
        ->assertSee('To use another rate for one transaction, such as your bank’s, type it in that transaction’s Exchange rate box instead.');

    // Remove is offered on the manual row only, not on the two fetched ones.
    expect(substr_count($page->html(), 'data-test="remove-rate-button"'))->toBe(1);

    $page->call('deleteRate', $manual->id)
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-test="remove-rate-button"');

    expect(ExchangeRate::query()->whereKey($manual->id)->exists())->toBeFalse()
        ->and(ExchangeRate::query()->count())->toBe(2);

    // With the manual rate gone, the fetched one is the rate on file again.
    expect(app(ExchangeRateService::class)->quoteFor($this->company, 'USD', CarbonImmutable::parse('2026-04-01'))->normalizedRate())->toBe('1.4');
});

it('keeps an old manual rate listed, so the rate still in force can be removed', function () {
    // Entered months ago and still the rate in use: manual comes before fetched.
    $manual = app(ExchangeRateService::class)->setManualRate($this->company, 'USD', '1.35', CarbonImmutable::parse('2026-01-15'));

    // Thirty newer fetched rates would push it off a list of the latest 25.
    foreach (range(1, 30) as $day) {
        ExchangeRate::create([
            'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
            'rate' => '1.41', 'rate_date' => CarbonImmutable::parse('2026-05-01')->addDays($day)->toDateString(),
            'source' => ExchangeRate::SOURCE_API,
        ]);
    }

    expect(app(ExchangeRateService::class)->quoteFor($this->company, 'USD', CarbonImmutable::parse('2026-06-15'))->isManual())->toBeTrue();

    $page = Livewire::actingAs($this->owner)
        ->test('pages::settings.currencies', ['company' => $this->company])
        ->assertSee('2026-01-15');

    expect(substr_count($page->html(), 'data-test="remove-rate-button"'))->toBe(1);

    $page->call('deleteRate', $manual->id)->assertDontSee('2026-01-15');

    expect(app(ExchangeRateService::class)->quoteFor($this->company, 'USD', CarbonImmutable::parse('2026-06-15'))->isManual())->toBeFalse();
});

it('never removes a fetched rate or another organization\'s rate', function () {
    $other = Company::factory()->create(['currency_code' => 'CAD']);
    $theirs = app(ExchangeRateService::class)->setManualRate($other, 'USD', '1.31', CarbonImmutable::parse('2026-04-01'));

    // A row of this organization that isn't a manual rate stays too.
    $opening = ExchangeRate::create([
        'company_id' => $this->company->id, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate' => '1.33', 'rate_date' => '2026-01-01', 'source' => ExchangeRate::SOURCE_OPENING,
    ]);

    foreach ([$this->fetched, $theirs, $opening] as $rate) {
        Livewire::actingAs($this->owner)
            ->test('pages::settings.currencies', ['company' => $this->company])
            ->call('deleteRate', $rate->id)
            ->assertNotFound();
    }

    expect(ExchangeRate::query()->count())->toBe(4)
        ->and(Livewire::actingAs($this->owner)->test('pages::settings.currencies', ['company' => $this->company])->html())
        ->not->toContain('data-test="remove-rate-button"');
});

it('refuses to remove a manual rate for a member who can only view settings', function () {
    $manual = app(ExchangeRateService::class)->setManualRate($this->company, 'USD', '1.35', CarbonImmutable::parse('2026-04-01'));
    $viewer = grantedMember($this->company, [Activity::Preferences->value => Grant::partial(PermissionAction::View)]);

    Livewire::actingAs($viewer)
        ->test('pages::settings.currencies', ['company' => $this->company])
        ->assertDontSeeHtml('data-test="remove-rate-button"')
        ->call('deleteRate', $manual->id)
        ->assertForbidden();

    expect(ExchangeRate::query()->whereKey($manual->id)->exists())->toBeTrue();
});
