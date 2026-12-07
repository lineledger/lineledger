<?php

namespace App\Services\Currency;

use App\Models\ExchangeRate;
use App\Support\Currency;
use Carbon\CarbonImmutable;

/**
 * The rate {@see ExchangeRateService} finds for a currency on a date, with
 * where it came from: what a form needs to say "this is the rate on file, and
 * this is why" beside a rate the user can overtype.
 *
 * The rate is home units per 1 foreign unit, exactly as
 * {@see ExchangeRateService::rateFor()} returns it (a stored rate carries all
 * eight decimals, "1.40000000"); {@see normalizedRate()} is the same rate the
 * way the app shows and stores a typed one ("1.4").
 */
final readonly class ExchangeRateQuote
{
    /**
     * @param  string  $source  one of the ExchangeRate::SOURCE_* values
     * @param  CarbonImmutable  $rateDate  the date the rate is for, on or before the date asked about
     */
    public function __construct(
        public string $rate,
        public string $source,
        public CarbonImmutable $rateDate,
    ) {}

    /**
     * Whether the organization entered this rate by hand in Settings, as
     * opposed to one fetched from the rate provider.
     */
    public function isManual(): bool
    {
        return $this->source === ExchangeRate::SOURCE_MANUAL;
    }

    /**
     * The rate without trailing zeros, as a rate field shows it.
     */
    public function normalizedRate(): string
    {
        return Currency::normalizeRate($this->rate) ?? $this->rate;
    }
}
