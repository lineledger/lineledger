<?php

namespace App\Services\Banking\Import\Support;

/**
 * Works out which rows between two printed balances are money in and which are
 * money out, for statements that print neither: the one way their amounts add up
 * to the difference. Two ways to add up, or none, is no answer.
 *
 * @phpstan-type Candidate array{cents: int, signed: bool, right: int}
 */
final class BalanceSolver
{
    /** How many sign combinations may be tried; with more, some add up by chance. */
    private const MAX_COMBINATIONS = 256;

    private const MAX_ROWS = 200;

    private const MAX_COLUMNS = 4;

    /** Amounts of one column end within this many characters of each other. */
    private const COLUMN_WIDTH = 3;

    /** Two columns of amounts are at least this far apart; closer, the text has no columns. */
    private const COLUMN_GAP = 8;

    /**
     * @param  list<non-empty-list<Candidate>>  $rows  what each row prints; only one of its numbers is the amount
     * @return list<int>|null the signed amount of each row
     */
    public static function solve(array $rows, int $step): ?array
    {
        if ($rows === [] || count($rows) > self::MAX_ROWS) {
            return null;
        }

        if (count($rows) === 1) {
            return array_any($rows[0], static fn (array $token): bool => abs($token['cents']) === abs($step)) ? [$step] : null;
        }

        return self::byColumn($rows, $step)
            ?? self::only($step, array_map(static fn (array $row): array => self::amounts($row, keepSigns: true), $rows))
            ?? self::only($step, array_map(static fn (array $row): array => self::amounts($row, keepSigns: false), $rows));
    }

    /**
     * Withdrawals and deposits print in columns of their own, so every amount of a
     * column goes the same way. That settles a busy day, where rows taken one by
     * one could add up in many ways.
     *
     * @param  list<non-empty-list<Candidate>>  $rows
     * @return list<int>|null
     */
    private static function byColumn(array $rows, int $step): ?array
    {
        $tokens = array_map(static fn (array $row): array => $row[count($row) - 1], $rows);

        $edges = array_column($tokens, 'right');
        sort($edges);

        $columns = [];
        $column = 0;
        $start = $edges[0];
        foreach ($edges as $edge) {
            if ($edge - $start > self::COLUMN_WIDTH) {
                if ($edge - $start < self::COLUMN_GAP || $column + 1 === self::MAX_COLUMNS) {
                    return null;
                }

                $column++;
                $start = $edge;
            }

            $columns[$edge] = $column;
        }

        $totals = array_fill(0, $column + 1, 0);
        foreach ($tokens as $token) {
            $totals[$columns[$token['right']]] += abs($token['cents']);
        }

        $signs = self::only($step, array_map(static fn (int $total): array => array_values(array_unique([$total, -$total])), $totals));

        if ($signs === null) {
            return null;
        }

        $amounts = array_map(static function (array $token) use ($signs, $columns): int {
            return ($signs[$columns[$token['right']]] < 0 ? -1 : 1) * abs($token['cents']);
        }, $tokens);

        // A minus sign or a CR marker the columns contradict means they aren't
        // what they seem.
        return array_all($tokens, static fn (array $token, int $i): bool => ! $token['signed'] || $token['cents'] === $amounts[$i])
            ? $amounts
            : null;
    }

    /**
     * What one row can add: each of its numbers, either way unless it has a sign.
     *
     * @param  non-empty-list<Candidate>  $row
     * @return list<int>
     */
    private static function amounts(array $row, bool $keepSigns): array
    {
        $amounts = [];

        foreach ($row as $token) {
            $amounts[] = $token['cents'];

            if (! $keepSigns || ! $token['signed']) {
                $amounts[] = -$token['cents'];
            }
        }

        return array_values(array_unique($amounts));
    }

    /**
     * One number from each list so that together they make the sum, when there is
     * exactly one way to.
     *
     * @param  list<list<int>>  $choices
     * @return list<int>|null
     */
    private static function only(int $sum, array $choices): ?array
    {
        if (array_product(array_map(count(...), $choices)) > self::MAX_COMBINATIONS) {
            return null;
        }

        $partial = [[[], 0]];

        foreach ($choices as $amounts) {
            $next = [];

            foreach ($partial as [$taken, $total]) {
                foreach ($amounts as $amount) {
                    $next[] = [[...$taken, $amount], $total + $amount];
                }
            }

            $partial = $next;
        }

        $found = array_values(array_filter($partial, static fn (array $way): bool => $way[1] === $sum));

        return count($found) === 1 ? $found[0][0] : null;
    }
}
