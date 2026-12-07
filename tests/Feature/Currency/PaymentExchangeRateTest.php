<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Enums\BillStatus;
use App\Enums\InvoiceStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\ExchangeRateQuote;
use App\Services\Currency\ExchangeRateService;
use App\Services\Currency\MissingExchangeRateException;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\ReceiptPoster;
use App\Support\Accounting\PaymentExchangeRate;
use App\Support\Accounting\RealizedExchange;
use App\Support\Currency;
use Carbon\CarbonImmutable;

/*
 * A customer payment or a bill payment in a foreign currency converts at its
 * own rate: the one typed on it, or else the rate on file for its date, locked
 * the first time it posts. The invoice or bill keeps the rate it was booked
 * at, and the difference is the realized exchange gain or loss.
 *
 * The case these start from: an invoice booked at 1.45, a fetched rate of
 * 1.40 on file for the payment date, and a bank that actually used 1.35.
 */

beforeEach(function () {
    // No test here may reach the real rate provider.
    $this->provider = new NullExchangeRateProvider;
    app()->instance(ExchangeRateProvider::class, $this->provider);

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);

    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();

    $this->usd = $this->company->currencies()->where('currency_code', 'USD')->first();
    $this->exchangeAccountId = (int) $this->company->exchange_gain_loss_account_id;
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();

    $this->customer = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $this->vendor = Contact::create(['display_name' => 'US Vendor', 'is_vendor' => true, 'currency_code' => 'USD']);

    // The rate on file for the payment date: fetched, not typed by anyone.
    $this->fetched = ExchangeRate::create([
        'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate' => '1.40', 'rate_date' => '2026-04-01', 'source' => ExchangeRate::SOURCE_API,
    ]);

    // What SaveReceipt takes for a payment of $cents applied in full to $invoice.
    $this->receiptData = fn (Invoice $invoice, int $cents = 100_000, array $overrides = []): array => array_merge([
        'contact_id' => $invoice->contact_id,
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->bank->id,
        'amount_cents' => $cents,
        'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => $cents]],
    ], $overrides);

    // What SaveBillPayment takes for a payment of $cents applied in full to $bill.
    $this->paymentData = fn (Bill $bill, int $cents = 100_000, array $overrides = []): array => array_merge([
        'contact_id' => $bill->contact_id,
        'payment_date' => '2026-04-01',
        'paid_from_account_id' => $this->bank->id,
        'amount_cents' => $cents,
        'applications' => [['bill_id' => $bill->id, 'amount_cents' => $cents]],
    ], $overrides);

    // Every stored rate, to prove a payment's own rate leaves them alone.
    $this->storedRates = fn (): array => ExchangeRate::query()->orderBy('id')->get()
        ->map(fn (ExchangeRate $rate) => $rate->getAttributes())
        ->all();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

// ── Customer payments ────────────────────────────────────────────────────────

it('posts a customer payment at the rate typed on it, leaving the invoice and the rates on file alone', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45'); // 1,000.00 USD booked at 1,450.00 CAD
    $ratesBefore = ($this->storedRates)();

    $receipt = app(SaveReceipt::class)->handle(($this->receiptData)($invoice, 100_000, ['fx_rate' => '1.35']));

    // Saved on the receipt before anything posts, with the home value it gives.
    expect(Currency::normalizeRate($receipt->fx_rate))->toBe('1.35')
        ->and($receipt->home_amount_cents)->toBe(135_000)
        ->and($receipt->currency_code)->toBe('USD');

    $entry = app(ReceiptPoster::class)->post($receipt);
    $receipt->refresh();

    expect($entry->isBalanced())->toBeTrue();

    // The bank received the amount at the bank's own rate.
    $bankLine = $entry->lines->firstWhere('account_id', $this->bank->id);
    expect($bankLine->debit_cents)->toBe(135_000)
        ->and($bankLine->credit_cents)->toBe(0);

    // Receivables are cleared at the invoice's rate, in both currencies.
    $arLine = $entry->lines->firstWhere('account_id', $this->usd->ar_account_id);
    expect($arLine->credit_cents)->toBe(145_000)
        ->and($arLine->foreign_credit_cents)->toBe(100_000)
        ->and(Currency::normalizeRate($arLine->fx_rate))->toBe('1.45');

    $arControl = Account::withoutGlobalScopes()->find($this->usd->ar_account_id);
    expect($arControl->balance_cents)->toBe(0)
        ->and($arControl->foreignBalanceCents())->toBe(0);

    // 1,450.00 booked, 1,350.00 received: a 100.00 CAD loss.
    $exchangeLine = $entry->lines->firstWhere('account_id', $this->exchangeAccountId);
    expect($exchangeLine->debit_cents)->toBe(10_000)
        ->and($exchangeLine->credit_cents)->toBe(0)
        ->and($exchangeLine->memo)->toBe('Realized exchange loss')
        ->and(RealizedExchange::bookedCents($entry->lines, $this->exchangeAccountId))->toBe(-10_000);

    // The receipt keeps its own rate, not the 1.40 on file.
    expect(Currency::normalizeRate($receipt->fx_rate))->toBe('1.35')
        ->and($receipt->home_amount_cents)->toBe(135_000);

    // The invoice is paid and still booked at 1.45.
    $invoice->refresh();
    expect(Currency::normalizeRate($invoice->fx_rate))->toBe('1.45')
        ->and($invoice->home_total_cents)->toBe(145_000)
        ->and($invoice->status)->toBe(InvoiceStatus::Paid);

    // No rate was added to Settings, and the fetched one is as it was.
    expect(($this->storedRates)())->toBe($ratesBefore)
        ->and(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0);
});

