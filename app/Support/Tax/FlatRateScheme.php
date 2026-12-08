<?php

namespace App\Support\Tax;

use App\Models\TaxAgency;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * A VAT registration's time on HMRC's Flat Rate Scheme: the flat rate it has
 * used from each date, and the day it left (if it has).
 *
 * The business is on the scheme from its first rate's date up to, but not
 * including, the day it left: `left_on` is the first day back under the normal
 * VAT rules. A change of flat rate takes effect from its own date, and a VAT
 * period that holds one is worked out in two parts, one each side of it; the
 * same goes for joining or leaving part-way through (VAT Notice 733 §4.12 and
 * §12: https://www.gov.uk/guidance/flat-rate-scheme-for-small-businesses-vat-notice-733--2).
 * So each day of a period is either on the scheme at one rate or off it, and
 * {@see segmentsFor()} cuts a period up that way.
 *
 * Rates are whole basis points (16.5% is 1650) and dates are `Y-m-d` strings.
 * Stored on `tax_agencies.flat_rate_scheme` as
 * `{"rates":[{"from":"2026-04-01","basis_points":1650}],"left_on":null}`.
 */
final readonly class FlatRateScheme
{
    /**
     * The limited cost business rate, 16.5%. Offered as the starting rate; the
     * business enters its own.
     */
    public const DEFAULT_BASIS_POINTS = 1650;

    /**
     * The one percentage point HMRC takes off the flat rate in the first year
     * of VAT registration: 16.5% becomes 15.5%.
     */
    public const FIRST_YEAR_DISCOUNT_BASIS_POINTS = 100;

    /**
     * What a single purchase of capital goods must cost, VAT included, before
     * its input VAT can be reclaimed outside the scheme: £2,000 (VAT Notice
     * 733 §15).
     */
    public const CAPITAL_GOODS_MINIMUM_CENTS = 200000;

    /**
     * @param  list<array{from: string, basis_points: int}>  $rates  oldest first, one per date
     * @param  ?string  $leftOn  the first day back under the normal VAT rules
     */
    public function __construct(
        public array $rates,
        public ?string $leftOn = null,
    ) {}

    /**
     * The scheme an agency is on, or null when it is not on one.
     */
    public static function fromAgency(TaxAgency $agency): ?self
    {
        return self::fromArray($agency->getAttribute('flat_rate_scheme'));
    }

    /**
     * Read the stored shape. Rows that are not a date and a rate above 0 and
     * below 100% are dropped, and a scheme left with no rates is no scheme —
     * the rules for what may be saved live in SaveTaxAgency.
     */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data) || ! is_array($data['rates'] ?? null)) {
            return null;
        }

        $rates = [];

        foreach ($data['rates'] as $row) {
            $from = is_array($row) ? self::dateString($row['from'] ?? null) : null;
            $basisPoints = is_array($row) && is_numeric($row['basis_points'] ?? null) ? (int) $row['basis_points'] : 0;

            if ($from !== null && $basisPoints > 0 && $basisPoints < 10000) {
                // One rate per date: a later row for the same date wins.
                $rates[$from] = ['from' => $from, 'basis_points' => $basisPoints];
            }
        }

        if ($rates === []) {
            return null;
        }

        ksort($rates);

        return new self(array_values($rates), self::dateString($data['left_on'] ?? null));
    }

    /**
     * The first day on the scheme.
     */
    public function joinedOn(): string
    {
        return $this->rates[0]['from'];
    }

    /**
     * The flat rate in force on a date, in basis points — null when the
     * business is not on the scheme that day.
     */
    public function rateOn(CarbonInterface|string $date): ?int
    {
        $day = self::dateString($date);

        if ($day === null || ($this->leftOn !== null && $day >= $this->leftOn)) {
            return null;
        }

        $rate = null;

        foreach ($this->rates as $row) {
            if ($row['from'] > $day) {
                break;
            }

            $rate = $row['basis_points'];
        }

        return $rate;
    }

    public function isActiveOn(CarbonInterface|string $date): bool
    {
        return $this->rateOn($date) !== null;
    }

    /**
     * Whether any day from $start to $end is on the scheme.
     */
    public function appliesWithin(CarbonInterface|string $start, CarbonInterface|string $end): bool
    {
        foreach ($this->segmentsFor($start, $end) as $segment) {
            if ($segment['basis_points'] !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cut the days from $start to $end (both included) into runs that share
     * one treatment: on the scheme at a rate, or off it (`basis_points` null).
     * The runs are in date order, touch end to end and cover every day once.
     *
     * @return list<array{from: string, to: string, basis_points: ?int}>
     */
    public function segmentsFor(CarbonInterface|string $start, CarbonInterface|string $end): array
    {
        $from = self::dateString($start);
        $to = self::dateString($end);

        if ($from === null || $to === null || $from > $to) {
            return [];
        }

        // Every date inside the period where the treatment can change.
        $cuts = [$from];

        foreach ([...array_column($this->rates, 'from'), $this->leftOn] as $date) {
            if ($date !== null && $date > $from && $date <= $to) {
                $cuts[] = $date;
            }
        }

        $cuts = array_values(array_unique($cuts));
        sort($cuts);

        $segments = [];

        foreach ($cuts as $i => $cut) {
            $last = isset($cuts[$i + 1])
                ? CarbonImmutable::parse($cuts[$i + 1])->subDay()->toDateString()
                : $to;
            $rate = $this->rateOn($cut);
            $previous = count($segments) - 1;

            // Two dates that carry the same rate are one calculation, not two.
            if ($previous >= 0 && $segments[$previous]['basis_points'] === $rate) {
                $segments[$previous]['to'] = $last;

                continue;
            }

            $segments[] = ['from' => $cut, 'to' => $last, 'basis_points' => $rate];
        }

        return $segments;
    }

    /**
     * @return array{rates: list<array{from: string, basis_points: int}>, left_on: ?string}
     */
    public function toArray(): array
    {
        return [
            'rates' => $this->rates,
            'left_on' => $this->leftOn,
        ];
    }

    /**
     * A rate as a percentage for display: 1650 is "16.5", 1200 is "12".
     */
    public static function percent(int $basisPoints): string
    {
        $whole = intdiv($basisPoints, 100);
        $fraction = rtrim(str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT), '0');

        return $fraction === '' ? (string) $whole : $whole.'.'.$fraction;
    }

    /**
     * A date as a `Y-m-d` string, or null when the value is not one.
     */
    public static function dateString(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toDateString();
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($value))->toDateString();
        } catch (Throwable) {
            return null;
        }
    }
}
