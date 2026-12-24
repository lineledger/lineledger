<?php

namespace App\Services\Inventory;

/**
 * Finds which account each item on a document was posted to, from the amounts
 * alone: each item in one account, so that what they come to is what the entry
 * has there. The accounts the items have now are tried first, then with as few
 * items as possible in another one.
 *
 * Amounts are split in parts (a line's class and location), to tell apart items
 * that came to the same.
 */
final class AmountMatch
{
    /** Enough for every combination of 14 items in two accounts; more items than that rarely differ in more than one or two. */
    private const MAX_STEPS = 60000;

    private int $steps = 0;

    /** @var list<array{bool, bool}> whether an item from here on adds to, or takes off, what is posted */
    private array $ahead;

    /**
     * @param  list<array{now: string, cents: array<string, int>}>  $items
     * @param  array<string, array<string, int>>  $posted  account => part => cents
     * @param  int  $tolerance  how many cents an account may be off
     * @param  bool  $others  whether an account may hold more than the items (what other lines were charged to it)
     */
    private function __construct(
        private readonly array $items,
        private readonly array $posted,
        private readonly int $tolerance,
        private readonly bool $others,
    ) {
        $ahead = [[false, false]];

        foreach (array_reverse($items) as $item) {
            $ahead[] = [$ahead[count($ahead) - 1][0] || max([0, ...$item['cents']]) > 0, $ahead[count($ahead) - 1][1] || min([0, ...$item['cents']]) < 0];
        }

        $this->ahead = array_reverse($ahead);
    }

    /**
     * @param  array<int, array<string, int>>  $cents  item id => part => cents
     * @param  array<int, string>  $now  item id => the account it has now
     * @param  array<string, array<string, int>>  $posted
     * @return array<int, string>|null item id => account, or null when nothing fits
     */
    public static function find(array $cents, array $now, array $posted, int $tolerance = 0, bool $others = false): ?array
    {
        // Largest first: a wrong guess then shows at once.
        uasort($cents, static fn (array $a, array $b): int => abs(array_sum($b)) <=> abs(array_sum($a)));

        $items = [];

        foreach ($cents as $itemId => $parts) {
            $items[] = ['now' => $now[$itemId], 'cents' => $parts];
        }

        $match = new self($items, $posted, $tolerance, $others);

        foreach ([0, 1, 2, count($items)] as $changes) {
            $found = $match->place(0, $changes, $posted);

            if ($found !== null) {
                return array_combine(array_keys($cents), $found);
            }
        }

        return null;
    }

    /**
     * @param  int  $changes  how many of the items left may be in another account than now
     * @param  array<string, array<string, int>>  $left  what is posted and not yet explained
     * @return list<string>|null
     */
    private function place(int $i, int $changes, array $left): ?array
    {
        if (++$this->steps > self::MAX_STEPS || ! $this->canFit($left, $i)) {
            return null;
        }

        if ($i === count($this->items)) {
            return [];
        }

        ['now' => $now, 'cents' => $cents] = $this->items[$i];
        $known = isset($this->posted[$now]);

        foreach ($known ? [$now, ...array_diff(array_keys($this->posted), [$now])] : array_keys($this->posted) as $account) {
            $cost = $known && $account !== $now ? 1 : 0;

            if ($cost > $changes) {
                break;
            }

            $then = $left;
            foreach ($cents as $part => $amount) {
                $then[$account][$part] = ($then[$account][$part] ?? 0) - $amount;
            }

            $rest = $this->place($i + 1, $changes - $cost, $then);

            if ($rest !== null) {
                return [$account, ...$rest];
            }
        }

        return null;
    }

    /**
     * Whether the items still to be placed can explain what is left: an
     * account that is over already can't be, unless an item takes some off.
     *
     * @param  array<string, array<string, int>>  $left
     */
    private function canFit(array $left, int $i): bool
    {
        [$up, $down] = $this->ahead[$i];

        foreach ($left as $parts) {
            foreach ($parts as $amount) {
                if (($amount > $this->tolerance && ! $up && ! $this->others) || ($amount < -$this->tolerance && ! $down)) {
                    return false;
                }
            }
        }

        return true;
    }
}
