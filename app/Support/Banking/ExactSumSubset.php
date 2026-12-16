<?php

namespace App\Support\Banking;

/**
 * Which of a contact's open balances add up exactly to one bank transaction:
 * shared by the bills an outflow settles and the invoices an inflow pays.
 */
final class ExactSumSubset
{
    /** The subset search is only attempted for this many balances or fewer. */
    public const MAX = 10;

    /**
     * Positions of two or more balances that sum to $target: the first ones
     * that fit, in the order given (oldest due first), else the only subset
     * that adds up. Null when none does, when several do, or when there are
     * more balances than we will search.
     *
     * @param  list<int>  $balances
     * @return list<int>|null
     */
    public static function pick(array $balances, int $target): ?array
    {
        $count = count($balances);

        if ($count < 2 || $count > self::MAX) {
            return null;
        }

        $sum = 0;
        $picked = [];
        foreach ($balances as $i => $balance) {
            if ($sum + $balance <= $target) {
                $sum += $balance;
                $picked[] = $i;
            }
        }

        if ($sum !== $target) {
            $picked = null;
            for ($mask = 1; $mask < (1 << $count); $mask++) {
                $subset = array_values(array_filter(array_keys($balances), fn (int $i): bool => ($mask & (1 << $i)) !== 0));

                if (array_sum(array_map(fn (int $i): int => $balances[$i], $subset)) !== $target) {
                    continue;
                }

                if ($picked !== null) {
                    return null; // ambiguous
                }

                $picked = $subset;
            }
        }

        return $picked === null || count($picked) < 2 ? null : $picked;
    }
}