it('locks the rate on file at first post when a customer payment carries none', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');

    $receipt = app(SaveReceipt::class)->handle(($this->receiptData)($invoice));

    expect($receipt->fx_rate)->toBeNull()
        ->and($receipt->home_amount_cents)->toBeNull();

    $entry = app(ReceiptPoster::class)->post($receipt);
    $receipt->refresh();

    expect(Currency::normalizeRate($receipt->fx_rate))->toBe('1.4')
        ->and($receipt->home_amount_cents)->toBe(140_000)
        ->and($entry->lines->firstWhere('account_id', $this->bank->id)->debit_cents)->toBe(140_000)
        ->and(RealizedExchange::bookedCents($entry->lines, $this->exchangeAccountId))->toBe(-5_000);
});

it('prefers the organization\'s manual rate to the fetched one when a customer payment carries none', function () {
    app(ExchangeRateService::class)->setManualRate($this->company, 'USD', '1.38', CarbonImmutable::parse('2026-04-01'));
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');

    $receipt = app(SaveReceipt::class)->handle(($this->receiptData)($invoice));
    app(ReceiptPoster::class)->post($receipt);

    expect(Currency::normalizeRate($receipt->refresh()->fx_rate))->toBe('1.38')
        ->and($receipt->home_amount_cents)->toBe(138_000);
});

it('re-works the deposit and the gain or loss when a posted customer payment gets a new rate', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');

    $receipt = app(SaveReceipt::class)->handle(($this->receiptData)($invoice));
    $entry = app(ReceiptPoster::class)->post($receipt);

    expect($this->bank->fresh()->balance_cents)->toBe(140_000);

    // The bank statement says 1.50: a gain where there was a loss.
    $ratesBefore = ($this->storedRates)();
    $receipt = app(SaveReceipt::class)->handle(($this->receiptData)($invoice, 100_000, ['fx_rate' => '1.5']), $receipt->fresh());

    expect(Currency::normalizeRate($receipt->fx_rate))->toBe('1.5')
        ->and($receipt->home_amount_cents)->toBe(150_000);

    $reposted = app(ReceiptPoster::class)->repost($receipt);

    expect($reposted->id)->toBe($entry->id)
        ->and($reposted->isBalanced())->toBeTrue();

    $lines = $reposted->lines()->get();
    $exchangeLine = $lines->firstWhere('account_id', $this->exchangeAccountId);

    expect($lines->firstWhere('account_id', $this->bank->id)->debit_cents)->toBe(150_000)
        ->and($lines->firstWhere('account_id', $this->usd->ar_account_id)->credit_cents)->toBe(145_000)
        ->and($exchangeLine->credit_cents)->toBe(5_000)
        ->and($exchangeLine->debit_cents)->toBe(0)
        ->and($exchangeLine->memo)->toBe('Realized exchange gain')
        ->and(RealizedExchange::bookedCents($lines, $this->exchangeAccountId))->toBe(5_000);

    // The ledger follows: bank, receivables and the exchange account.
    $arControl = Account::withoutGlobalScopes()->find($this->usd->ar_account_id);
    expect($this->bank->fresh()->balance_cents)->toBe(150_000)
        ->and($arControl->balance_cents)->toBe(0)
        ->and($arControl->foreignBalanceCents())->toBe(0)
        ->and(Currency::normalizeRate($receipt->fresh()->fx_rate))->toBe('1.5')
        ->and($receipt->fresh()->home_amount_cents)->toBe(150_000)
        ->and(Currency::normalizeRate($invoice->fresh()->fx_rate))->toBe('1.45')
        ->and(($this->storedRates)())->toBe($ratesBefore);
});

