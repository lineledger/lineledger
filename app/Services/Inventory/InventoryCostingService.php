<?php

namespace App\Services\Inventory;

use App\Exceptions\Inventory\StockInUseException;
use App\Models\Item;
use App\Models\StockMovement;
use Illuminate\Support\Collection;

interface InventoryCostingService
{
    /**
     * Record an inbound stock receipt at the given unit cost.
     * Updates cached on-hand and avg-cost on the item.
     *
     * Pass what the ledger was charged as $totalCostCents when it isn't
     * quantity × unit cost to the cent (3 units for $10.00): the stock is then
     * worth exactly that, and the unit cost is only shown.
     */
    public function recordReceipt(Item $item, string $qty, int $unitCostCents, MovementContext $ctx, ?int $totalCostCents = null): StockMovement;

    /**
     * Record an outbound stock issue. Throws InsufficientStockException if qty exceeds on-hand.
     *
     * @return array{movement: StockMovement, cost_cents: int}
     */
    public function recordIssue(Item $item, string $qty, MovementContext $ctx): array;

    /**
     * Write a reversing movement (and restore FIFO layers, if applicable). A
     * movement is undone once: one that is itself a reversal, or already has
     * one, is refused.
     *
     * @throws StockInUseException the movement brought in stock that has since gone
     */
    public function reverse(StockMovement $movement, ?MovementContext $ctx = null): StockMovement;

    /**
     * Take back what a document moved of an item and record what it receives
     * instead: nothing, when it is voided or sells something else now.
     *
     * Units sold since can turn out to have cost something else. Weighted
     * average writes that difference as a movement with a cost and no quantity,
     * which the caller books to cost of goods sold ({@see DocumentStock::correctionLines()}).
     * FIFO refuses instead, unless the difference is only conversion rounding.
     *
     * @param  Collection<int, StockMovement>  $movements  the document's movements of the item to take back, still in effect
     * @param  list<StockReceipt>  $receipts
     * @param  MovementContext  $correction  where that difference is written
     * @param  MovementContext|null  $reversal  how the movements taken back are dated and described, when not like themselves
     * @param  int  $roundingCents  how far a receipt's cost can move because the document is converted from another currency
     *
     * @throws StockInUseException
     */
    public function replace(Item $item, Collection $movements, array $receipts, MovementContext $correction, ?MovementContext $reversal = null, int $roundingCents = 0): void;

    /**
     * Predict whether `recordIssue` would succeed for the given qty, without writing.
     */
    public function projectedOnHandAfterIssues(Item $item, string $totalIssueQty): string;
}
