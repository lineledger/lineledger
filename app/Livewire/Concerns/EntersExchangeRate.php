<?php

namespace App\Livewire\Concerns;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\ExchangeRate;
use App\Services\Currency\ExchangeRateService;
use App\Services\Currency\FixedExchangeRate;
use App\Support\Accounting\DocumentExchangeRate;
use App\Support\Accounting\PaymentExchangeRate;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

/**
 * The Exchange rate field of a form for a foreign-currency transaction: the
 * payments (Receive payment, Pay bills) and the documents (invoices, bills,
 * credit memos, vendor credits, sales receipts, cheques, expenses, deposits).
 * The rate typed is saved on that transaction only; the organization's rates
 * in Settings stay as they are.
 *
 * The field shows only when the transaction is in a foreign currency. A new
 * one starts from the rate on file for its date and follows that rate as the
 * date, payee or account changes, until someone types a rate; a typed rate
 * stays, with the rate on file offered beside it. A saved transaction starts
 * from its own rate. If that is the rate on file for its date, it was filled
 * in rather than typed, so it follows a new date the same way. Any other saved
 * rate stays until someone takes the rate on file or types a new one.
 *
 * A rate other entries depend on ({@see FixedExchangeRate}) is shown read-only
 * with the reason, and never moves.
 *
 * The form adds the trait, has `public Company $company`, implements the three
 * abstract methods below and then
 *
 *  - calls syncExchangeRate() at the end of mount() and wherever the date,
 *    the payee or the account that decides the currency changes;
 *  - merges exchangeRateRules() and exchangeRateMessages() into its validation;
 *  - passes exchangeRateForSave() to the Action as fx_rate;
 *  - renders <x-exchange-rate-field> when exchangeRateCurrency() is not null.
 *
 * The Actions work the currency out again and refuse a rate on a home-currency
 * transaction or a change to a fixed one ({@see PaymentExchangeRate},
 * {@see DocumentExchangeRate}), so nothing here is the last word on what gets
 * saved.
 *
 * @property Company $company
 */
trait EntersExchangeRate
{
    /** The rate as typed: home units per 1 unit of the transaction's currency. */
    public string $fx_rate = '';

    /**
     * Whether fx_rate is the rate on file the form filled in, so that a new
     * date or payee refreshes it. False once someone types a rate. Only the
     * server decides this: a browser that could set it would have its typed
     * rate overwritten, or a stale one kept, without anyone having asked.
     */
    #[Locked]
    public bool $fxRateFollowsFile = false;

    /**
     * The currency fx_rate was last worked out for (null: the home currency),
     * so a rate typed for one currency is dropped when the payee or account
     * changes to another. Derived by the server, never from the browser.
     */
    #[Locked]
    public ?string $fxRateCurrency = null;

    /**
     * The rate on file for the transaction's currency and date, as the field's
     * note shows it and as "Use the rate on file" takes it: the rate, where
     * it came from (an ExchangeRate::SOURCE_* value) and the date it is for.
     * Null in the home currency or when nothing is on file. Looked up by the
     * server; the browser only reads it.
     *
     * @var array{rate: string, source: string, date: string}|null
     */
    #[Locked]
    public ?array $fxRateOnFile = null;

    /**
     * Why the saved rate can't change ({@see FixedExchangeRate}), or null when
     * it can. While set, the field is read-only and keeps the saved rate.
     */
    #[Locked]
    public ?string $fxRateFixed = null;

    /** @var array<int, string|null> contact id => currency code, for this request */
    private array $exchangeRateContactCurrencies = [];

    /** @var array<int, string|null> account id => currency code, for this request */
    private array $exchangeRateAccountCurrencies = [];

    /**
     * The transaction being edited, or null on the create page.
     */
    abstract protected function exchangeRateDocument(): ?Model;

    /**
     * The currency code the transaction is in, home or foreign, or null when
     * nothing decides it yet (no payee or account chosen). Use the helpers:
     * currencyOfDocumentOrContact() for a transaction whose currency is fixed
     * by its customer or vendor when it is created, currencyOfAccount() for one
     * that takes its currency from a bank or card account.
     */
    abstract protected function exchangeRateCurrencyCode(): ?string;

    /**
     * The transaction date as the form holds it (Y-m-d, possibly blank).
     */
    abstract protected function exchangeRateDate(): string;

    /**
     * The currency of the rate saved on the transaction being edited. The
     * transaction's currency_code by default; a form whose transaction takes
     * its currency from an account it can move to another overrides this with
     * the currency of the account it was saved with.
     */
    protected function exchangeRateSavedCurrency(): ?string
    {
        $document = $this->exchangeRateDocument();

        return $document !== null && $document->exists ? $document->getAttribute('currency_code') : null;
    }

    /**
     * The transaction's foreign currency, or null when it is in the home
     * currency (or nothing decides it yet).
     */
    public function exchangeRateCurrency(): ?string
    {
        return $this->foreignCurrency($this->exchangeRateCurrencyCode());
    }

