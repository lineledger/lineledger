<?php

namespace App\Services\Inventory;

use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Inventory\StockInUseException;
use App\Models\Item;
use App\Models\StockMovement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Weighted-average costing. The stock of an item is one pool with a quantity
 * and a value, both the sum of its movements still in effect:
 *   On receipt:  the pool grows by the quantity and by exactly what it cost.
 *   On issue:    cost = value × quantity sold ÷ quantity on hand. Selling
 *                everything takes everything, so nothing is left behind.
 *
 * The average (value ÷ quantity) is only shown, rounded to a cent, in
 * `unit_cost_cents_cached`; costs are never computed from it. The cached
 * quantity and average are derived from the movements after every write, so a
 * reversal or a delete leaves them as if the movement had never been there.
 */
class WeightedAverageCostingService implements InventoryCostingService
{
    /** Quantities are kept to four decimals; anything below is float noise. */
    private const EPSILON = 0.00001;

    public function __construct(protected StockValuation $valuation) {}

    public function recordReceipt(Item $item, string $qty, int $unitCostCents, MovementContext $ctx, ?int $totalCostCents = null): StockMovement
    {
        if ((float) $qty <= 0) {
            throw new RuntimeException('Receipt qty must be positive.');
        }

        return DB::transaction(function () use ($item, $qty, $unitCostCents, $ctx, $totalCostCents) {
            $item->refresh();

            $movement = $this->write($item, $qty, $unitCostCents, $totalCostCents ?? (int) round((float) $qty * $unitCostCents), $ctx);

            $this->recomputeItemFromMovements($item);

            return $movement;
        });
    }

    public function recordIssue(Item $item, string $qty, MovementContext $ctx): array
    {
        if ((float) $qty <= 0) {
            throw new RuntimeException('Issue qty must be positive.');
        }

        return DB::transaction(function () use ($item, $qty, $ctx) {
            $item->refresh();

            ['qty' => $available, 'value_cents' => $value] = $this->valuation->ofMovements((int) $item->id);
            $issueQty = (float) $qty;

            if ($issueQty - $available > self::EPSILON) {
                throw InsufficientStockException::for($item, $qty, (string) $item->qty_on_hand_cached);
            }

            // Never below zero: an older organization's stock can be worth less
            // than nothing on paper, and a sale must not credit its cost.
            $costCents = max(0, $available - $issueQty <= self::EPSILON ? $value : (int) round($value * $issueQty / $available));

            $movement = $this->write($item, '-'.ltrim($qty, '-'), (int) round($costCents / $issueQty), -$costCents, $ctx);

            $this->recomputeItemFromMovements($item);

            return ['movement' => $movement, 'cost_cents' => $costCents];
        });
    }

    public function reverse(StockMovement $movement, ?MovementContext $ctx = null): StockMovement
    {
        if ($movement->reversal_of_movement_id !== null) {
            throw new RuntimeException("Cannot reverse a reversing movement (id {$movement->id}).");
        }

        return DB::transaction(function () use ($movement, $ctx) {
            $item = Item::withoutGlobalScopes()->findOrFail($movement->item_id);

            $this->ensureEnoughLeft($item, (float) $movement->qty_change);

            $reversal = $this->writeReversal($movement, $ctx);

            $this->recomputeItemFromMovements($item);

            return $reversal;
        });
    }

    /**
     * The units on hand are all alike, so a document can take its own back as
     * long as enough are left. What it changes is the cost of those that were
     * sold meanwhile, and their sales stay posted as they are: the units still
     * on hand are revalued at what they cost now, and the rest of the
     * difference is written off to cost of goods sold.
     *
     * Receive 10 at $10, sell 5, correct the price to $12: the 5 left are worth
     * $60, and the $10 the sold ones cost more goes to cost of goods sold.
     */
    public function replaceReceipts(Item $item, Collection $received, array $receipts, ?MovementContext $ctx = null): void
    {
        DB::transaction(function () use ($item, $received, $receipts, $ctx): void {
            $item->refresh();

            $oldQty = 0.0;
            $oldCost = 0;
            foreach ($received as $movement) {
                if ((float) $movement->qty_change > 0) {
                    $oldQty += (float) $movement->qty_change;
                    $oldCost += (int) $movement->total_cost_cents;
                }
            }

            $newQty = array_sum(array_map(static fn (StockReceipt $receipt): float => (float) $receipt->qty, $receipts));
            $newCost = array_sum(array_map(static fn (StockReceipt $receipt): int => $receipt->totalCostCents, $receipts));

            $this->ensureEnoughLeft($item, $oldQty - $newQty);

            $before = $this->valuation->ofMovements((int) $item->id);
            $left = $oldQty > 0 ? $this->unitsLeft($received) : 0.0;

            foreach ($received as $movement) {
                $this->writeReversal($movement, $ctx);
            }

            foreach ($receipts as $receipt) {
                $this->write($item, $receipt->qty, $receipt->unitCostCents(), $receipt->totalCostCents, $receipt->context);
            }

            $target = $this->valueAfter($before, $left, $oldQty, $oldCost, $newQty, $newCost);
            $correction = $target === null ? 0 : $target - $this->valuation->ofMovements((int) $item->id)['value_cents'];

            if ($correction !== 0) {
                $this->write($item, '0', 0, $correction, $this->correctionContext($received, $receipts, $ctx));
            }

            $this->recomputeItemFromMovements($item);
        });
    }