it('keeps a customer payment\'s rate through an edit that sends none, and keeps the home value in step', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');

    $receipt = app(SaveReceipt::class)->handle(($this->receiptData)($invoice, 100_000, ['fx_rate' => '1.35']));
    app(ReceiptPoster::class)->post($receipt);

    // A later date has another rate on file; the payment's own rate stays.
    ExchangeRate::create([
        'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate' => '1.60', 'rate_date' => '2026-04-10', 'source' => ExchangeRate::SOURCE_API,
    ]);

    // Only 600.00 USD arrived, on another day. No rate is sent.
    $receipt = app(SaveReceipt::class)->handle(
        ($this->receiptData)($invoice, 60_000, ['receipt_date' => '2026-04-10']),
        $receipt->fresh(),
    );

    expect(Currency::normalizeRate($receipt->fx_rate))->toBe('1.35')
        ->and($receipt->home_amount_cents)->toBe(81_000);

    $entry = app(ReceiptPoster::class)->repost($receipt);
    $lines = $entry->lines()->get();

    expect($lines->firstWhere('account_id', $this->bank->id)->debit_cents)->toBe(81_000)
        ->and($lines->firstWhere('account_id', $this->usd->ar_account_id)->credit_cents)->toBe(87_000)
        ->and(RealizedExchange::bookedCents($lines, $this->exchangeAccountId))->toBe(-6_000)
        ->and(Currency::normalizeRate($receipt->fresh()->fx_rate))->toBe('1.35')
        ->and($receipt->fresh()->home_amount_cents)->toBe(81_000);
});

it('brings a customer payment\'s stale home value back in step when it posts', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');

    // A receipt that reaches the poster with a rate but no home value…
    $receipt = CustomerReceipt::create([
        'contact_id' => $this->customer->id,
        'receipt_no' => 'REC-STALE',
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->bank->id,
        'amount_cents' => 100_000,
        'currency_code' => 'USD',
        'fx_rate' => '1.35',
    ]);
    $receipt->applications()->create(['invoice_id' => $invoice->id, 'amount_cents' => 100_000]);

    app(ReceiptPoster::class)->post($receipt);

    expect($receipt->fresh()->home_amount_cents)->toBe(135_000);

    // …and one whose amount changed behind the Action's back.
    $receipt->forceFill(['amount_cents' => 120_000])->save();

    expect($receipt->fresh()->home_amount_cents)->toBe(135_000);

    app(ReceiptPoster::class)->repost($receipt->fresh());

    expect($receipt->fresh()->home_amount_cents)->toBe(162_000)
        ->and(Currency::normalizeRate($receipt->fresh()->fx_rate))->toBe('1.35');
});

it('refuses an exchange rate on a home-currency customer payment', function () {
    $customer = Contact::create(['display_name' => 'Local Customer', 'is_customer' => true]);
    $invoice = overpaymentInvoice($customer, 100_000, '2026-03-01');

    expect(fn () => app(SaveReceipt::class)->handle(($this->receiptData)($invoice, 100_000, ['fx_rate' => '1.35'])))
        ->toThrow(PostingValidationException::class, 'This payment is in the home currency, so it takes no exchange rate.');

    expect(CustomerReceipt::query()->count())->toBe(0);

    // Without a rate it saves and posts as it always has.
    $receipt = app(SaveReceipt::class)->handle(($this->receiptData)($invoice));
    $entry = app(ReceiptPoster::class)->post($receipt);

    expect($receipt->fresh()->currency_code)->toBeNull()
        ->and($receipt->fresh()->fx_rate)->toBeNull()
        ->and($receipt->fresh()->home_amount_cents)->toBeNull()
        ->and($entry->lines)->toHaveCount(2)
        ->and(RealizedExchange::bookedCents($entry->lines, $this->exchangeAccountId))->toBe(0);
});

