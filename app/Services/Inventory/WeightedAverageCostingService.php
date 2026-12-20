<?php

namespace App\Services\Inventory;

use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Inventory\StockInUseException;
use App\Models\Item;
use App\Models\StockMovement;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Weighted-average costing: everything on hand of an item is one pool, and a
 * unit sold costs the pool's average. {@see WeightedAveragePool} works out the
 * quantity and the value from the item's movements; this writes them.
 *
 * Every write keeps one rule: the ledger moves by exactly what the value of the
 * pool moves by. A purchase or a sale does so by itself. An edit or a void can
 * change what units sold since should have cost; their sales stay as posted,
 * and the difference is written as a movement with a cost and no quantity,
 * which the document books to cost of goods sold.
 *
 * Receive 10 at $10, sell 5, correct the price to $12: the 5 left are worth
 * $60, and the $10 the sold ones cost more goes to cost of goods sold.
 *
 * The average is only shown, rounded to a cent, in `unit_cost_cents_cached`;
 * costs are never computed from it.
 */
class WeightedAverageCostingService implements InventoryCostingService
{
    /** Quantities are kept to four decimals; anything below is float noise. */
    private const EPSILON = 0.00001;

    public function __construct(protected StockValuation $valuation) {}

    public function recordReceipt(Item $item, string $qty, int $unitCostCents, MovementContext $ctx, ?int $totalCostCents = null): StockMovement
    {
        if ((float) $qty <= 0) {
            throw new RuntimeException(__('Receipt qty must be positive.'));
        }

        return $this->write($item, $ctx, fn (): array => [
            $this->movement($item, $qty, $unitCostCents, $totalCostCents ?? (int) round((float) $qty * $unitCostCents), $ctx),
        ])[0];
    }

    public function recordIssue(Item $item, string $qty, MovementContext $ctx): array
    {
        if ((float) $qty <= 0) {
            throw new RuntimeException(__('Issue qty must be positive.'));
        }

        return DB::transaction(function () use ($item, $qty, $ctx) {
            $pool = $this->valuation->pool((int) $item->id);
            $issueQty = (float) $qty;

            if ($issueQty - $pool->qty() > self::EPSILON) {
                throw InsufficientStockException::for($item, $qty, (string) $item->fresh()->qty_on_hand_cached);
            }

            $costCents = $pool->costOf($issueQty);

            [$movement] = $this->write($item, $ctx, fn (): array => [
                $this->movement($item, '-'.ltrim($qty, '-'), (int) round($costCents / $issueQty), -$costCents, $ctx),
            ]);

            return ['movement' => $movement, 'cost_cents' => $costCents];
        });
    }

    public function reverse(StockMovement $movement, ?MovementContext $ctx = null): StockMovement
    {
        if ($movement->reversal_of_movement_id !== null) {
            throw new RuntimeException(__('Cannot reverse a reversing movement (id :id).', ['id' => $movement->id]));
        }

        return DB::transaction(function () use ($movement, $ctx) {
            $item = Item::withoutGlobalScopes()->findOrFail($movement->item_id);

            $this->ensureEnoughLeft($item, (float) $movement->qty_change);

            return $this->write($item, $ctx ?? $this->contextOf($movement), fn (): array => [$movement->writeReversal($ctx)], $this->oldMiscost([$movement]))[0];
        });
    }

    /**
     * The units on hand are all alike, so a document can take its own back as
     * long as enough are left, whoever bought them.
     */
    public function replace(Item $item, Collection $movements, array $receipts, MovementContext $correction, ?MovementContext $reversal = null, int $roundingCents = 0): void
    {
        DB::transaction(function () use ($item, $movements, $receipts, $correction, $reversal): void {
            $takenBack = $movements->sum(fn (StockMovement $m): float => (float) $m->qty_change)
                - array_sum(array_map(static fn (StockReceipt $receipt): float => (float) $receipt->qty, $receipts));

            $this->ensureEnoughLeft($item, $takenBack);

            $this->write($item, $correction, fn (): array => [
                ...$movements->map(fn (StockMovement $m): StockMovement => $m->writeReversal($reversal))->values()->all(),
                ...array_map(fn (StockReceipt $receipt): StockMovement => $this->movement($item, $receipt->qty, $receipt->unitCostCents(), $receipt->totalCostCents, $receipt->context), $receipts),
            ], $this->oldMiscost($movements));
        });
    }

