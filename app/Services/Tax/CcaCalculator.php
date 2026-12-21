<?php

namespace App\Services\Tax;

use App\Enums\CcaClass;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\CcaPool;
use App\Models\Company;
use App\Support\Reporting\DateBounds;
use App\Support\Tax\CcaFirstYearAdjustment;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Computes the T2125 Area A capital cost allowance (CCA) schedule for a fiscal period.
 *
 * Per CCA class: opening UCC (carried in by the user via {@see CcaPool}) plus the
 * period's additions (assets placed in service in it, from the asset register)
 * gives the pool. The rate applies to that pool adjusted for the additions' first
 * year, by {@see CcaFirstYearAdjustment}: more than their cost under the
 * accelerated investment incentive, half of it under the half-year rule. CCA is
 * the most that can be claimed; the remainder carries forward as closing UCC.
 *
 * What the register can't tell (who sold the property, personal use, dispositions,
 * the day the business started or ended) isn't guessed: `notes` says it, for the
 * page and its exports. Only a period shorter than 12 months gets prorated figures,
 * beside the full ones, because it may also be just part of a fiscal period.
 * Dispositions are not auto-detected (proceeds aren't tracked); adjust the next
 * year's opening UCC to reflect them.
 */
class CcaCalculator
{
    /**
     * The schedule for the fiscal period $start to $end, which by default is the
     * calendar year. $taxYear, the year the period ends in, finds the opening UCC.
     *
     * @return array{rows: list<array{class: string, label: string, rate: float, opening_cents: int, additions_cents: int, base_cents: int, cca_cents: int, prorated_cents: int|null, closing_cents: int}>, total_cca_cents: int, prorated_days: int|null, total_prorated_cents: int|null, notes: list<string>}
     */
    public function schedule(Company $company, int $taxYear, ?CarbonInterface $start = null, ?CarbonInterface $end = null): array
    {
        $start ??= CarbonImmutable::create($taxYear, 1, 1);
        $end ??= CarbonImmutable::create($taxYear, 12, 31);

        $openingByClass = CcaPool::query()
            ->where('company_id', $company->id)
            ->where('tax_year', $taxYear)
            ->get()
            ->mapWithKeys(fn (CcaPool $p) => [$p->cca_class->value => (int) $p->opening_ucc_cents]);

        $additions = $this->additions($company, $start, $end);
        $days = $this->proratedDays($start, $end);

        $rows = [];
        $totalCca = 0;

        foreach (CcaClass::cases() as $class) {
            $opening = (int) ($openingByClass[$class->value] ?? 0);
            $added = array_filter($additions, fn (array $a): bool => $a['class'] === $class);
            $cost = array_sum(array_column($added, 'cost_cents'));

            // Every class that has an opening balance or additions this period.
            if ($opening === 0 && $cost === 0) {
                continue;
            }

            $pool = $opening + $cost;
            $base = $pool + array_sum(array_map(
                fn (array $a): int => CcaFirstYearAdjustment::amount($a['cost_cents'], $a['factor']),
                $added,
            ));

            $cca = (int) round($base * $class->rate());
            $cca = max(0, min($cca, $pool)); // never claim more than the pool holds

            $rows[] = [
                'class' => $class->value,
                'label' => $class->label(),
                'rate' => $class->rate(),
                'opening_cents' => $opening,
                'additions_cents' => $cost,
                'base_cents' => $base,
                'cca_cents' => $cca,
                'prorated_cents' => $days === null ? null : intdiv(2 * $cca * $days + 365, 2 * 365),
                'closing_cents' => $pool - $cca,
            ];

            $totalCca += $cca;
        }

        return [
            'rows' => $rows,
            'total_cca_cents' => $totalCca,
            'prorated_days' => $days,
            'total_prorated_cents' => $days === null ? null : array_sum(array_column($rows, 'prorated_cents')),
            'notes' => $this->notes($rows, $additions, $start, $end, $days),
        ];
    }

    /**
     * The days of 365 that a claim for a period shorter than 12 months is cut to, or null
     * for a full one. Regulation 1100(3), which covers every class here; CRA guide T4002
     * (2025), page 70: "$3,500 × 214 ÷ 365" for June 1 to December 31.
     */
    private function proratedDays(CarbonInterface $start, CarbonInterface $end): ?int
    {
        $first = CarbonImmutable::parse($start->toDateString());
        $next = CarbonImmutable::parse($end->toDateString())->addDay();

        return $next->lt($first->addYearNoOverflow())
            ? max(0, min(365, (int) $first->diffInDays($next)))
            : null;
    }

    /**
     * The cost of the assets placed in service during the period, totalled by the CCA
     * class of the asset's category and the first-year rule its dates put it under.
     *
     * @return list<array{class: CcaClass, factor: array{int, int}, former_class_53: bool, acquired: string, cost_cents: int}> acquired is the latest date in the group
     */
    private function additions(Company $company, CarbonInterface $start, CarbonInterface $end): array
    {
        $classes = AssetCategory::query()
            ->where('company_id', $company->id)
            ->whereNotNull('cca_class')
            ->toBase()
            ->pluck('cca_class', 'id')
            ->map(fn (string $class): ?CcaClass => CcaClass::tryFrom($class))
            ->filter();

        if ($classes->isEmpty()) {
            return [];
        }

        $additions = [];

        Asset::query()
            ->where('company_id', $company->id)
            ->whereIn('asset_category_id', $classes->keys())
            ->whereBetween('in_service_date', DateBounds::between($start, $end))
            ->get(['asset_category_id', 'cost_cents', 'acquired_date', 'in_service_date'])
            ->each(function (Asset $asset) use (&$additions, $classes) {
                $class = $classes[$asset->asset_category_id];
                // Property can't be put in service before it is acquired.
                $acquired = CarbonImmutable::parse($asset->acquired_date)->min($asset->in_service_date);

                // Class 53 took property acquired before 2026. The same equipment acquired
                // later belongs in Class 43, with a first-year amount of its own.
                $formerClass53 = $class === CcaClass::Class53 && $acquired->toDateString() >= '2026-01-01';
                $class = $formerClass53 ? CcaClass::Class43 : $class;

                $factor = CcaFirstYearAdjustment::factor($class, $acquired, $asset->in_service_date, $formerClass53);
                $key = implode('|', [$class->value, (int) $formerClass53, ...$factor]);

                $additions[$key] ??= ['class' => $class, 'factor' => $factor, 'former_class_53' => $formerClass53, 'acquired' => '', 'cost_cents' => 0];
                $additions[$key]['cost_cents'] += max(0, (int) $asset->cost_cents);
                $additions[$key]['acquired'] = max($additions[$key]['acquired'], $acquired->toDateString());
            });

        return array_values($additions);
    }

    /**
     * What to check before relying on the figures: facts the rules turn on that the
     * asset register doesn't hold, and rules the schedule doesn't apply.
     *
     * @param  list<array{class: string, label: string, rate: float, opening_cents: int, additions_cents: int, base_cents: int, cca_cents: int, prorated_cents: int|null, closing_cents: int}>  $rows
     * @param  list<array{class: CcaClass, factor: array{int, int}, former_class_53: bool, acquired: string, cost_cents: int}>  $additions
     * @return list<string>
     */
    private function notes(array $rows, array $additions, CarbonInterface $start, CarbonInterface $end, ?int $days): array
    {
        if ($rows === []) {
            return [];
        }

        // The first note is the one that changes the figures most: the page sets it apart.
        $notes = [$days === null
            ? __('The CCA shown is the most you can claim for 12 months. If the business started or ended during this period, multiply the claim by the number of days it was in business ÷ 365, such as 214 ÷ 365 from June 1 to December 31. Choose a period that covers only those days and this page shows the result.')
            : __('This period is shorter than 12 months. If it is your whole fiscal period, claim no more than the amounts marked × :days ÷ 365. Closing UCC and net income after CCA use the full CCA, so add the difference to both. If it is only part of your fiscal period, choose the whole period first.', ['days' => $days])];

        if (CarbonImmutable::parse($end->toDateString())->addDay()->gt(CarbonImmutable::parse($start->toDateString())->addYearNoOverflow())) {
            $notes[] = __('This period is longer than 12 months. Choose one fiscal period before you use these figures on a return.');
        }

        $notes[] = __('The schedule does not take off personal use or property you sold during the period, and it does not work out recapture of CCA or a terminal loss.');

        foreach ($rows as $row) {
            if ($row['opening_cents'] < 0) {
                $notes[] = __('Class :class: the opening UCC saved for this year is below zero. Enter the right amount.', ['class' => $row['class']]);
            }
        }

        $additions = collect($additions);
        $has = fn (CcaClass $class): bool => $additions->contains('class', $class);

        // Regulation 1104(4)(b) and (4.01)(b).
        if ($additions->contains(fn (array $a): bool => $a['factor'] !== CcaFirstYearAdjustment::HALF_YEAR_RULE)) {
            $notes[] = __('Additions get the larger first-year amount of the accelerated investment incentive. It may not apply to property bought from a relative or a business you control, or that you owned before you used it in the business. The CRA then usually allows CCA on only half the cost. The schedule cannot tell, so check those.');
        }

        if ($has(CcaClass::Class10_1)) {
            $notes[] = __('Class 10.1: the CRA limits the cost you can claim for a passenger vehicle. The schedule uses the full cost on the asset, so work out this class yourself if yours is over the limit.');
        }

        // CRA guide T4002, Class 14.1: 7% instead of 5% for tax years that end before 2027.
        if ($end->toDateString() < '2027-01-01' && collect($rows)->contains(fn (array $r): bool => $r['class'] === CcaClass::Class14_1->value && $r['opening_cents'] > 0)) {
            $notes[] = __('Class 14.1: property you already owned at the start of 2017 can get an extra 2% for fiscal periods that end before 2027. The schedule uses 5%.');
        }

        // Regulation 1100(2), element A.1, paragraph (f).
        if ($additions->contains('former_class_53', true)) {
            $notes[] = __('Class 53 is closed to property acquired after 2025. Assets from a Class 53 category acquired since then are in Class 43, with the first-year amount for manufacturing and processing equipment.');
        }

        if ($additions->contains(fn (array $a): bool => $a['class'] === CcaClass::Class43 && ! $a['former_class_53'] && $a['acquired'] >= '2026-01-01')) {
            $notes[] = __('Class 43: manufacturing and processing equipment acquired after 2025 can get a larger first-year amount, the full cost if it is ready for use before 2030. If yours qualifies, put it in an asset category set to Class 53: the schedule then shows it here with that amount.');
        }

        // Bill C-43, s. 78: leaves out Classes 1 (buildings) and 14.1, and some vehicles.
        // Property already written off in full gains nothing from it.
        $share = fn (array $a): float => (1 + $a['factor'][0] / $a['factor'][1]) * $a['class']->rate();

        if ($additions->contains(fn (array $a): bool => $a['acquired'] >= '2026-09-15'
            && ! in_array($a['class'], [CcaClass::Class1, CcaClass::Class14_1], true)
            && round($share($a), 4) < 1.0)) {
            $notes[] = __('Bill C-43 would let you write off the full cost of much of the property acquired on or after September 15, 2026, up to the income of the business. It was not law in December 2026, so the schedule does not use it. Check canada.ca before you file.');
        }

        return $notes;
    }
}
