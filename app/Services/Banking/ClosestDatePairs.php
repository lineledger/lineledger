<?php

namespace App\Services\Banking;

use Carbon\CarbonInterface;

/**
 * Pairs up two lists one to one, the closest dates first: the two that are the
 * fewest days apart are paired, then the next closest of what is left, until
 * nothing fits. Each item is used at most once. Going down one list and giving
 * each item its nearest partner would let an early item take the partner a
 * later one matches to the day.
 */
final class ClosestDatePairs
{
    /** Calendar days between two dates, whichever is first. Cheap enough to ask of every pair. */
    public static function daysApart(CarbonInterface $a, CarbonInterface $b): int
    {
        return abs(intdiv($a->getTimestamp() + $a->getOffset(), 86400) - intdiv($b->getTimestamp() + $b->getOffset(), 86400));
    }

    /**
     * @param  list<array{0: int, 1: int, 2: int}>  $options  [left key, right key, days apart] of every pair allowed
     * @return array<int, array{right: int, days: int}> by left key; ties go to the lower keys
     */
    public static function pick(array $options): array
    {
        usort($options, fn (array $a, array $b): int => [$a[2], $a[0], $a[1]] <=> [$b[2], $b[0], $b[1]]);

        $picked = [];
        $used = [];

        foreach ($options as [$left, $right, $days]) {
            if (! isset($picked[$left]) && ! isset($used[$right])) {
                $picked[$left] = ['right' => $right, 'days' => $days];
                $used[$right] = true;
            }
        }

        return $picked;
    }
}
