<?php

use App\Models\Asset;
use App\Services\Assets\DepreciationSchedule;
use Tests\TestCase;

// Unit tests are not auto-bound to Laravel's TestCase by Pest.php (only Feature is);
// we opt in because the Asset date casts resolve through the Date facade, which
// needs the application container. No database is touched — assets stay unsaved.
uses(TestCase::class);

function scheduleAsset(array $attributes = []): Asset
{
    return new Asset(array_merge([
        'cost_cents' => 100000,
        'salvage_value_cents' => 0,
        'useful_life_months' => 36,
        'in_service_date' => '2026-01-15',
    ], $attributes));
}

it('splits the base with intdiv and gives the final month the exact remainder', function () {
    $rows = DepreciationSchedule::for(scheduleAsset());

    expect($rows)->toHaveCount(36);

    // intdiv(100000, 36) = 2777; 35 × 2777 = 97195; final month = 2805.
    foreach (array_slice($rows, 0, 35) as $row) {
        expect($row['amount_cents'])->toBe(2777);
    }

    expect($rows[35]['amount_cents'])->toBe(2805)
        ->and(array_sum(array_column($rows, 'amount_cents')))->toBe(100000)
        ->and($rows[35]['cumulative_cents'])->toBe(100000)
        ->and($rows[0]['cumulative_cents'])->toBe(2777)
        ->and($rows[1]['cumulative_cents'])->toBe(5554);
});

it('starts month 1 in the calendar month containing the in-service date', function () {
    $rows = DepreciationSchedule::for(scheduleAsset(['in_service_date' => '2026-01-15']));

    expect($rows[0]['period']->toDateString())->toBe('2026-01-01')
        ->and($rows[1]['period']->toDateString())->toBe('2026-02-01')
        ->and($rows[35]['period']->toDateString())->toBe('2028-12-01');
});

it('depreciates only down to the salvage value', function () {
    $rows = DepreciationSchedule::for(scheduleAsset([
        'cost_cents' => 120000,
        'salvage_value_cents' => 20000,
        'useful_life_months' => 10,
    ]));

    expect($rows)->toHaveCount(10)
        ->and(array_sum(array_column($rows, 'amount_cents')))->toBe(100000)
        ->and($rows[0]['amount_cents'])->toBe(10000);
});

it('is empty when the math is ineligible', function () {
    expect(DepreciationSchedule::for(scheduleAsset(['in_service_date' => null])))->toBe([])
        ->and(DepreciationSchedule::for(scheduleAsset(['useful_life_months' => 0])))->toBe([])
        ->and(DepreciationSchedule::for(scheduleAsset(['useful_life_months' => null])))->toBe([])
        ->and(DepreciationSchedule::for(scheduleAsset(['salvage_value_cents' => 100000])))->toBe([])
        ->and(DepreciationSchedule::for(scheduleAsset(['salvage_value_cents' => 150000])))->toBe([]);
});

it('covers the earliest months with depreciation recorded before the asset was registered', function () {
    // 2777/month; 6000 covers two full months and 446¢ of the third.
    $rows = DepreciationSchedule::for(scheduleAsset(['prior_depreciation_cents' => 6000]));

    expect($rows[0]['amount_cents'])->toBe(0)
        ->and($rows[0]['prior_cents'])->toBe(2777)
        ->and($rows[1]['amount_cents'])->toBe(0)
        ->and($rows[2]['prior_cents'])->toBe(446)
        ->and($rows[2]['amount_cents'])->toBe(2331)
        ->and($rows[3]['prior_cents'])->toBe(0)
        ->and(array_sum(array_column($rows, 'amount_cents')))->toBe(94000)
        ->and($rows[35]['cumulative_cents'])->toBe(100000);
});

it('leaves nothing to book when the whole base was recorded before', function () {
    $rows = DepreciationSchedule::for(scheduleAsset(['prior_depreciation_cents' => 100000]));

    expect(array_sum(array_column($rows, 'amount_cents')))->toBe(0)
        ->and(array_sum(array_column($rows, 'prior_cents')))->toBe(100000);
});

/** 'Y-m' => cents, or ['cents', voided] */
function scheduleGenerated(array $months): array
{
    return collect($months)->mapWithKeys(fn (int|array $entry, string $month): array => ["{$month}-01" => [
        'amount_cents' => is_array($entry) ? $entry[0] : $entry,
        'voided' => is_array($entry),
    ]])->all();
}

