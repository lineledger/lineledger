<?php

namespace App\Services\Inventory;

/**
 * The stock of one item under weighted average: how much there is, and what it
 * is worth, worked out from its movements in the order they were posted.
 *
 *   - A receipt counts at what its document says now, from where the document
 *     was first posted. One that was taken back never happened.
 *   - A sale takes its share of everything on hand at that moment. When its
 *     document is voided or changed, the units come back then, at their cost.
 *   - Units sold before anything covered them (the bill they came from was
 *     voided) come out of what is received next.
 *
 * The value is therefore always made of what real receipts cost: never below
 * zero, nothing when nothing is on hand, and the same in whichever order bills
 * were corrected or voided. The cost a sale was posted at isn't read, so the
 * distorted averages of older versions don't carry over. What an edit or a void
 * changes beyond its own amounts is a correction the caller books
 * ({@see WeightedAverageCostingService}).
 */
final class WeightedAveragePool
{
    /** Quantities are kept to four decimals; anything below is float noise. */
    private const EPSILON = 0.00001;

    private float $qty = 0.0;

    private int $value = 0;

    /** @var array<int, float> units each sale still waits for, by movement id */
    private array $owed = [];

    /** @var array<int, int> what the units each sale did get cost, by movement id */
    private array $costs = [];

    /** @var array<int, array{float, int}> quantity and cost each sale was posted at, by movement id */
    private array $posted = [];

    private function __construct() {}

    /**
     * @param  iterable<object>  $movements  every movement of one item, oldest first, with id, qty_change, total_cost_cents, journal_entry_id and reversal_of_movement_id
     */
    public static function of(iterable $movements): self
    {
        $rows = [];
        $undone = [];

        foreach ($movements as $row) {
            $undoes = $row->reversal_of_movement_id === null ? null : (int) $row->reversal_of_movement_id;

            // Older versions could undo the same sale twice; only one counts.
            if ($undoes !== null && isset($undone[$undoes])) {
                continue;
            }

            if ($undoes !== null) {
                $undone[$undoes] = true;
            }

            $rows[] = [(int) $row->id, round((float) $row->qty_change, 4), (int) $row->total_cost_cents, $undoes, (int) $row->journal_entry_id];
        }

        // An edited document's receipt takes the place of the first one it replaced.
        $placeOf = [];
        $receipts = [];

        foreach ($rows as [$id, $qty, $cost, $undoes, $entryId]) {
            if ($undoes !== null || $qty <= 0) {
                continue;
            }

            if (isset($undone[$id])) {
                $placeOf[$entryId] ??= $id;
            } else {
                $receipts[$entryId !== 0 ? $placeOf[$entryId] ?? $id : $id][] = [$qty, $cost];
            }
        }

        $pool = new self;

        foreach ($rows as [$id, $qty, $cost, $undoes]) {
            foreach ($undoes === null && $qty > 0 ? $receipts[$id] ?? [] : [] as [$received, $paid]) {
                $pool->receive($received, $paid);
            }

            if ($undoes === null && $qty < 0) {
                $pool->issue($id, -$qty, -$cost);
            } elseif ($undoes !== null && $qty > 0) {
                $pool->return($undoes);
            }
        }

        return $pool;
    }

    /** Below zero only in books from an older version, which allowed it. */
    public function qty(): float
    {
        return round($this->qty - array_sum($this->owed), 4);
    }

    /**
     * What the stock on hand cost. Below zero units, less what the missing
     * ones were sold at: that is what the ledger is short by until they are
     * bought.
     */
    public function valueCents(): int
    {
        $missing = 0.0;

        foreach ($this->owed as $id => $owed) {
            [$qty, $cost] = $this->posted[$id];
            $missing += $cost * $owed / $qty;
        }

        return $this->value - (int) round($missing);
    }

    /**
     * The cost of the next units sold: their share of the value on hand, and
     * all of it for the last ones, so nothing is left behind.
     */
    public function costOf(float $qty): int
    {
        return $this->qty - $qty <= self::EPSILON ? $this->value : (int) round($this->value * $qty / $this->qty);
    }

    /** What the units of one sale, by movement id, cost. */
    public function costOfSale(int $id): int
    {
        return $this->costs[$id] ?? 0;
    }

    private function receive(float $qty, int $cost): void
    {
        foreach ($this->owed as $id => $owed) {
            $filled = min($owed, $qty);
            $share = $qty - $filled <= self::EPSILON ? $cost : (int) round($cost * $filled / $qty);

            $this->costs[$id] += $share;
            $this->owed[$id] = round($owed - $filled, 4);
            $qty = round($qty - $filled, 4);
            $cost -= $share;

            if ($this->owed[$id] <= self::EPSILON) {
                unset($this->owed[$id]);
            }

            if ($qty <= self::EPSILON) {
                return;
            }
        }

        $this->qty = round($this->qty + $qty, 4);
        $this->value += $cost;
    }

    private function issue(int $id, float $qty, int $postedCost): void
    {
        $taken = min($qty, $this->qty);
        $cost = $taken > self::EPSILON ? $this->costOf($taken) : 0;

        $this->posted[$id] = [$qty, $postedCost];
        $this->costs[$id] = $cost;
        $this->qty = round($this->qty - $taken, 4);
        $this->value -= $cost;

        if ($qty - $taken > self::EPSILON) {
            $this->owed[$id] = round($qty - $taken, 4);
        }
    }

    /** A sale's units come back: the ones it got, at what they cost. */
    private function return(int $id): void
    {
        $qty = round(($this->posted[$id][0] ?? 0.0) - ($this->owed[$id] ?? 0.0), 4);
        unset($this->owed[$id]);

        if ($qty > self::EPSILON) {
            $this->receive($qty, $this->costs[$id]);
        }
    }
}
