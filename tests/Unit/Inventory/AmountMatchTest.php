<?php

use App\Services\Inventory\AmountMatch;

/** @param  array<int|string, int|array<string, int>>  $amounts */
function amountParts(array $amounts): array
{
    return array_map(fn (int|array $cents): array => is_array($cents) ? $cents : ['' => $cents], $amounts);
}

it('keeps the accounts items have now when the entry adds up with them', function () {
    // It would add up with the two swapped as well.
    expect(AmountMatch::find(amountParts([1 => 500, 2 => 500]), [1 => 'a', 2 => 'b'], amountParts(['a' => 500, 'b' => 500])))->toEqual([1 => 'a', 2 => 'b']);
});

it('moves only the items that have to be elsewhere', function () {
    // Item 1 has account b now, but the entry only adds up with it in a.
    expect(AmountMatch::find(amountParts([1 => 4000, 2 => 300]), [1 => 'b', 2 => 'b'], amountParts(['a' => 4000, 'b' => 300])))->toEqual([1 => 'a', 2 => 'b'])
        ->and(AmountMatch::find(amountParts([1 => -4000, 2 => -300, 3 => -300]), [1 => 'c', 2 => 'b', 3 => 'b'], amountParts(['a' => -4300, 'b' => -300])))->toHaveKey(1, 'a');
});

it('tells items of the same amount apart by class', function () {
    $items = amountParts([1 => ['retail' => 500], 2 => ['online' => 500]]);

    expect(AmountMatch::find($items, [1 => 'x', 2 => 'x'], ['a' => ['online' => 500], 'b' => ['retail' => 500]]))->toEqual([1 => 'b', 2 => 'a']);
});

it('finds nothing when the amounts don\'t add up, unless they may be off or hold more', function () {
    $items = amountParts([1 => 999]);

    expect(AmountMatch::find($items, [1 => 'a'], amountParts(['a' => 1000])))->toBeNull()
        ->and(AmountMatch::find($items, [1 => 'a'], amountParts(['a' => 1000]), tolerance: 1))->toEqual([1 => 'a'])
        ->and(AmountMatch::find($items, [1 => 'a'], amountParts(['a' => 5000]), others: true))->toEqual([1 => 'a'])
        ->and(AmountMatch::find($items, [1 => 'a'], amountParts(['a' => 500]), others: true))->toBeNull();
});

it('gives up in time on an entry with many items that doesn\'t add up', function () {
    $items = amountParts(array_combine(range(1, 60), array_map(fn (int $n): int => 1000 + $n * 7, range(1, 60))));
    $started = microtime(true);

    expect(AmountMatch::find($items, array_fill(1, 60, 'a'), amountParts(['a' => 40001, 'b' => 41000])))->toBeNull()
        ->and(microtime(true) - $started)->toBeLessThan(5.0);
});
