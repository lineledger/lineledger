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
        $steps = self::steps($rows, $newestFirst);

        return $steps['with'] <=> $steps['against'];
    }

    /**
     * How many of the balance's steps equal their row's amount, and how many its
     * opposite. Both at once means the amounts don't carry one sign convention.
     *
     * @param  list<array{amount: int, balance: int}>  $rows  in file order
     * @return array{with: int, against: int}
     */
    public static function steps(array $rows, ?bool $newestFirst = null): array
    {
        $forward = self::votes($rows);
        $backward = self::votes(array_reverse($rows));

        // Only in the file's true order does every step equal its own row's
        // amount. In the other one it equals a neighbour's, so two equal amounts
        // in a row look like proof of the opposite sign.
        if (self::explained($forward) !== self::explained($backward)) {
            return self::explained($forward) > self::explained($backward) ? self::counts($forward) : self::counts($backward);
        }

        if (($forward['with'] <=> $forward['against']) === ($backward['with'] <=> $backward['against'])) {
            return self::counts($forward);
        }

        if ($newestFirst === null) {
            return ['with' => 0, 'against' => 0];
        }

        $inDateOrder = $newestFirst ? $backward : $forward;

        // Newest day first but oldest first within a day: neither order is the true
        // one, so the steps that fit say nothing.
        return $inDateOrder['other'] > 0
            ? ['with' => self::explained($forward), 'against' => self::explained($forward)]
            : self::counts($inDateOrder);
    }

    /**
     * @param  list<array{amount: int, balance: int}>  $rows
     * @return array{with: int, against: int, other: int}
     */
    private static function votes(array $rows): array
    {
        $votes = ['with' => 0, 'against' => 0, 'other' => 0];

        for ($i = 1; $i < count($rows); $i++) {
            $step = $rows[$i]['balance'] - $rows[$i - 1]['balance'];

            if ($step === 0) {
                continue;
            }

            $votes[match ($step) {
                $rows[$i]['amount'] => 'with',
                -$rows[$i]['amount'] => 'against',
                default => 'other',
            }]++;
        }

        return $votes;
    }

    /**
     * @param  array{with: int, against: int, other: int}  $votes
     */
    private static function explained(array $votes): int
    {
        return $votes['with'] + $votes['against'];
    }

    /**
     * @param  array{with: int, against: int, other: int}  $votes
     * @return array{with: int, against: int}
     */
    private static function counts(array $votes): array
    {
        return ['with' => $votes['with'], 'against' => $votes['against']];
    }
}