it('refuses a customer payment rate that is not a positive rate with at most 8 decimals', function (mixed $rate) {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');

    expect(fn () => app(SaveReceipt::class)->handle(($this->receiptData)($invoice, 100_000, ['fx_rate' => $rate])))
        ->toThrow(PostingValidationException::class, 'Enter an exchange rate above zero, with at most 8 decimal places.');

    expect(CustomerReceipt::query()->count())->toBe(0);
})->with([
    'zero' => ['0'],
    'zero as a number' => [0],
    'negative' => ['-1.35'],
    'nine decimals' => ['1.123456789'],
    'not a number' => ['abc'],
    'an exponent' => ['1e2'],
]);

it('leaves a customer payment\'s saved rate alone when an edit sends a bad one', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');
    $receipt = app(SaveReceipt::class)->handle(($this->receiptData)($invoice, 100_000, ['fx_rate' => '1.35']));

    expect(fn () => app(SaveReceipt::class)->handle(($this->receiptData)($invoice, 50_000, ['fx_rate' => '0']), $receipt->fresh()))
        ->toThrow(PostingValidationException::class);

    expect(Currency::normalizeRate($receipt->fresh()->fx_rate))->toBe('1.35')
        ->and($receipt->fresh()->amount_cents)->toBe(100_000)
        ->and($receipt->fresh()->home_amount_cents)->toBe(135_000);
});

it('stores a typed rate the way the app writes rates, to 8 decimals', function () {
    $invoice = paymentRateForeignInvoice($this->customer, 100_000, '1.45');

    $receipt = app(SaveReceipt::class)->handle(($this->receiptData)($invoice, 100_000, ['fx_rate' => ' 1.35791357 ']));

    expect(Currency::normalizeRate($receipt->fx_rate))->toBe('1.35791357')
        ->and($receipt->home_amount_cents)->toBe(135_791); // 135,791.357 rounds down

    // A blank rate is no rate: the saved one stays.
    $receipt = app(SaveReceipt::class)->handle(($this->receiptData)($invoice, 100_000, ['fx_rate' => '']), $receipt->fresh());

    expect(Currency::normalizeRate($receipt->fx_rate))->toBe('1.35791357');
});

it('works out the rate columns a payment saves from the rate sent and the one stored', function () {
    // A rate sent: saved with the home value it gives.
    expect(PaymentExchangeRate::columns(true, '1.35', null, 100_000))
        ->toBe(['fx_rate' => '1.35', 'home_amount_cents' => 135_000])
        // A new rate replaces the stored one, however the database hands that back.
        ->and(PaymentExchangeRate::columns(true, 1.5, '1.35000000', 100_000))
        ->toBe(['fx_rate' => '1.5', 'home_amount_cents' => 150_000])
        // The same rate sent again is not rewritten; the home value still follows the amount.
        ->and(PaymentExchangeRate::columns(true, '1.350', '1.35000000', 60_000))
        ->toBe(['home_amount_cents' => 81_000])
        ->and(PaymentExchangeRate::columns(true, '1.35', 1.35, 60_000))
        ->toBe(['home_amount_cents' => 81_000])
        // No rate sent: the stored one stays and the home value follows the amount…
        ->and(PaymentExchangeRate::columns(true, null, '1.35000000', 60_000))
        ->toBe(['home_amount_cents' => 81_000])
        ->and(PaymentExchangeRate::columns(true, '', '1.35000000', 60_000))
        ->toBe(['home_amount_cents' => 81_000])
        // …and with none stored either, the poster is left to lock the rate on file.
        ->and(PaymentExchangeRate::columns(true, null, null, 100_000))->toBe([])
        // A home-currency payment has no rate columns at all.
        ->and(PaymentExchangeRate::columns(false, null, null, 100_000))->toBe([]);

    expect(fn () => PaymentExchangeRate::columns(false, '1.35', null, 100_000))
        ->toThrow(PostingValidationException::class, 'This payment is in the home currency, so it takes no exchange rate.');

    expect(fn () => PaymentExchangeRate::columns(true, '0', '1.35000000', 100_000))
        ->toThrow(PostingValidationException::class, 'Enter an exchange rate above zero, with at most 8 decimal places.');
});

// ── Bill payments: the same, with the gain and the loss the other way round ──

