<?php

namespace App\Services\Assets;

use App\Models\Asset;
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
 * Knows nothing about locks, disposal, or what has already been generated —
 * that filtering belongs to {@see DepreciationGenerator}.
 */
final class DepreciationSchedule
{
    /**
     * The full month-by-month schedule, or an empty list when the math is
     * ineligible (no in-service date, life < 1 month, or net ≤ 0).
     *
     * @return list<array{period: CarbonImmutable, amount_cents: int, prior_cents: int, cumulative_cents: int}>
     */
    public static function for(Asset $asset): array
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
}