    /**
     * Bring the rate field in line with the transaction's currency and date.
     * Call it at the end of mount() and whenever the date, the payee or the
     * account that decides the currency changes.
     */
    protected function syncExchangeRate(): void
    {
        $currency = $this->exchangeRateCurrency();

        $this->fxRateOnFile = $this->rateOnFileFor($currency);

        if ($currency !== $this->fxRateCurrency) {
            // Another currency, or none: a rate typed for the old one means
            // nothing here.
            $this->fxRateCurrency = $currency;
            $this->fx_rate = '';
            $this->fxRateFollowsFile = false;
            $this->fxRateFixed = null;
            $this->resetErrorBag('fx_rate');

            // A saved transaction starts from its own rate, in the currency
            // it was saved in.
            $saved = $this->savedExchangeRate($currency);

            if ($saved !== null) {
                $this->fx_rate = $saved;
                $this->fxRateFixed = app(FixedExchangeRate::class)->reason($this->exchangeRateDocument());

                // The rate on file for its own date was filled in, not typed,
                // so it follows a new date like a new transaction's rate.
                $this->fxRateFollowsFile = $this->fxRateFixed === null
                    && $saved === ($this->fxRateOnFile['rate'] ?? null);

                return;
            }
        }

        if ($currency === null || $this->fxRateFixed !== null) {
            return;
        }

        // A typed rate stays; a blank or filled-in one follows the rate on
        // file. With nothing on file the field goes blank, so the user is
        // asked for a rate instead of saving one from another date.
        if (trim($this->fx_rate) === '' || $this->fxRateFollowsFile) {
            $this->fx_rate = $this->fxRateOnFile['rate'] ?? '';
            $this->fxRateFollowsFile = $this->fx_rate !== '';
            $this->resetErrorBag('fx_rate');
        }
    }

    /**
     * A rate typed by hand stays put when the date or the payee moves. A fixed
     * rate is shown read-only, and keeps the saved rate whatever is sent.
     */
    public function updatedFxRate(): void
    {
        if ($this->fxRateFixed !== null) {
            $this->fx_rate = $this->savedExchangeRate($this->fxRateCurrency) ?? '';

            return;
        }

        $this->fx_rate = trim($this->fx_rate);
        $this->fxRateFollowsFile = false;
    }

    /**
     * Replace the typed or saved rate with the rate on file for the date,
     * looked up again now. From then on the field follows the rates on file
     * like a new transaction's.
     */
    public function useExchangeRateOnFile(): void
    {
        if ($this->fxRateFixed !== null) {
            return;
        }

        $this->fxRateOnFile = $this->rateOnFileFor($this->exchangeRateCurrency());

        if ($this->fxRateOnFile === null) {
            return;
        }

        $this->fx_rate = $this->fxRateOnFile['rate'];
        $this->fxRateFollowsFile = true;
        $this->resetErrorBag('fx_rate');
    }

    /**
     * The rule for the rate field: required on a foreign-currency transaction,
     * absent on a home-currency one (which takes no rate at all) and on a
     * fixed one (whose saved rate the Action checks).
     *
     * @return array<string, list<string>>
     */
    protected function exchangeRateRules(): array
    {
        if ($this->exchangeRateCurrency() === null || $this->fxRateFixed !== null) {
            return [];
        }

        return ['fx_rate' => ['required', 'numeric', 'decimal:0,8', 'gt:0', 'max:9999999999']];
    }

    /**
     * @return array<string, string>
     */
    protected function exchangeRateMessages(): array
    {
        $invalid = __('Enter an exchange rate above zero, with at most 8 decimal places.');

        return [
            'fx_rate.required' => __('Enter the exchange rate.'),
            'fx_rate.numeric' => $invalid,
            'fx_rate.decimal' => $invalid,
            'fx_rate.gt' => $invalid,
            'fx_rate.max' => $invalid,
        ];
    }

    /**
     * The fx_rate the Action takes: the rate in the field on a foreign-currency
     * transaction, null (send no rate) on a home-currency one.
     */
    protected function exchangeRateForSave(): ?string
    {
        if ($this->exchangeRateCurrency() === null) {
            return null;
        }

        return Currency::normalizeRate($this->fx_rate) ?? trim($this->fx_rate);
    }

    /**
     * The currency of a saved transaction, else of the customer or vendor
     * chosen for a new one: a transaction keeps the currency it was created
     * in, as the Actions do.
     */
    protected function currencyOfDocumentOrContact(?int $contactId): ?string
    {
        $document = $this->exchangeRateDocument();

        if ($document !== null && $document->exists) {
            return $document->getAttribute('currency_code');
        }

        if ($contactId === null) {
            return null;
        }

        if (! array_key_exists($contactId, $this->exchangeRateContactCurrencies)) {
            $this->exchangeRateContactCurrencies[$contactId] = Contact::query()->whereKey($contactId)->value('currency_code');
        }

        return $this->exchangeRateContactCurrencies[$contactId];
    }

    /**
     * The currency of a bank or card account: null for the home currency or
     * when no account is chosen.
     */
    protected function currencyOfAccount(?int $accountId): ?string
    {
        if ($accountId === null || $accountId <= 0) {
            return null;
        }

        if (! array_key_exists($accountId, $this->exchangeRateAccountCurrencies)) {
            $this->exchangeRateAccountCurrencies[$accountId] = Account::query()->whereKey($accountId)->value('currency_code');
        }

        return $this->exchangeRateAccountCurrencies[$accountId];
    }

    /**
     * The rate saved on the transaction being edited, if it is for $currency.
     */
    private function savedExchangeRate(?string $currency): ?string
    {
        $document = $this->exchangeRateDocument();

        if ($currency === null || $document === null || ! $document->exists) {
            return null;
        }

        if ($this->foreignCurrency($this->exchangeRateSavedCurrency()) !== $currency) {
            return null;
        }

        return Currency::normalizeRate($document->getAttribute('fx_rate'));
    }

    private function foreignCurrency(?string $code): ?string
    {
        if (blank($code) || $this->company->isHomeCurrency($code)) {
            return null;
        }

        return mb_strtoupper((string) $code);
    }

    /**
     * The rate {@see ExchangeRateService} has for $currency on the date: the
     * organization's manual rate before a fetched one, the most recent on or
     * before the date. Null for the home currency, an unusable date, or when
     * nothing is on file and the provider has nothing either.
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
}
