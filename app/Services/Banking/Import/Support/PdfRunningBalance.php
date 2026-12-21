<?php

namespace App\Services\Banking\Import\Support;

/**
 * Reads a PDF statement's rows against the balances it prints. A row counts only
 * when the figures prove it: the amounts since the last printed balance must add
 * up to the next one. Many banks print the balance once a day, so a row with a
 * single number is held until then; that number is never taken for the balance.
 *
 * A row without a date of its own, or one that reads like a total, is held the
 * same way. When the figures only add up without it, it was a note ("20.00 USD")
 * or a total, and not a transaction.
 *
 * @phpstan-import-type MoneyToken from PdfTextStructurer
 * @phpstan-import-type StatementEvent from PdfTextStructurer
 */
final class PdfRunningBalance
{
    /** How many printed balances back to look for one the rows add up from. */
    private const MAX_ANCHORS = 4;

    /** How far apart, in characters, two numbers of one column may end. */
    private const COLUMN_WIDTH = 2;

    /** How many doubtful rows to try with and without, one by one. */
    private const MAX_DOUBTFUL = 3;

    /** @var array<int, int> event => the signed amount the balances prove */
    public private(set) array $amounts = [];

    /** @var array<int, int> event => the balance printed on it, where that proved something */
    public private(set) array $balances = [];

    /** @var list<int> events that don't agree with the balances around them */
    public private(set) array $contradicted = [];

    /** @var list<int> events that come after the last printed balance */
    public private(set) array $unchecked = [];

    /** @var list<int> events up to the first printed balance, when the statement has no opening one */
    public private(set) array $leading = [];

    /** Whether a balance printed on a row proved anything, not only the closing one. */
    public private(set) bool $runs = false;

    /** The balance after the last row; null when rows follow the last one printed. */
    public private(set) ?int $closing = null;

    /** @var list<int> events waiting for a balance that proves them */
    private array $held = [];

    /** @var list<array{position: int, balance: int}> printed balances, and how many held events each comes after */
    private array $anchors = [];

    /** How many held events come before the first balance known; null while there is none. */
    private ?int $firstBalance = null;

    /**
     * Read the rows oldest first, though some banks list the newest first. When all
     * have one date, the order that proves more of them is the right one.
     *
     * @param  list<StatementEvent>  $events
     */
    public static function of(array $events): self
    {
        $dates = array_column(array_filter($events, static fn (array $event): bool => ! $event['undated'] && ! $event['isBalance']), 'date');
        $dates = array_values(array_filter($dates));
        $order = $dates === [] ? 0 : $dates[0] <=> $dates[count($dates) - 1];

        if ($order < 0) {
            return new self($events);
        }

        $up = new self(array_reverse($events, preserve_keys: true));

        if ($order > 0) {
            return $up;
        }

        $down = new self($events);

        return count($up->amounts) > count($down->amounts) ? $up : $down;
    }

    /**
     * @param  array<int, StatementEvent>  $events  oldest first
     */
    private function __construct(private readonly array $events)
    {
        foreach ($events as $i => $event) {
            if ($event['isBalance']) {
                $this->balanceRow($event);
            } else {
                $this->row($i, $event);
            }
        }

        $last = $this->anchors === [] ? null : $this->anchors[count($this->anchors) - 1];
        $after = array_slice($this->held, $last['position'] ?? 0);

        // The totals and the small print below the table have amounts too.
        if (array_all($after, fn (int $i): bool => $this->events[$i]['isTotal'] || ! $this->events[$i]['inColumn'])) {
            $this->held = array_slice($this->held, 0, $last['position'] ?? 0);
            $this->closing = $last['balance'] ?? null;
        }

        $this->giveUp(count($this->held), $last['position'] ?? 0);
    }

    /**
     * An opening, carried forward or closing balance: no transaction, but the rows
     * before it must lead to it and the ones after it start from it.
     *
     * @param  StatementEvent  $event
     */
    private function balanceRow(array $event): void
    {
        if ($event['tokens'] === []) {
            return;
        }

        $balance = $event['tokens'][count($event['tokens']) - 1];

        if (! $this->settle($balance, null)) {
            $this->giveUp(count($this->held), count($this->held));
            $this->startFrom($balance['cents']);
        }
    }