it('posts a bill payment at the rate typed on it, leaving the bill and the rates on file alone', function () {
    $bill = paymentRateForeignBill($this->vendor, 100_000, '1.45'); // 1,000.00 USD booked at 1,450.00 CAD
    $ratesBefore = ($this->storedRates)();

    $payment = app(SaveBillPayment::class)->handle(($this->paymentData)($bill, 100_000, ['fx_rate' => '1.35']));

    expect(Currency::normalizeRate($payment->fx_rate))->toBe('1.35')
        ->and($payment->home_amount_cents)->toBe(135_000)
        ->and($payment->currency_code)->toBe('USD');

    $entry = app(BillPaymentPoster::class)->post($payment);
    $payment->refresh();

    expect($entry->isBalanced())->toBeTrue();

    // The bank paid out the amount at the bank's own rate.
    $bankLine = $entry->lines->firstWhere('account_id', $this->bank->id);
    expect($bankLine->credit_cents)->toBe(135_000)
        ->and($bankLine->debit_cents)->toBe(0);

    // Payables are cleared at the bill's rate, in both currencies.
    $apLine = $entry->lines->firstWhere('account_id', $this->usd->ap_account_id);
    expect($apLine->debit_cents)->toBe(145_000)
        ->and($apLine->foreign_debit_cents)->toBe(100_000)
        ->and(Currency::normalizeRate($apLine->fx_rate))->toBe('1.45');

    $apControl = Account::withoutGlobalScopes()->find($this->usd->ap_account_id);
    expect($apControl->balance_cents)->toBe(0)
        ->and($apControl->foreignBalanceCents())->toBe(0);

    // 1,450.00 owed, 1,350.00 paid: a 100.00 CAD gain.
    $exchangeLine = $entry->lines->firstWhere('account_id', $this->exchangeAccountId);
    expect($exchangeLine->credit_cents)->toBe(10_000)
        ->and($exchangeLine->debit_cents)->toBe(0)
        ->and($exchangeLine->memo)->toBe('Realized exchange gain')
        ->and(RealizedExchange::bookedCents($entry->lines, $this->exchangeAccountId))->toBe(10_000);

    expect(Currency::normalizeRate($payment->fx_rate))->toBe('1.35')
        ->and($payment->home_amount_cents)->toBe(135_000);

    $bill->refresh();
    expect(Currency::normalizeRate($bill->fx_rate))->toBe('1.45')
        ->and($bill->home_total_cents)->toBe(145_000)
        ->and($bill->status)->toBe(BillStatus::Paid);

    expect(($this->storedRates)())->toBe($ratesBefore)
        ->and(ExchangeRate::query()->whereNotNull('company_id')->count())->toBe(0);
});

it('locks the rate on file at first post when a bill payment carries none', function () {
    $bill = paymentRateForeignBill($this->vendor, 100_000, '1.45');

    $payment = app(SaveBillPayment::class)->handle(($this->paymentData)($bill));

    expect($payment->fx_rate)->toBeNull()
        ->and($payment->home_amount_cents)->toBeNull();

    $entry = app(BillPaymentPoster::class)->post($payment);
    $payment->refresh();

    expect(Currency::normalizeRate($payment->fx_rate))->toBe('1.4')
        ->and($payment->home_amount_cents)->toBe(140_000)
        ->and($entry->lines->firstWhere('account_id', $this->bank->id)->credit_cents)->toBe(140_000)
        ->and(RealizedExchange::bookedCents($entry->lines, $this->exchangeAccountId))->toBe(5_000);
});

