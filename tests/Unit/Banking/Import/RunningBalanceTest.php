<?php

use App\Services\Banking\Import\Support\RunningBalance;

function statementReadingBalanceRows(array ...$rows): array
{
    return array_map(fn (array $row) => ['amount' => $row[0], 'balance' => $row[1]], $rows);
}

it('tells whether the balance rises or falls by the amounts, in either file order', function () {
    $rising = statementReadingBalanceRows([-450, 9550], [20000, 29550], [-1000, 28550]);
    $falling = statementReadingBalanceRows([450, 9550], [-20000, 29550], [1000, 28550]);

    expect(RunningBalance::direction($rising))->toBe(RunningBalance::WITH_AMOUNTS)
        ->and(RunningBalance::direction(array_reverse($rising)))->toBe(RunningBalance::WITH_AMOUNTS)
        ->and(RunningBalance::direction($falling))->toBe(RunningBalance::AGAINST_AMOUNTS)
        ->and(RunningBalance::direction(array_reverse($falling)))->toBe(RunningBalance::AGAINST_AMOUNTS);
});

it('settles two equal amounts by the file’s order, and says nothing without it', function () {
    $rows = statementReadingBalanceRows([-450, 9100], [-450, 9550]);

    expect(RunningBalance::direction($rows, newestFirst: true))->toBe(RunningBalance::WITH_AMOUNTS)
        ->and(RunningBalance::direction($rows, newestFirst: false))->toBe(RunningBalance::AGAINST_AMOUNTS)
        ->and(RunningBalance::direction($rows))->toBe(RunningBalance::UNKNOWN)
        ->and(RunningBalance::direction([]))->toBe(RunningBalance::UNKNOWN);
});
