<?php

use App\Services\Inventory\WeightedAveragePool;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Movements as stored: [quantity, cost in cents, document, the movement it undoes].
 *
 * @param  list<array{0: float, 1: int, 2: int, 3?: int}>  $movements
 */
function stockPool(array $movements): WeightedAveragePool
{
    return WeightedAveragePool::of(stockPoolRows($movements));
}

/** @return list<object> */
function stockPoolRows(array $movements): array
{
    return array_map(fn (int $i, array $m): object => (object) [
        'id' => $i + 1,
        'qty_change' => (string) $m[0],
        'total_cost_cents' => $m[1],
        'journal_entry_id' => $m[2],
        'reversal_of_movement_id' => $m[3] ?? null,
    ], array_keys($movements), $movements);
}

it('shares the value out by quantity, and gives the last units what is left', function () {
    $pool = stockPool([[3, 1000, 1], [-1, -333, 2]]);

    expect([$pool->qty(), $pool->valueCents(), $pool->costOf(1), $pool->costOf(2)])->toBe([2.0, 667, 334, 667]);
});

it('costs a corrected receipt as if it had been right from the start', function () {
    // 10 at 100.00, 5 sold, corrected to 10.00, and then the sale is voided.
    $rows = [[10, 100000, 1], [-5, -50000, 2], [-10, -100000, 1, 1], [10, 10000, 1]];

    expect(stockPool($rows)->valueCents())->toBe(5000)
        ->and(stockPool([...$rows, [5, 50000, 2, 2]])->valueCents())->toBe(10000);
});

it('takes what was sold from a voided receipt out of the next one', function () {
    // 10 at 10.00, 5 sold, 10 at 100.00; the first receipt is voided.
    $rows = [[10, 10000, 1], [-5, -5000, 2], [10, 100000, 3], [-10, -10000, 1, 1]];
    expect(stockPool($rows)->valueCents())->toBe(50000);

    // Voiding the sale gives those units back.
    $pool = stockPool([...$rows, [5, 5000, 2, 2]]);
    expect([$pool->qty(), $pool->valueCents()])->toBe([10.0, 100000]);
});

it('is worth nothing with nothing on hand, whatever an older version posted', function () {
    // Sold at 20.00 each, though all of it was bought at 10.00.
    $pool = stockPool([[10, 10000, 1], [-5, -5000, 2], [-5, -10000, 3]]);
    expect([$pool->qty(), $pool->valueCents()])->toBe([0.0, 0]);

    $pool = stockPool([[10, 10000, 1], [-5, -5000, 2], [-5, -10000, 3], [10, 12000, 4]]);
    expect([$pool->qty(), $pool->valueCents()])->toBe([10.0, 12000]);
});

it('counts units an older version let go below zero at what they were sold at', function () {
    $pool = stockPool([[10, 10000, 1], [-5, -5000, 2], [-10, -10000, 1, 1]]);
    expect([$pool->qty(), $pool->valueCents()])->toBe([-5.0, -5000]);
});

it('counts what a sale below zero cost the same way in its value and in its cost', function () {
    // 10 sold with 3 on hand: the 7 missing count at what they were sold at.
    $pool = stockPool([[3, 1000, 1], [-10, -5000, 2]]);

    expect([$pool->qty(), $pool->valueCents(), $pool->costOfSale(2)])->toBe([-7.0, -3500, 4500]);
});

it('undoes a sale once, though an older version undid it twice', function () {
    $pool = stockPool([[10, 10000, 1], [-8, -8000, 2], [8, 8000, 2, 2], [-8, -8000, 2], [8, 8000, 2, 2], [8, 8000, 2, 4]]);

    expect([$pool->qty(), $pool->valueCents()])->toBe([10.0, 10000]);
});

it('never strays from what its receipts cost', function () {
    foreach (range(1, 400) as $seed) {
        $random = new Randomizer(new Mt19937($seed));
        $rows = [];
        $open = [];
        $before = null;
        $added = 0;

        foreach (range(1, 40) as $step) {
            $pool = stockPool($rows);
            $kind = $random->getInt(1, 10);

            if ($kind <= 4 || $open === []) {
                $qty = $random->getInt(1, 80000) / 10000;
                $rows[] = [$qty, $random->getInt(0, 5000), $step];
                $open[count($rows)] = $step;
            } elseif ($kind <= 7 && $pool->qty() > 0) {
                $qty = min($pool->qty(), $random->getInt(1, 60000) / 10000);
                $cost = $pool->costOf($qty);
                $rows[] = [-$qty, -$cost, $step];
                $open[count($rows)] = $step;

                // Selling moves the value by exactly what the sale cost.
                expect(stockPool($rows)->valueCents())->toBe($pool->valueCents() - $cost);
            } else {
                // Take a movement back, and sometimes put a corrected one in its place.
                $id = array_keys($open)[$random->getInt(0, count($open) - 1)];
                [$qty, $cost] = $rows[$id - 1];
                $undone = [...$rows, [-$qty, -$cost, $open[$id], $id]];
                $replace = $qty > 0 && $random->getInt(0, 1) === 1;

                if ($replace) {
                    $undone[] = [$random->getInt(1, 80000) / 10000, $random->getInt(0, 5000), $open[$id]];
                }

                // On hand never goes below zero: the caller refuses that.
                if (stockPool($undone)->qty() < 0) {
                    continue;
                }

                $rows = $undone;
                if ($replace) {
                    $open[count($rows)] = $open[$id];
                }
                unset($open[$id]);
            }

            $pool = stockPool($rows);

            // Adding movements one at a time comes to the same, or asks to start over.
            $before ??= WeightedAveragePool::of([]);
            foreach (array_slice(stockPoolRows($rows), $added ?? 0) as $row) {
                $before = $before?->add($row) ? $before : null;
            }
            $before ??= stockPool($rows);
            $added = count($rows);
            expect([$before->qty(), $before->valueCents()])->toBe([$pool->qty(), $pool->valueCents()]);

            $bought = array_map(fn (int $id): float => $rows[$id - 1][1] / $rows[$id - 1][0], array_filter(array_keys($open), fn (int $id): bool => $rows[$id - 1][0] > 0));

            expect($pool->qty())->toBeGreaterThanOrEqual(0.0)
                ->and($pool->valueCents())->toBeGreaterThanOrEqual(0)
                ->and($pool->valueCents() - $pool->qty() * max([0, ...$bought]))->toBeLessThan(5.0, "seed {$seed}");

            if ($pool->qty() === 0.0) {
                expect($pool->valueCents())->toBe(0);
            }
        }
    }
});