    public function projectedOnHandAfterIssues(Item $item, string $totalIssueQty): string
    {
        return bcsub((string) $item->qty_on_hand_cached, $totalIssueQty, 4);
    }

    /**
     * Derive the cached quantity and average from the movements still in
     * effect. With nothing on hand, the average stays at the last cost.
     */
    public function recomputeItemFromMovements(Item $item): void
    {
        ['qty' => $qty, 'value_cents' => $value] = $this->valuation->ofMovements((int) $item->id);

        $item->forceFill([
            'qty_on_hand_cached' => $qty,
            'unit_cost_cents_cached' => $qty > self::EPSILON
                ? max(0, (int) round($value / $qty))
                : (int) StockMovement::withoutGlobalScopes()->inEffect('item_id', (int) $item->id)->where('qty_change', '!=', 0)->orderByDesc('id')->value('unit_cost_cents'),
        ])->save();
    }

    /**
     * What the stock on hand should be worth once a document's receipts are
     * replaced, or null when the replacement alone gets it right because none
     * of the units have been sold.
     *
     * What was on hand is split into the document's own units, at what they
     * cost, and everybody else's. The units sold meanwhile come out of what
     * the document brings in now, and out of the others' once that runs out.
     *
     * @param  array{qty: float, value_cents: int}  $before  on hand before the replacement
     * @param  float  $left  units of the old receipts still on hand
     */
    private function valueAfter(array $before, float $left, float $oldQty, int $oldCost, float $newQty, int $newCost): ?int
    {
        // Nothing of its own to take back, only a correction left by an earlier
        // edit that dropped the item: that cost stands.
        if ($oldQty <= self::EPSILON) {
            return $before['value_cents'] + $newCost;
        }

        $sold = $oldQty - $left;

        if ($sold <= self::EPSILON) {
            return null;
        }

        $qty = $before['qty'] - $oldQty + $newQty;

        if ($qty <= self::EPSILON) {
            return 0;
        }

        $ownQty = max(0.0, $newQty - $sold);
        $value = $ownQty > self::EPSILON ? $ownQty * $newCost / $newQty : 0.0;

        $othersQty = $before['qty'] - $left;

        if ($othersQty > self::EPSILON) {
            $value += ($before['value_cents'] - $left * $oldCost / $oldQty) * max(0.0, $qty - $ownQty) / $othersQty;
        }

        return (int) round($value);
    }

