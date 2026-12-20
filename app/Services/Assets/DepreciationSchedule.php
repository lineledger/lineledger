<?php

namespace App\Services\Assets;

use App\Models\Asset;
use App\Models\AssetDepreciationEntry;
use Carbon\CarbonImmutable;

/**
 * Pure straight-line monthly book-depreciation math for one asset. Month 1 is
 * the calendar month containing the in-service date (full-month convention, no
 * day proration). The depreciable base (cost − salvage) is split with intdiv:
 * months 1..n−1 take the integer base and the final month absorbs the rounding
 * remainder, so the schedule always totals the base exactly.
 *
 * Depreciation recorded before the asset was registered
 * (prior_depreciation_cents) covers the earliest months first: each row's
 * prior_cents is the part already in the books and amount_cents what is left
 * to book, so a fully covered month has nothing left and the generator skips
 * it. The rows' amounts total the base less that prior depreciation.
 *
 * The months that already have an entry are passed in as $generated. Once the
 * asset's cost, salvage value, life or in-service date is corrected they no
 * longer match the schedule those figures give; they keep the amount they were
 * drafted with, and what remains of the base is spread over the rest of the
 * life ({@see self::corrected()}).
 *
 * Knows nothing about locks or disposal — that filtering belongs to
 * {@see DepreciationGenerator}.
 *
 * @phpstan-type Generated array<string, array{amount_cents: int, voided: bool}>
 * @phpstan-type ScheduleRow array{period: CarbonImmutable, amount_cents: int, prior_cents: int, cumulative_cents: int}
 */
final class DepreciationSchedule
{
    /**
     * The full month-by-month schedule, or an empty list when the math is
     * ineligible (no in-service date, life < 1 month, or net ≤ 0).
     *
     * @param  Generated  $generated  by month, from {@see AssetDepreciationEntry::byMonth()}
     * @return list<ScheduleRow>
     */
    public static function for(Asset $asset, array $generated = []): array
    {
        $rows = self::straightLine($asset);

        return $rows === [] || self::matches($rows, $generated) ? $rows : self::corrected($asset, $rows, $generated);
    }

    /**
     * @return list<ScheduleRow>
     */
    private static function straightLine(Asset $asset): array
    {
        $net = $asset->netCostCents();
        $life = (int) $asset->useful_life_months;

        if ($asset->in_service_date === null || $life < 1 || $net <= 0) {
            return [];
        }

        $base = intdiv($net, $life);
        $start = CarbonImmutable::parse($asset->in_service_date->toDateString())->startOfMonth();

        $rows = [];
        $cumulative = 0;
        $priorLeft = min($net, max(0, (int) $asset->prior_depreciation_cents));

        for ($month = 1; $month <= $life; $month++) {
            $scheduled = $month === $life ? $net - $base * ($life - 1) : $base;
            $prior = min($scheduled, $priorLeft);
            $priorLeft -= $prior;
            $cumulative += $scheduled;

            $rows[] = [
                'period' => $start->addMonths($month - 1),
                'amount_cents' => $scheduled - $prior,
                'prior_cents' => $prior,
                'cumulative_cents' => $cumulative,
            ];
        }

        return $rows;
    }

    /**
     * Whether every month with an entry holds the amount the schedule gives it:
     * nothing the schedule is worked out from has changed since.
     *
     * @param  list<ScheduleRow>  $rows
     * @param  Generated  $generated
     */
    private static function matches(array $rows, array $generated): bool
    {
        $scheduled = [];

        foreach ($rows as $row) {
            $scheduled[$row['period']->format('Y-m-d')] = $row['amount_cents'];
        }

        foreach ($generated as $month => $entry) {
            if (($scheduled[$month] ?? null) !== $entry['amount_cents']) {
                return false;
            }
        }

        return true;
    }

    /**
     * The schedule of an asset corrected after some of its depreciation was
     * drafted: a change of estimate, carried forward. Nothing already drafted or
     * posted changes.
     *
     *  - A month with an entry keeps its amount. A voided one is done too, but
     *    its amount isn't in the books, so it counts as still to depreciate.
     *  - Any other month before the last entry was passed over (a closed period,
     *    whose months are recorded by hand, or a deleted draft) and keeps the
     *    amount it had, that of the entry after it.
     *  - Depreciation recorded before the asset was added covers the earliest
     *    of those months, at the same amounts. What they can't take of it goes
     *    to the month of the first entry, which it covered in part.
     *  - The months after the last entry share what is left, by dividing it again
     *    at each one, so a run that stops halfway is carried on to the cent by
     *    the next. With none left there is nowhere to put it, and the rows add
     *    up to less (or, after a lower cost, more) than the base.
     *
     * The amounts of voided months are left out of cumulative_cents.
     *
     * @param  non-empty-list<ScheduleRow>  $rows
     * @param  non-empty-array<string, array{amount_cents: int, voided: bool}>  $generated
     * @return list<ScheduleRow>
     */
    private static function corrected(Asset $asset, array $rows, array $generated): array
    {
        ksort($generated);
        $first = array_key_first($generated);
        $last = array_key_last($generated);

        // An entry may be outside the life the asset has now.
        $months = [...array_map(fn (array $row): string => $row['period']->format('Y-m-d'), $rows), ...array_keys($generated)];
        $months = array_values(array_unique($months));
        sort($months);

        $priorLeft = min($asset->netCostCents(), max(0, (int) $asset->prior_depreciation_cents));
        $left = $asset->netCostCents() - $priorLeft;

        foreach ($generated as $entry) {
            $left -= $entry['voided'] ? 0 : $entry['amount_cents'];
        }

        $ahead = count(array_filter($months, fn (string $month): bool => $month > $last));

        $schedule = [];
        $cumulative = 0;

        foreach ($months as $month) {
            $passedOver = $month < $last && ! isset($generated[$month]) ? self::entryAfter($month, $generated) : 0;
            $prior = match (true) {
                $month < $first => min($priorLeft, $passedOver),
                $month === $first => $priorLeft,
                default => 0,
            };
            $priorLeft -= $prior;

            if (isset($generated[$month])) {
                $amount = $generated[$month]['amount_cents'];
            } else {
                $amount = $month > $last
                    ? intdiv(max(0, $left), $ahead--)
                    : min(max(0, $left), $passedOver - $prior);
                $left -= $amount;
            }

            $cumulative += $prior + (($generated[$month]['voided'] ?? false) ? 0 : $amount);

            $schedule[] = [
                'period' => CarbonImmutable::parse($month),
                'amount_cents' => $amount,
                'prior_cents' => $prior,
                'cumulative_cents' => $cumulative,
            ];
        }

        return $schedule;
    }

    /**
     * The amount of the first entry after a month.
     *
     * @param  Generated  $generated  oldest first
     */
    private static function entryAfter(string $month, array $generated): int
    {
        foreach ($generated as $period => $entry) {
            if ($period > $month) {
                return $entry['amount_cents'];
            }
        }

        return 0;
    }
}
