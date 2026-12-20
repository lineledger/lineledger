<?php

namespace App\Services\Inventory;

use App\Models\Item;

/**
 * What one line of a document brings into stock: how many, and exactly what
 * the ledger was charged for them.
 */
final readonly class StockReceipt
{
    /**
     * @param  int|null  $roundedUnitCostCents  the unit cost a version before 1.6.0 stored for this line, to recognize a receipt it wrote
     */
    public function __construct(
        public Item $item,
        public string $qty,
        public int $totalCostCents,
        public MovementContext $context,
        public ?int $roundedUnitCostCents = null,
    ) {}

    /** The cost of one unit, rounded to a cent: for display, never to value the stock. */
    public function unitCostCents(): int
    {
        return (int) round($this->totalCostCents / (float) $this->qty);
    }
}