    /**
     * How many of the units these receipts brought in are still on hand. Each
     * sale since took its units from the whole pool, so from these in
     * proportion. Walks the item's movements in the order they were posted,
     * which is the order they were costed in, from the document's first receipt:
     * after an edit, that is the one its units were first sold from.
     *
     * @param  Collection<int, StockMovement>  $received
     */
    private function unitsLeft(Collection $received): float
    {
        $entryId = $received->first()?->journal_entry_id;
        $itemId = (int) $received->first()?->item_id;

        $pool = 0.0;
        $left = 0.0;
        /** @var array<int, true> $own */
        $own = [];
        /** @var array<int, float> $taken units of ours each sale took */
        $taken = [];
        /** @var array<int, true> $undone */
        $undone = [];

        $movements = StockMovement::withoutGlobalScopes()
            ->where('item_id', $itemId)
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'qty_change', 'journal_entry_id', 'reversal_of_movement_id']);

        foreach ($movements as $movement) {
            $id = (int) $movement->id;
            $qty = (float) $movement->qty_change;
            $undoes = $movement->reversal_of_movement_id !== null ? (int) $movement->reversal_of_movement_id : null;

            // Older versions could undo the same sale twice; only one counts.
            if ($undoes !== null && isset($undone[$undoes])) {
                continue;
            }

            if ($undoes !== null) {
                $undone[$undoes] = true;
            }

            if ($undoes === null && $qty > 0 && $movement->journal_entry_id !== null && (int) $movement->journal_entry_id === (int) $entryId) {
                $own[$id] = true;
                $left += $qty;
            } elseif ($undoes !== null && isset($own[$undoes])) {
                // An edit takes its receipt back and records it again right
                // after, so this can be below zero until the next line.
                $left += $qty;
            } else {
                $left = max(0.0, min($left, $pool));

                if ($undoes === null && $qty < 0) {
                    $taken[$id] = $pool > self::EPSILON ? $left * min(1.0, -$qty / $pool) : $left;
                    $left -= $taken[$id];
                } elseif ($undoes !== null) {
                    $left += $taken[$undoes] ?? 0.0;
                }
            }

            $pool += $qty;
        }

        return max(0.0, min($left, $pool));
    }

    /**
     * Refuse to take back more than is on hand.
     *
     * @throws StockInUseException
     */
    private function ensureEnoughLeft(Item $item, float $takenBack): void
    {
        if ($takenBack <= self::EPSILON) {
            return;
        }

        $onHand = $this->valuation->ofMovements((int) $item->id)['qty'];

        if ($takenBack - $onHand > self::EPSILON) {
            throw StockInUseException::notEnoughLeft($item, $takenBack, $onHand);
        }
    }

    private function write(Item $item, string $qty, int $unitCostCents, int $totalCostCents, MovementContext $ctx): StockMovement
    {
        return StockMovement::create([
            'company_id' => $item->company_id,
            'item_id' => $item->id,
            'movement_date' => $ctx->movementDate->toDateString(),
            'qty_change' => $qty,
            'unit_cost_cents' => $unitCostCents,
            'total_cost_cents' => $totalCostCents,
            'source_type' => $ctx->sourceType,
            'source_id' => $ctx->sourceId,
            'source_line_id' => $ctx->sourceLineId,
            'journal_entry_id' => $ctx->journalEntryId,
            'notes' => $ctx->notes,
        ]);
    }

    private function writeReversal(StockMovement $movement, ?MovementContext $ctx): StockMovement
    {
        // Undoing the same movement twice would count its stock twice.
        if (StockMovement::withoutGlobalScopes()->where('item_id', $movement->item_id)->where('reversal_of_movement_id', $movement->id)->exists()) {
            throw new RuntimeException("Movement {$movement->id} has already been reversed.");
        }

        return StockMovement::create([
            'company_id' => $movement->company_id,
            'item_id' => $movement->item_id,
            'movement_date' => $ctx?->movementDate?->toDateString() ?? $movement->movement_date->toDateString(),
            'qty_change' => bcmul((string) $movement->qty_change, '-1', 4),
            'unit_cost_cents' => $movement->unit_cost_cents,
            'total_cost_cents' => -$movement->total_cost_cents,
            'source_type' => $ctx?->sourceType ?? $movement->source_type,
            'source_id' => $ctx?->sourceId ?? $movement->source_id,
            'source_line_id' => $ctx?->sourceLineId ?? $movement->source_line_id,
            'journal_entry_id' => $ctx?->journalEntryId ?? $movement->journal_entry_id,
            'reversal_of_movement_id' => $movement->id,
            'notes' => $ctx?->notes ?? "Reversal of movement {$movement->id}",
        ]);
    }

    /**
     * Where the cost of units already sold is booked: on the document's entry,
     * dated like what replaces the receipt, or like the void that took it back.
     *
     * @param  Collection<int, StockMovement>  $received
     * @param  list<StockReceipt>  $receipts
     */
    private function correctionContext(Collection $received, array $receipts, ?MovementContext $ctx): MovementContext
    {
        $first = $received->first();
        $from = $receipts[0]->context ?? $ctx;

        return new MovementContext(
            movementDate: $from->movementDate ?? $first->movement_date,
            sourceType: $first->source_type,
            sourceId: $first->source_id,
            journalEntryId: $first->journal_entry_id,
            notes: trim(($from->notes ?? $first->notes ?? '').' (cost of units already sold)'),
        );
    }
}
