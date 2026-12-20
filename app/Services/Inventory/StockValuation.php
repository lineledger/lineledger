<?php

namespace App\Services\Inventory;

use App\Enums\CostingMethod;
use App\Models\Company;
use App\Models\StockLayer;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the stock on hand is worth, to the cent, as it was posted to the
 * ledger. The unit cost cached on an item is rounded, so quantity × unit cost
 * is only near it (3 units bought for $10.00 show $3.33 each).
 *
 * FIFO adds up what is left of each layer. Weighted average adds up the cost
 * of every movement still in effect: what was received, less what was sold at
 * the cost it was sold at.
 */
final class StockValuation
{
    /**
     * A layer's remaining value. Layers from before the value was kept are
     * worth quantity × unit cost.
     */
    private const LAYER_VALUE = 'COALESCE(value_remaining_cents, qty_remaining * unit_cost_cents)';

    /**
     * @return array<int, array{qty: float, value_cents: int}> by item id, for every item that ever moved
     */
    public function byItem(Company $company): array
    {
        $rows = match ($company->costing_method) {
            CostingMethod::Fifo => $this->layers(StockLayer::withoutGlobalScopes()->where('company_id', $company->id)),
            default => $this->movements(StockMovement::withoutGlobalScopes()->inEffect('company_id', (int) $company->id)),
        };

        $values = [];

        foreach ($rows->addSelect('item_id')->groupBy('item_id')->toBase()->get() as $row) {
            $values[(int) $row->item_id] = $this->total($row);
        }

        return $values;
    }

    /**
     * @return array{qty: float, value_cents: int}
     */
    public function ofLayers(int $itemId): array
    {
        return $this->total($this->layers(StockLayer::withoutGlobalScopes()->where('item_id', $itemId))->toBase()->first());
    }

    /**
     * @return array{qty: float, value_cents: int}
     */
    public function ofMovements(int $itemId): array
    {
        return $this->total($this->movements(StockMovement::withoutGlobalScopes()->inEffect('item_id', $itemId))->toBase()->first());
    }

    /**
     * @param  Builder<StockLayer>  $layers
     * @return Builder<StockLayer>
     */
    private function layers(Builder $layers): Builder
    {
        return $layers->selectRaw('COALESCE(SUM(qty_remaining), 0) as qty, COALESCE(SUM('.self::LAYER_VALUE.'), 0) as value');
    }

    /**
     * @param  Builder<StockMovement>  $movements
     * @return Builder<StockMovement>
     */
    private function movements(Builder $movements): Builder
    {
        return $movements->selectRaw('COALESCE(SUM(qty_change), 0) as qty, COALESCE(SUM(total_cost_cents), 0) as value');
    }

    /**
     * @return array{qty: float, value_cents: int}
     */
    private function total(?object $row): array
    {
        return [
            'qty' => round((float) ($row->qty ?? 0), 4),
            'value_cents' => (int) round((float) ($row->value ?? 0)),
        ];
    }
}