it('re-works the bank leg and the gain or loss when a posted bill payment gets a new rate', function () {
    $bill = paymentRateForeignBill($this->vendor, 100_000, '1.45');

    $payment = app(SaveBillPayment::class)->handle(($this->paymentData)($bill));
    $entry = app(BillPaymentPoster::class)->post($payment);

    expect($this->bank->fresh()->balance_cents)->toBe(-140_000);

    // The bank statement says 1.50: a loss where there was a gain.
    $ratesBefore = ($this->storedRates)();
    $payment = app(SaveBillPayment::class)->handle(($this->paymentData)($bill, 100_000, ['fx_rate' => '1.5']), $payment->fresh());

    expect(Currency::normalizeRate($payment->fx_rate))->toBe('1.5')
        ->and($payment->home_amount_cents)->toBe(150_000);

    $reposted = app(BillPaymentPoster::class)->repost($payment);

    expect($reposted->id)->toBe($entry->id)
        ->and($reposted->isBalanced())->toBeTrue();

    $lines = $reposted->lines()->get();
    $exchangeLine = $lines->firstWhere('account_id', $this->exchangeAccountId);

    expect($lines->firstWhere('account_id', $this->bank->id)->credit_cents)->toBe(150_000)
        ->and($lines->firstWhere('account_id', $this->usd->ap_account_id)->debit_cents)->toBe(145_000)
        ->and($exchangeLine->debit_cents)->toBe(5_000)
        ->and($exchangeLine->credit_cents)->toBe(0)
        ->and($exchangeLine->memo)->toBe('Realized exchange loss')
        ->and(RealizedExchange::bookedCents($lines, $this->exchangeAccountId))->toBe(-5_000);

    $apControl = Account::withoutGlobalScopes()->find($this->usd->ap_account_id);
    expect($this->bank->fresh()->balance_cents)->toBe(-150_000)
        ->and($apControl->balance_cents)->toBe(0)
        ->and($apControl->foreignBalanceCents())->toBe(0)
        ->and(Currency::normalizeRate($payment->fresh()->fx_rate))->toBe('1.5')
        ->and($payment->fresh()->home_amount_cents)->toBe(150_000)
        ->and(Currency::normalizeRate($bill->fresh()->fx_rate))->toBe('1.45')
        ->and(($this->storedRates)())->toBe($ratesBefore);
});

it('keeps a bill payment\'s rate through an edit that sends none, and keeps the home value in step', function () {
    $bill = paymentRateForeignBill($this->vendor, 100_000, '1.45');

    $payment = app(SaveBillPayment::class)->handle(($this->paymentData)($bill, 100_000, ['fx_rate' => '1.35']));
    app(BillPaymentPoster::class)->post($payment);

    ExchangeRate::create([
        'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate' => '1.60', 'rate_date' => '2026-04-10', 'source' => ExchangeRate::SOURCE_API,
    ]);

    $payment = app(SaveBillPayment::class)->handle(
        ($this->paymentData)($bill, 60_000, ['payment_date' => '2026-04-10']),
        $payment->fresh(),
    );

    expect(Currency::normalizeRate($payment->fx_rate))->toBe('1.35')
        ->and($payment->home_amount_cents)->toBe(81_000);

    $entry = app(BillPaymentPoster::class)->repost($payment);
    $lines = $entry->lines()->get();

    expect($lines->firstWhere('account_id', $this->bank->id)->credit_cents)->toBe(81_000)
        ->and($lines->firstWhere('account_id', $this->usd->ap_account_id)->debit_cents)->toBe(87_000)
        ->and(RealizedExchange::bookedCents($lines, $this->exchangeAccountId))->toBe(6_000)
        ->and($payment->fresh()->home_amount_cents)->toBe(81_000);
});

it('brings a bill payment\'s stale home value back in step when it posts', function () {
    $bill = paymentRateForeignBill($this->vendor, 100_000, '1.45');

    $payment = app(SaveBillPayment::class)->handle(($this->paymentData)($bill, 100_000, ['fx_rate' => '1.35']));
    app(BillPaymentPoster::class)->post($payment);

    // The amount changes behind the Action's back.
    $payment->forceFill(['amount_cents' => 120_000])->save();

    expect($payment->fresh()->home_amount_cents)->toBe(135_000);

    app(BillPaymentPoster::class)->repost($payment->fresh());

    expect($payment->fresh()->home_amount_cents)->toBe(162_000)
        ->and(Currency::normalizeRate($payment->fresh()->fx_rate))->toBe('1.35');
});

it('refuses an exchange rate on a home-currency bill payment', function () {
    $vendor = Contact::create(['display_name' => 'Local Vendor', 'is_vendor' => true]);

    $data = [
        'contact_id' => $vendor->id,
        'payment_date' => '2026-04-01',
        'paid_from_account_id' => $this->bank->id,
        'amount_cents' => 100_000,
        'applications' => [],
    ];

    expect(fn () => app(SaveBillPayment::class)->handle($data + ['fx_rate' => '1.35']))
        ->toThrow(PostingValidationException::class, 'This payment is in the home currency, so it takes no exchange rate.');

    expect(BillPayment::query()->count())->toBe(0);

    $payment = app(SaveBillPayment::class)->handle($data);
    $entry = app(BillPaymentPoster::class)->post($payment);

    expect($payment->fresh()->currency_code)->toBeNull()
        ->and($payment->fresh()->fx_rate)->toBeNull()
        ->and($payment->fresh()->home_amount_cents)->toBeNull()
        ->and($entry->lines)->toHaveCount(2);
});