/** The schedule's amounts by month, as "Y-m => cents". */
function scheduleAmounts(array $rows): array
{
    return collect($rows)->mapWithKeys(fn (array $row): array => [$row['period']->format('Y-m') => $row['amount_cents']])->all();
}

it('keeps the plain schedule while the entries match it', function () {
    $asset = scheduleAsset();

    expect(DepreciationSchedule::for($asset, scheduleGenerated(['2026-01' => 2777, '2026-02' => 2777, '2026-04' => [2777]])))
        ->toEqual(DepreciationSchedule::for($asset));
});

it('spreads what remains over the rest of the life once the asset is corrected', function (array $correction, array $expected) {
    // 1,200.00 over 12 months, January to June drafted at 100.00.
    $asset = scheduleAsset(['cost_cents' => 120000, 'useful_life_months' => 12, ...$correction]);
    $drafted = scheduleGenerated(array_fill_keys(['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'], 10000));
    $rows = DepreciationSchedule::for($asset, $drafted);
    $amounts = scheduleAmounts($rows);

    expect(array_slice($amounts, 0, 6))->each->toBe(10000)
        ->and(array_values(array_slice($amounts, 6)))->toBe($expected)
        ->and(array_sum($amounts))->toBe($asset->netCostCents())
        ->and(end($rows)['cumulative_cents'])->toBe($asset->netCostCents());
})->with([
    'a higher cost' => [['cost_cents' => 240000], array_fill(0, 6, 30000)],
    'a lower cost' => [['cost_cents' => 90000], array_fill(0, 6, 5000)],
    'a salvage value' => [['salvage_value_cents' => 30000], array_fill(0, 6, 5000)],
    'a longer life' => [['useful_life_months' => 18], array_fill(0, 12, 5000)],
    'a shorter life' => [['useful_life_months' => 8], [30000, 30000]],
    'cents that do not divide' => [['cost_cents' => 160001], [16666, 16667, 16667, 16667, 16667, 16667]],
]);

it('carries a corrected schedule on to the cent, however many months each run drafts', function () {
    $asset = scheduleAsset(['cost_cents' => 250001, 'useful_life_months' => 24]);
    $drafted = ['2026-01' => 4166, '2026-02' => 4166, '2026-03' => 9999];
    $whole = scheduleAmounts(DepreciationSchedule::for($asset, scheduleGenerated($drafted)));

    foreach (array_slice($whole, 3, null, true) as $month => $amount) {
        expect(scheduleAmounts(DepreciationSchedule::for($asset, scheduleGenerated($drafted))))->toBe($whole);
        $drafted[$month] = $amount;
    }

    expect(array_sum($drafted))->toBe(250001);
});

it('never opens the months covered by depreciation recorded before the asset was registered', function () {
    // 100.00 a month; 2,400.00 already recorded covers 2026 and 2027, then January and
    // February 2028 were drafted before the cost went from 3,600.00 to 4,800.00.
    $asset = scheduleAsset(['cost_cents' => 480000, 'prior_depreciation_cents' => 240000]);
    $rows = DepreciationSchedule::for($asset, scheduleGenerated(['2028-01' => 10000, '2028-02' => 10000]));

    expect(array_column(array_slice($rows, 0, 24), 'amount_cents'))->each->toBe(0)
        ->and(array_sum(array_column(array_slice($rows, 0, 24), 'prior_cents')))->toBe(240000)
        ->and(array_column(array_slice($rows, 26), 'amount_cents'))->toBe(array_fill(0, 10, 22000))
        ->and($rows[35]['cumulative_cents'])->toBe(480000);
});

it('counts a voided month as not depreciated, and a month passed over earlier at its own amount', function () {
    // February sits in a closed period and April was voided; the cost then doubled.
    $asset = scheduleAsset(['cost_cents' => 240000, 'useful_life_months' => 12]);
    $rows = DepreciationSchedule::for($asset, scheduleGenerated(['2026-01' => 10000, '2026-03' => 10000, '2026-04' => [10000], '2026-05' => 10000, '2026-06' => 10000]));
    $amounts = scheduleAmounts($rows);

    expect($amounts['2026-02'])->toBe(10000)
        ->and($amounts['2026-04'])->toBe(10000)
        ->and(array_sum($amounts) - $amounts['2026-04'])->toBe(240000)
        ->and($rows[11]['cumulative_cents'])->toBe(240000);
});