    public function projectedOnHandAfterIssues(Item $item, string $totalIssueQty): string
    {
        return bcsub((string) $item->qty_on_hand_cached, $totalIssueQty, 4);
    }

    /**
     * Show the quantity and average the movements come to. With nothing on
     * hand, the average stays at the last cost.
     */
    public function recomputeItemFromMovements(Item $item): void
    {
        $this->showPool($item, $this->valuation->pool((int) $item->id));
    }

    /**
     * Write movements, and beside them what they change the cost of units
     * already sold by: the difference between what the pool's value moved by
     * and what the movements themselves cost.
     *
     * @param  Closure(): non-empty-list<StockMovement>  $movements
     * @param  int  $miscost  {@see oldMiscost()} of the movements taken back
     * @return non-empty-list<StockMovement>
     */
    private function write(Item $item, MovementContext $correction, Closure $movements, int $miscost = 0): array
    {
        return DB::transaction(function () use ($item, $correction, $movements, $miscost): array {
            $before = $this->valuation->pool((int) $item->id)->valueCents();

            $written = $movements();

            $pool = $this->valuation->pool((int) $item->id);
            $cost = $pool->valueCents() - $before - array_sum(array_map(static fn (StockMovement $m): int => $m->total_cost_cents, $written)) + $miscost;

            if ($cost !== 0) {
                $this->movement($item, '0', 0, $cost, new MovementContext(
                    $correction->movementDate,
                    $correction->sourceType,
                    $correction->sourceId,
                    null,
                    $correction->journalEntryId,
                    trim($correction->notes.' (cost of units already sold)'),
                    $correction->accounts,
                ));
            }

            $this->showPool($item, $pool);

            return $written;
        });
    }

    /**
     * What older versions posted too much for these sales: they went by an
     * average rounded to a cent, or distorted by an edit. Taking such a sale
     * back takes that back with it, so it is no cost of other units sold.
     *
     * @param  iterable<StockMovement>  $movements
     */
    private function oldMiscost(iterable $movements): int
    {
        $cents = 0;

        foreach ($movements as $movement) {
            if ((float) $movement->qty_change < 0 && $movement->accounts() === null) {
                $then = $this->valuation->pool((int) $movement->item_id, (int) $movement->id);
                $cents += -$movement->total_cost_cents - $then->costOfSale((int) $movement->id);
            }
        }

        return $cents;
    }

    private function showPool(Item $item, WeightedAveragePool $pool): void
    {
        $item->refresh()->forceFill([
            'qty_on_hand_cached' => $pool->qty(),
            'unit_cost_cents_cached' => $pool->qty() > self::EPSILON
                ? max(0, (int) round($pool->valueCents() / $pool->qty()))
                : (int) StockMovement::withoutGlobalScopes()->inEffect('item_id', (int) $item->id)->where('qty_change', '!=', 0)->orderByDesc('id')->value('unit_cost_cents'),
        ])->save();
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

        $onHand = $this->valuation->pool((int) $item->id)->qty();

        if ($takenBack - $onHand > self::EPSILON) {
            throw StockInUseException::notEnoughLeft($item, $takenBack, $onHand);
        }
    }

    private function movement(Item $item, string $qty, int $unitCostCents, int $totalCostCents, MovementContext $ctx): StockMovement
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
            'inventory_account_id' => $ctx->accounts?->inventory ?: null,
            'cogs_account_id' => $ctx->accounts?->cogs ?: null,
            'notes' => $ctx->notes,
        ]);
    }

    private function contextOf(StockMovement $movement): MovementContext
    {
        return new MovementContext($movement->movement_date, $movement->source_type, $movement->source_id, null, $movement->journal_entry_id, $movement->notes, $movement->accounts());
    }
}