it('refuses a bill payment rate that is not a positive rate with at most 8 decimals', function (mixed $rate) {
    $bill = paymentRateForeignBill($this->vendor, 100_000, '1.45');

    expect(fn () => app(SaveBillPayment::class)->handle(($this->paymentData)($bill, 100_000, ['fx_rate' => $rate])))
        ->toThrow(PostingValidationException::class, 'Enter an exchange rate above zero, with at most 8 decimal places.');

    expect(BillPayment::query()->count())->toBe(0);
})->with([
    'zero' => ['0'],
    'negative' => ['-1.35'],
    'nine decimals' => ['1.123456789'],
    'not a number' => ['abc'],
]);

// ── The rate on file, with where it came from ───────────────────────────────

it('quotes the manual rate before a fetched one for the same date, with its source and date', function () {
    $service = app(ExchangeRateService::class);
    $service->setManualRate($this->company, 'USD', '1.35', CarbonImmutable::parse('2026-04-01'));

    $quote = $service->quoteFor($this->company, 'USD', CarbonImmutable::parse('2026-04-01'));

    expect($quote)->toBeInstanceOf(ExchangeRateQuote::class)
        ->and($quote->source)->toBe(ExchangeRate::SOURCE_MANUAL)
        ->and($quote->isManual())->toBeTrue()
        ->and($quote->rateDate->toDateString())->toBe('2026-04-01')
        ->and($quote->normalizedRate())->toBe('1.35')
        // The very rate rateFor() resolves.
        ->and($quote->rate)->toBe($service->rateFor($this->company, 'USD', CarbonImmutable::parse('2026-04-01')));
});

it('quotes a fetched rate with the date it is for, which may be before the date asked about', function () {
    $service = app(ExchangeRateService::class);

    $quote = $service->quoteFor($this->company, 'usd', CarbonImmutable::parse('2026-04-04')); // a Saturday

    expect($quote->source)->toBe(ExchangeRate::SOURCE_API)
        ->and($quote->isManual())->toBeFalse()
        ->and($quote->rateDate->toDateString())->toBe('2026-04-01')
        ->and($quote->normalizedRate())->toBe('1.4')
        ->and($quote->rate)->toBe($service->rateFor($this->company, 'USD', CarbonImmutable::parse('2026-04-04')));

    // Another organization's manual rate is not this one's.
    $other = Company::factory()->create(['currency_code' => 'CAD']);
    $service->setManualRate($other, 'USD', '1.99', CarbonImmutable::parse('2026-04-01'));

    expect($service->quoteFor($this->company, 'USD', CarbonImmutable::parse('2026-04-04'))->normalizedRate())->toBe('1.4');
});

it('quotes nothing when no rate is on file and the provider has none', function () {
    $service = app(ExchangeRateService::class);
    $before = CarbonImmutable::parse('2026-03-15'); // earlier than the only stored rate

    expect($service->quoteFor($this->company, 'USD', $before))->toBeNull()
        ->and($service->quoteFor($this->company, 'GBP', CarbonImmutable::parse('2026-04-01')))->toBeNull()
        // The home currency has no rate to quote.
        ->and($service->quoteFor($this->company, 'CAD', CarbonImmutable::parse('2026-04-01')))->toBeNull()
        ->and(ExchangeRate::query()->count())->toBe(1);

    // Where rateFor() still refuses, as before.
    expect(fn () => $service->rateFor($this->company, 'USD', $before))
        ->toThrow(MissingExchangeRateException::class);
});

it('quotes a rate the provider returns for the date, and keeps it as a fetched rate', function () {
    $this->provider->set('USD', ['CAD' => '1.37']);
    $service = app(ExchangeRateService::class);

    $quote = $service->quoteFor($this->company, 'USD', CarbonImmutable::parse('2026-03-15'));

    expect($quote->source)->toBe(ExchangeRate::SOURCE_API)
        ->and($quote->rateDate->toDateString())->toBe('2026-03-15')
        ->and($quote->normalizedRate())->toBe('1.37');

    $this->assertDatabaseHas('exchange_rates', [
        'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate_date' => '2026-03-15', 'source' => ExchangeRate::SOURCE_API,
    ]);
});

