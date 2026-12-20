<?php

namespace App\Services\Banking\Import\Support;

/**
 * Compares a statement's amounts with its running balance: does the balance rise
 * by each amount, or fall by it? Works for files listed oldest or newest first.
 */
final class RunningBalance
{
    public const WITH_AMOUNTS = 1;

    public const AGAINST_AMOUNTS = -1;

    public const UNKNOWN = 0;

    /**
     * @param  list<array{amount: int, balance: int}>  $rows  in file order
     */
    public static function direction(array $rows, ?bool $newestFirst = null): int
    {
        $forward = self::votes($rows);
        $backward = self::votes(array_reverse($rows));

        // Only in the file's true order does every step equal its own row's
        // amount. In the other one it equals a neighbour's, so two equal amounts
        // in a row look like proof of the opposite sign.
        if (array_sum($forward) === array_sum($backward) && $newestFirst !== null) {
            return self::verdict($newestFirst ? $backward : $forward);
        }

        if (array_sum($forward) === array_sum($backward)) {
            return self::verdict($forward) === self::verdict($backward) ? self::verdict($forward) : self::UNKNOWN;
        }

        return self::verdict(array_sum($forward) > array_sum($backward) ? $forward : $backward);
    }

    /**
     * @param  list<array{amount: int, balance: int}>  $rows
     * @return array{with: int, against: int}
     */
    private static function votes(array $rows): array
    {
        $votes = ['with' => 0, 'against' => 0];

        for ($i = 1; $i < count($rows); $i++) {
            $step = $rows[$i]['balance'] - $rows[$i - 1]['balance'];

            if ($step === 0) {
                continue;
            }

            if ($step === $rows[$i]['amount']) {
                $votes['with']++;
            } elseif ($step === -$rows[$i]['amount']) {
                $votes['against']++;
            }
        }

        return $votes;
    }

    /**
     * @param  array{with: int, against: int}  $votes
     */
    private static function verdict(array $votes): int
    {
        return $votes['with'] <=> $votes['against'];
    }
}
