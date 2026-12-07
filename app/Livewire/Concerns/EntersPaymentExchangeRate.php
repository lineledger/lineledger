<?php

namespace App\Livewire\Concerns;

use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Sales\SaveReceipt;
use App\Models\Company;
use App\Models\Contact;
use App\Models\ExchangeRate;
use App\Services\Currency\ExchangeRateService;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

/**
 * The Exchange rate field of a payment form (Receive payment, Pay bills): the
 * rate the bank used, typed on the payment and saved on that payment only.
 *
 * The field shows only when the payment is in a foreign currency. A new
 * payment starts from the rate on file for its date and follows that rate as
 * the date or payee changes, until someone types a rate; a typed rate stays.
 * A payment being edited starts from the rate saved on it, which never moves
 * by itself: a new date only refreshes the rate on file shown beside it, with
 * "Use the rate on file" to take it.
 *
 * The form adds the trait, has `public Company $company`, and names four
 * things: the payment being edited, the payee, the date and the amount. It
 * then
 *
 *  - calls syncPaymentExchangeRate() at the end of mount() and wherever the
 *    payee or the date changes;
 *  - merges paymentExchangeRateRules() and paymentExchangeRateMessages() into
 *    its validation;
 *  - passes paymentExchangeRateForSave() to the Action as fx_rate;
 *  - renders <x-payment-exchange-rate> when paymentCurrency() is not null.
 *
 * The Actions ({@see SaveReceipt}, {@see SaveBillPayment}) work the payment's
 * currency out again and refuse a rate on a home-currency payment, so nothing
 * here is the last word on what gets saved.
 *
 * @property Company $company
 */
trait EntersPaymentExchangeRate
{
    /** The rate as typed: home units per 1 unit of the payment's currency. */
    public string $fx_rate = '';

    /**
     * Whether fx_rate is the rate on file the form filled in, so that a new
     * date or payee refreshes it. False once someone types a rate, and for
     * the rate saved on a payment being edited. Only the server decides this:
     * a browser that could set it would have its typed rate overwritten, or
     * a stale one kept, without anyone having asked.
     */
    #[Locked]
    public bool $fxRateFollowsFile = false;

    /**
     * The currency fx_rate was last worked out for (null: the home currency),
     * so a rate typed for one currency is dropped when the payee changes to
     * another. Derived from the payee by the server, never from the browser.
     */
    #[Locked]
    public ?string $fxRateCurrency = null;

    /**
     * The rate on file for the payment's currency and date, as the field's
     * note shows it and as "Use the rate on file" takes it: the rate, where
     * it came from (an ExchangeRate::SOURCE_* value) and the date it is for.
     * Null when the payment is in the home currency or nothing is on file.
     * Looked up by the server; the browser only reads it.
     *
     * @var array{rate: string, source: string, date: string}|null
     */
    #[Locked]
    public ?array $fxRateOnFile = null;

    /** @var array<int, string|null> contact id => currency code, for this request */
    private array $paymentContactCurrencies = [];

    /**
     * The payment being edited, or null on the create page.
     */
    abstract protected function exchangeRatePayment(): ?Model;

    /**
     * The customer or vendor the payment is for, or null before one is chosen.
     */
    abstract protected function exchangeRateContactId(): ?int;

    /**
     * The payment date as the form holds it (Y-m-d, possibly blank).
     */
    abstract protected function exchangeRateDate(): string;

    /**
     * The payment's foreign currency, or null when it is in the home currency
     * (or no payee is chosen yet). A saved payment keeps the currency it was
     * created in; a new one takes its payee's, as the Actions do.
     */
    public function paymentCurrency(): ?string
    {
        $payment = $this->exchangeRatePayment();

        $code = $payment !== null && $payment->exists
            ? $payment->getAttribute('currency_code')
            : $this->contactCurrency($this->exchangeRateContactId());

        if (blank($code) || $this->company->isHomeCurrency($code)) {
            return null;
        }

        return mb_strtoupper((string) $code);
    }