// ── The gain or loss, for display ───────────────────────────────────────────

it('reads the booked gain or loss off the exchange account\'s lines, positive for a gain', function () {
    $line = fn (int $accountId, int $debit, int $credit): JournalLine => new JournalLine([
        'account_id' => $accountId, 'debit_cents' => $debit, 'credit_cents' => $credit,
    ]);

    $loss = [$line(10, 135_000, 0), $line(20, 0, 145_000), $line(99, 10_000, 0)];
    $gain = [$line(20, 145_000, 0), $line(10, 0, 135_000), $line(99, 0, 10_000)];

    expect(RealizedExchange::bookedCents($loss, 99))->toBe(-10_000)
        ->and(RealizedExchange::bookedCents($gain, 99))->toBe(10_000)
        ->and(RealizedExchange::bookedCents(collect($gain), 99))->toBe(10_000)
        // No line on the account, no account, no lines: nothing booked.
        ->and(RealizedExchange::bookedCents($gain, 98))->toBe(0)
        ->and(RealizedExchange::bookedCents($gain, null))->toBe(0)
        ->and(RealizedExchange::bookedCents([], 99))->toBe(0);
});

it('works out one application\'s share with the sign each side reads it by', function () {
    // 1,000.00 USD booked at 1.45 and settled at 1.35.
    expect(RealizedExchange::receivableShareCents(100_000, '1.35', '1.45'))->toBe(-10_000) // received less: a loss
        ->and(RealizedExchange::payableShareCents(100_000, '1.35', '1.45'))->toBe(10_000)  // paid less: a gain
        // …and settled at 1.50.
        ->and(RealizedExchange::receivableShareCents(100_000, '1.5', '1.45'))->toBe(5_000)
        ->and(RealizedExchange::payableShareCents(100_000, '1.5', '1.45'))->toBe(-5_000)
        // The same rate, or a document with no rate of its own: no difference.
        ->and(RealizedExchange::receivableShareCents(100_000, '1.45', '1.45'))->toBe(0)
        ->and(RealizedExchange::payableShareCents(100_000, '1.35', null))->toBe(0)
        ->and(RealizedExchange::receivableShareCents(100_000, '1.35', null))->toBe(0);
});

it('rounds each share the way the poster rounds each leg', function () {
    // 3.33 USD: 4.51215 → 4.51 at 1.355, 4.47885 → 4.48 at 1.345. Not 3.33 × 0.01.
    expect(RealizedExchange::receivableShareCents(333, '1.355', '1.345'))->toBe(3)
        ->and(RealizedExchange::payableShareCents(333, '1.355', '1.345'))->toBe(-3)
        // Stored rates carry all eight decimals; they convert the same.
        ->and(RealizedExchange::receivableShareCents(333, '1.35500000', '1.34500000'))->toBe(3);
});

it('lets the shares differ from the booked figure by the rounding, never the other way about', function () {
    // Two invoices of 0.50 USD at 1.25 (62.5 → 0.63 each), paid together at
    // 1.27: 1.00 USD is 1.27 in the bank, but 0.50 USD is 63.5 → 0.64.
    $first = paymentRateForeignInvoice($this->customer, 50, '1.25');
    $second = paymentRateForeignInvoice($this->customer, 50, '1.25');

    $receipt = app(SaveReceipt::class)->handle([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->bank->id,
        'amount_cents' => 100,
        'fx_rate' => '1.27',
        'applications' => [
            ['invoice_id' => $first->id, 'amount_cents' => 50],
            ['invoice_id' => $second->id, 'amount_cents' => 50],
        ],
    ]);

    $entry = app(ReceiptPoster::class)->post($receipt);

    // The ledger: 1.27 in, 1.26 of receivables cleared, 0.01 gained.
    expect($entry->isBalanced())->toBeTrue()
        ->and($receipt->fresh()->home_amount_cents)->toBe(127)
        ->and(RealizedExchange::bookedCents($entry->lines, $this->exchangeAccountId))->toBe(1);

    // Each application on its own rounds to 0.01: 0.02 between them.
    $shares = $receipt->applications->map(fn ($application) => RealizedExchange::receivableShareCents(
        (int) $application->amount_cents,
        (string) $receipt->fresh()->fx_rate,
        (string) $application->invoice->fx_rate,
    ));

    expect($shares->all())->toBe([1, 1]);
});