    /**
     * @param  StatementEvent  $event
     */
    private function row(int $i, array $event): void
    {
        $tokens = $event['tokens'];
        $this->held[] = $i;

        // With an amount on the row that can't be read, the number left is the
        // balance as likely as not: it proves nothing here, but later rows may.
        if (count($tokens) < ($event['unreadMoney'] ? 1 : 2)) {
            return;
        }

        $balance = $tokens[count($tokens) - 1];

        if ($this->settle($balance, $i)) {
            $this->runs = true;
            $this->balances[$i] = $balance['cents'];
        } elseif (! $event['isTotal']) {
            $this->firstBalance ??= count($this->held);
            $this->anchors = array_slice([...$this->anchors, ['position' => count($this->held), 'balance' => $balance['cents']]], -self::MAX_ANCHORS);
        }
    }

    /**
     * Prove the held rows up to this balance, from the nearest earlier one they
     * add up from. The rows before that one don't agree with the figures.
     *
     * @param  MoneyToken  $balance
     * @param  int|null  $last  the row the balance is printed on, if it is on one
     */
    private function settle(array $balance, ?int $last): bool
    {
        foreach (array_reverse($this->anchors) as $anchor) {
            $amounts = $this->prove(array_slice($this->held, $anchor['position']), $balance['cents'] - $anchor['balance'], $balance['right'], $last);

            if ($amounts !== null) {
                $this->amounts += $amounts;
                $this->giveUp($anchor['position'], $anchor['position']);
                $this->startFrom($balance['cents']);

                return true;
            }
        }

        return false;
    }

    private function startFrom(int $balance): void
    {
        $this->held = [];
        $this->anchors = [['position' => 0, 'balance' => $balance]];
        $this->firstBalance = 0;
    }

    /**
     * @param  list<int>  $rows
     * @param  int  $balanceColumn  where the balance ends on its line
     * @return array<int, int>|null
     */
    private function prove(array $rows, int $step, int $balanceColumn, ?int $last): ?array
    {
        $doubtful = array_values(array_filter($rows, fn (int $i): bool => $i !== $last && $this->isDoubtful($i)));

        foreach ($this->waysToLeaveOut($doubtful) as $leftOut) {
            $kept = array_values(array_diff($rows, $leftOut));
            $candidates = [];

            // Only notes and totals between two equal balances.
            if ($kept === [] && $step === 0) {
                return [];
            }

            foreach ($kept as $i) {
                $tokens = $this->events[$i]['tokens'];

                // A number that stands in the balance column is never the amount.
                if ($i === $last || (count($tokens) > 1 && abs($tokens[count($tokens) - 1]['right'] - $balanceColumn) <= self::COLUMN_WIDTH)) {
                    array_pop($tokens);
                }

                if ($tokens === [] || $this->events[$i]['unreadMoney']) {
                    continue 2;
                }

                $candidates[] = $tokens;
            }

            $amounts = BalanceSolver::solve($candidates, $step);

            if ($amounts !== null) {
                return array_combine($kept, $amounts);
            }
        }

        return null;
    }

    /**
     * @param  list<int>  $doubtful
     * @return list<list<int>> fewest first
     */
    private function waysToLeaveOut(array $doubtful): array
    {
        if (count($doubtful) > self::MAX_DOUBTFUL) {
            return [[], $doubtful];
        }

        $ways = [[]];

        foreach ($doubtful as $i) {
            $ways = [...$ways, ...array_map(static fn (array $way): array => [...$way, $i], $ways)];
        }

        usort($ways, static fn (array $a, array $b): int => count($a) <=> count($b));

        return $ways;
    }

    private function isDoubtful(int $i): bool
    {
        return $this->events[$i]['undated'] || $this->events[$i]['isTotal'];
    }

    /**
     * Stop waiting for a balance that proves the first held rows.
     *
     * @param  int  $balanceAfter  how many of them have a printed balance after them
     */
    private function giveUp(int $count, int $balanceAfter): void
    {
        foreach (array_slice($this->held, 0, $count) as $position => $i) {
            if ($this->events[$i]['isTotal']) {
                continue;
            }

            if ($this->firstBalance !== null && $position < $this->firstBalance) {
                $this->leading[] = $i;
            } elseif ($this->firstBalance !== null && $position < $balanceAfter) {
                $this->contradicted[] = $i;
            } else {
                $this->unchecked[] = $i;
            }
        }
    }
}