it('leaves nothing to draft when the corrected asset is depreciated past its base or its life', function (array $correction, int $total) {
    $asset = scheduleAsset(['cost_cents' => 120000, 'useful_life_months' => 12, ...$correction]);
    $rows = DepreciationSchedule::for($asset, scheduleGenerated(array_fill_keys(['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'], 10000)));

    expect(array_sum(array_column(array_slice($rows, 6), 'amount_cents')))->toBe(0)
        ->and(end($rows)['cumulative_cents'])->toBe($total);
})->with([
    'the cost is below what was drafted' => [['cost_cents' => 50000], 60000],
    'the life ended before the last entry' => [['useful_life_months' => 4], 60000],
]);

it('keeps an entry outside the life once the in-service date moves', function () {
    // In service three months later than first entered, with January to April drafted.
    $asset = scheduleAsset(['cost_cents' => 120000, 'useful_life_months' => 12, 'in_service_date' => '2026-04-10']);
    $rows = DepreciationSchedule::for($asset, scheduleGenerated(array_fill_keys(['2026-01', '2026-02', '2026-03', '2026-04'], 10000)));

    expect($rows[0]['period']->toDateString())->toBe('2026-01-01')
        ->and(end($rows)['period']->toDateString())->toBe('2027-03-01')
        ->and(array_sum(array_column($rows, 'amount_cents')))->toBe(120000);
});

it('uses prior depreciation up on the earliest months, and keeps room for closed months recorded by hand', function () {
    // 100.00 a month; 200.00 recorded elsewhere covers January and February. March and
    // April were in a closed period, so May and June are the first drafted.
    $asset = scheduleAsset(['cost_cents' => 120012, 'useful_life_months' => 12, 'prior_depreciation_cents' => 20000]);
    $rows = DepreciationSchedule::for($asset, scheduleGenerated(['2026-05' => 10000, '2026-06' => 10000]));

    expect(array_column(array_slice($rows, 0, 4), 'prior_cents'))->toBe([10000, 10000, 0, 0])
        ->and(array_column($rows, 'amount_cents'))->toBe([0, 0, 10000, 10000, 10000, 10000, 10002, 10002, 10002, 10002, 10002, 10002])
        ->and($rows[11]['cumulative_cents'])->toBe(120012);
});

it('adds up for any asset, with closed months, prior depreciation and corrections along the way', function () {
    mt_srand(20261220);

    foreach (range(1, 400) as $case) {
        $life = mt_rand(3, 40);
        $asset = scheduleAsset([
            'cost_cents' => mt_rand(1_000, 900_000), 'salvage_value_cents' => mt_rand(0, 900), 'useful_life_months' => $life,
        ]);
        $asset->prior_depreciation_cents = mt_rand(0, 1) ? mt_rand(0, intdiv($asset->netCostCents(), 2)) : 0;

        // The books are closed up to a month before the first draft, then now and then for one month.
        $closedTo = mt_rand(0, intdiv($life, 2));
        $generated = [];
        $byHand = 0;
        $closedMonths = 0;

        for ($month = 1; $month <= (int) $asset->useful_life_months; $month++) {
            $row = DepreciationSchedule::for($asset, $generated)[$month - 1];
            $key = $row['period']->format('Y-m-d');

            if ($month <= $closedTo || ($generated !== [] && mt_rand(1, 8) === 1)) {
                $byHand += $row['amount_cents'];
                $closedMonths++;

                continue;
            }

            if ($row['amount_cents'] === 0) {
                continue;
            }

            $generated[$key] = ['amount_cents' => $row['amount_cents'], 'voided' => false];

            // Corrected now and then, never below what the books already hold.
            if (mt_rand(1, 6) === 1 && $month < (int) $asset->useful_life_months) {
                $booked = (int) $asset->prior_depreciation_cents + $byHand + array_sum(array_column($generated, 'amount_cents'));
                $asset->cost_cents = (int) $asset->salvage_value_cents + $booked + mt_rand(100, 500_000);
                $asset->useful_life_months = mt_rand($month + 1, $month + 24);
            }
        }

        $total = (int) $asset->prior_depreciation_cents + $byHand + array_sum(array_column($generated, 'amount_cents'));

        // What was recorded by hand isn't known to the cent: a month's share can round
        // one way when it is passed over and the other once the next month is drafted.
        expect(abs($asset->netCostCents() - $total))->toBeLessThanOrEqual($closedMonths, "Case {$case}");
    }
});
