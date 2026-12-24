<?php

use App\Services\Banking\Import\Support\BalanceSolver;

/** @param  array{0: int, 1?: int, 2?: bool}  ...$rows  cents, where the number ends on its line, whether it prints a sign */
function statementReadingSolve(int $step, array ...$rows): ?array
{
    return BalanceSolver::solve(array_map(
        fn (array $row) => [['cents' => $row[0], 'right' => $row[1] ?? 0, 'signed' => $row[2] ?? false]],
        $rows,
    ), $step);
}

it('finds the one way amounts add up to the change in balance', function () {
    expect(statementReadingSolve(-1650, [450, 10], [1200, 15]))->toBe([-450, -1200])
        ->and(statementReadingSolve(1550, [450, 10], [2000, 15]))->toBe([-450, 2000])
        ->and(statementReadingSolve(-450, [450]))->toBe([-450]);
});

it('gives no answer when they add up in two ways, or in none', function () {
    expect(statementReadingSolve(0, [1000, 10], [1000, 15]))->toBeNull()
        ->and(statementReadingSolve(-9999, [450, 10], [1200, 15]))->toBeNull()
        ->and(statementReadingSolve(-9999, [450]))->toBeNull()
        ->and(statementReadingSolve(0))->toBeNull();
});

it('settles two ways by the columns, when there are real ones', function () {
    // 10 out, 10 in and 5 out; or 10 in, 10 out and 5 out.
    expect(statementReadingSolve(-500, [1000, 30], [1000, 45], [500, 30]))->toBe([-1000, 1000, -500])
        // Numbers that end a few characters apart stand in no column.
        ->and(statementReadingSolve(-500, [1000, 30], [1000, 34], [500, 30]))->toBeNull();
});

it('keeps the signs the statement prints', function () {
    expect(statementReadingSolve(-1500, [-2000, 30, true], [500, 31]))->toBe([-2000, 500])
        ->and(statementReadingSolve(0, [-1000, 30, true], [1000, 35]))->toBe([-1000, 1000]);
});