    /**
     * Bring the rate field in line with the payment's currency and date. Call
     * it at the end of mount() and whenever the payee or the date changes.
     */
    protected function syncPaymentExchangeRate(): void
    {
        $currency = $this->paymentCurrency();

        $this->fxRateOnFile = $this->rateOnFileFor($currency);

        if ($currency !== $this->fxRateCurrency) {
            // Another currency, or none: a rate typed for the old one means
            // nothing here.
            $this->fxRateCurrency = $currency;
            $this->fx_rate = '';
            $this->fxRateFollowsFile = false;
            $this->resetErrorBag('fx_rate');

            // A payment being edited starts from its own saved rate.
            $saved = $currency === null
                ? null
                : Currency::normalizeRate($this->exchangeRatePayment()?->getAttribute('fx_rate'));

            if ($saved !== null) {
                $this->fx_rate = $saved;

                return;
            }
        }

        if ($currency === null) {
            return;
        }

        // A typed or saved rate stays; a blank or filled-in one follows the
        // rate on file. With nothing on file the field goes blank, so the
        // user is asked for a rate instead of saving one from another date.
        if (trim($this->fx_rate) === '' || $this->fxRateFollowsFile) {
            $this->fx_rate = $this->fxRateOnFile['rate'] ?? '';
            $this->fxRateFollowsFile = $this->fx_rate !== '';
            $this->resetErrorBag('fx_rate');
        }
    }

    /**
     * A rate typed by hand stays put when the date or the payee moves.
     */
    public function updatedFxRate(): void
    {
        $this->fx_rate = trim($this->fx_rate);
        $this->fxRateFollowsFile = false;
    }

    /**
     * Replace the typed or saved rate with the rate on file for the payment
     * date, looked up again now. From then on the field follows the rates on
     * file like a new payment's.
     */
    public function useExchangeRateOnFile(): void
    {
        $this->fxRateOnFile = $this->rateOnFileFor($this->paymentCurrency());

        if ($this->fxRateOnFile === null) {
            return;
        }

        $this->fx_rate = $this->fxRateOnFile['rate'];
        $this->fxRateFollowsFile = true;
        $this->resetErrorBag('fx_rate');
    }

    /**
     * The rule for the rate field: required on a foreign-currency payment,
     * absent on a home-currency one (which takes no rate at all).
     *
     * @return array<string, list<string>>
     */
    protected function paymentExchangeRateRules(): array
    {
        if ($this->paymentCurrency() === null) {
            return [];
        }

        return ['fx_rate' => ['required', 'numeric', 'decimal:0,8', 'gt:0', 'max:9999999999']];
    }

    /**
     * @return array<string, string>
     */
    protected function paymentExchangeRateMessages(): array
    {
        $invalid = __('Enter an exchange rate above zero, with at most 8 decimal places.');

        return [
            'fx_rate.required' => __('Enter the exchange rate for this payment.'),
            'fx_rate.numeric' => $invalid,
            'fx_rate.decimal' => $invalid,
            'fx_rate.gt' => $invalid,
            'fx_rate.max' => $invalid,
        ];
    }

    /**
     * The fx_rate the Action takes: the typed rate on a foreign-currency
     * payment, null (send no rate) on a home-currency one.
     */
    protected function paymentExchangeRateForSave(): ?string
    {
        if ($this->paymentCurrency() === null) {
            return null;
        }

        return Currency::normalizeRate($this->fx_rate) ?? trim($this->fx_rate);
    }

    /**
     * The rate {@see ExchangeRateService} has for $currency on the payment
     * date: the organization's manual rate before a fetched one, the most
     * recent on or before the date. Null for the home currency, an unusable
     * date, or when nothing is on file and the provider has nothing either.
     *
     * A year still being typed is an unusable date. The date box reports each
     * keystroke as a date of its own (0002, 0020 and 0202 on the way to 2026),
     * nothing is on file that far back, and the lookup would otherwise send
     * the provider a request, and log its refusal, for every one of them.
     *
     * @return array{rate: string, source: string, date: string}|null
     */
    private function rateOnFileFor(?string $currency): ?array
    {
        $date = trim($this->exchangeRateDate());

        if ($currency === null || $date === '') {
            return null;
        }

        try {
            $asOf = CarbonImmutable::parse($date);
        } catch (InvalidFormatException) {
            return null;
        }

        if ($asOf->year < 1000) {
            return null;
        }

        try {
            $quote = app(ExchangeRateService::class)->quoteFor($this->company, $currency, $asOf);
        } catch (\Throwable $e) {
            // The rate provider could not be reached. The user types a rate.
            report($e);

            return null;
        }

        if ($quote === null) {
            return null;
        }

        return [
            'rate' => $quote->normalizedRate(),
            'source' => in_array($quote->source, [ExchangeRate::SOURCE_MANUAL, ExchangeRate::SOURCE_API], true) ? $quote->source : '',
            'date' => $quote->rateDate->toDateString(),
        ];
    }

    private function contactCurrency(?int $contactId): ?string
    {
        if ($contactId === null) {
            return null;
        }

        if (! array_key_exists($contactId, $this->paymentContactCurrencies)) {
            $this->paymentContactCurrencies[$contactId] = Contact::query()->whereKey($contactId)->value('currency_code');
        }

        return $this->paymentContactCurrencies[$contactId];
    }
}
