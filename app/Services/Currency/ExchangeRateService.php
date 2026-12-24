<?php

namespace App\Services\Currency;

use App\Models\Company;
use App\Models\ExchangeRate;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\HttpClientException;

/**
 * Resolves and stores exchange rates. Rates are "home units per 1 foreign unit"
 * (base = foreign, quote = home), so the value returned plugs straight into
 * {@see Currency::toHomeCents()}.
 *
 * Resolution order for rateFor() and quoteFor():
 *   1. company manual override, most recent on or before the date
 *   2. global provider rate, most recent on or before the date
 *   3. an on-demand provider fetch for that exact date (cached as a global row)
 *   4. rateFor() throws MissingExchangeRateException so the UI can force a
 *      manual entry; quoteFor() returns null
 *
 * A provider that can't be reached or answers with an error (an outage, a
 * timeout, a currency it doesn't publish) has no rate to give, like one with
 * nothing for the date: the failure is reported, and step 4 follows.
 */
class ExchangeRateService
{
    public function __construct(private readonly ExchangeRateProvider $provider) {}

    /**
     * Home units per 1 unit of $foreign, as of $asOf. Returns "1" when $foreign
     * is already the home currency.
     */
    public function rateFor(Company $company, string $foreign, CarbonImmutable $asOf, ?string $home = null): string
    {
        $home = mb_strtoupper($home ?? (string) $company->currency_code);
        $foreign = mb_strtoupper($foreign);

        if ($foreign === $home) {
            return '1';
        }

        $quote = $this->resolve($company, $foreign, $home, $asOf);

        if ($quote === null) {
            throw MissingExchangeRateException::for($foreign, $home, $asOf->toDateString());
        }

        return $quote->rate;
    }

    /**
     * The rate rateFor() would return for $foreign as of $asOf, with where it
     * came from (manual or fetched) and the date it is for, so a form can
     * show the rate on file beside a field the user may overtype.
     *
     * Null when there is no rate to quote: $foreign is the home currency, or
     * nothing is on file on or before the date and the provider has nothing
     * for it either (where rateFor() throws). Like rateFor(), a rate found
     * only by the on-demand fetch is stored as a global row.
     */
    public function quoteFor(Company $company, string $foreign, CarbonImmutable $asOf, ?string $home = null): ?ExchangeRateQuote
    {
        $home = mb_strtoupper($home ?? (string) $company->currency_code);
        $foreign = mb_strtoupper($foreign);

        if ($foreign === $home) {
            return null;
        }

        return $this->resolve($company, $foreign, $home, $asOf);
    }

    /**
     * Record a manual rate for one company, overriding the global rate on lookup.
     */
    public function setManualRate(Company $company, string $foreign, string $rate, CarbonImmutable $date, ?string $home = null): ExchangeRate
    {
        $home = mb_strtoupper($home ?? (string) $company->currency_code);

        return ExchangeRate::query()->updateOrCreate(
            [
                'company_id' => $company->id,
                'base_code' => mb_strtoupper($foreign),
                'quote_code' => $home,
                'rate_date' => $date->toDateString(),
                'source' => ExchangeRate::SOURCE_MANUAL,
            ],
            ['rate' => $rate],
        );
    }

    /**
     * The one lookup behind rateFor() and quoteFor(), in the order the class
     * docblock gives. Both codes are already upper-case and differ.
     */
    private function resolve(Company $company, string $foreign, string $home, CarbonImmutable $asOf): ?ExchangeRateQuote
    {
        return $this->lookupStored($company->id, $foreign, $home, $asOf)
            ?? $this->lookupStored(null, $foreign, $home, $asOf)
            ?? $this->fetchAndStore($foreign, $home, $asOf);
    }

    /**
     * Most recent stored rate for the pair on or before $asOf, or null. A null
     * $companyId targets the global provider rows.
     */
    private function lookupStored(?int $companyId, string $foreign, string $home, CarbonImmutable $asOf): ?ExchangeRateQuote
    {
        $row = ExchangeRate::query()
            ->when(
                $companyId === null,
                fn ($query) => $query->whereNull('company_id'),
                fn ($query) => $query->where('company_id', $companyId),
            )
            ->where('base_code', $foreign)
            ->where('quote_code', $home)
            ->where('rate_date', '<=', $asOf->toDateString())
            ->orderByDesc('rate_date')
            ->orderByDesc('id')
            ->first();

        if ($row === null) {
            return null;
        }

        return new ExchangeRateQuote(
            (string) $row->rate,
            (string) $row->source,
            CarbonImmutable::parse($row->rate_date),
        );
    }

    /**
     * Fetch the pair from the provider for $asOf and cache it as a global row.
     * Returns null when the provider has no data or can't be asked (handled as
     * a missing rate).
     */
    private function fetchAndStore(string $foreign, string $home, CarbonImmutable $asOf): ?ExchangeRateQuote
    {
        try {
            $rates = $this->provider->rates($foreign, [$home], $asOf);
        } catch (HttpClientException $e) {
            report($e);

            return null;
        }

        if (! isset($rates[$home])) {
            return null;
        }

        $rate = (string) $rates[$home];

        ExchangeRate::query()->updateOrCreate(
            [
                'company_id' => null,
                'base_code' => $foreign,
                'quote_code' => $home,
                'rate_date' => $asOf->toDateString(),
                'source' => ExchangeRate::SOURCE_API,
            ],
            [
                'rate' => $rate,
                'fetched_at' => now(),
            ],
        );

        return new ExchangeRateQuote($rate, ExchangeRate::SOURCE_API, $asOf->startOfDay());
    }
}
