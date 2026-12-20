<?php

namespace App\Services\Inventory;

use App\Enums\CostingMethod;
use App\Models\Company;
use App\Models\StockLayer;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * What the stock on hand is worth, to the cent, as it was posted to the
 * ledger. The unit cost cached on an item is rounded, so quantity × unit cost
 * is only near it (3 units bought for $10.00 show $3.33 each).
 *
 * FIFO adds up what is left of each layer. Weighted average goes through the
 * item's movements ({@see WeightedAveragePool}).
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
        return match ($company->costing_method) {
            CostingMethod::Fifo => $this->layersByItem((int) $company->id),
            default => $this->poolsByItem((int) $company->id),
        };
    }

    /**
     * @return array{qty: float, value_cents: int}
     */
    public function ofLayers(int $itemId): array
    {
        return $this->total($this->layers(StockLayer::withoutGlobalScopes()->where('item_id', $itemId))->toBase()->first());
    }

    /**
     * A weighted-average item's stock, for a write that has locked the item:
     * the movements are read with a lock too, which on MySQL shows the ones
     * committed since the transaction began.
     */
    public function pool(int $itemId): WeightedAveragePool
    {
        return WeightedAveragePool::of($this->movements()->where('item_id', $itemId)->lockForUpdate()->get());
    }

    /**
     * The same stock as an older version left it, up to the last movement
     * written before 1.6.0 (those name no account).
     */
    public function poolBeforeUpgrade(int $itemId): WeightedAveragePool
    {
        $last = (int) StockMovement::withoutGlobalScopes()->where('item_id', $itemId)->whereNull('inventory_account_id')->max('id');

        return WeightedAveragePool::of($this->movements()->where('item_id', $itemId)->where('id', '<=', $last)->get());
    }

    /**
     * @return array<int, array{qty: float, value_cents: int}>
     */
    private function layersByItem(int $companyId): array
    {
        $values = [];

        $layers = $this->layers(StockLayer::withoutGlobalScopes()->where('company_id', $companyId))->addSelect('item_id')->groupBy('item_id');

        foreach ($layers->toBase()->get() as $row) {
            $values[(int) $row->item_id] = $this->total($row);
        }

        return $values;
    }

    /**
     * @return array<int, array{qty: float, value_cents: int}>
     */
    private function poolsByItem(int $companyId): array
    {
        $values = [];
        $movements = $this->movements()->where('company_id', $companyId)->reorder('item_id')->orderBy('id')->addSelect('item_id')->cursor();

        // One item's movements at a time, so a long history isn't all in memory.
        foreach ($movements->chunkWhile(static fn ($row, int $key, $ofItem): bool => $row->item_id === $ofItem->last()->item_id) as $ofItem) {
            $pool = WeightedAveragePool::of($ofItem);

            $values[(int) $ofItem->first()->item_id] = ['qty' => $pool->qty(), 'value_cents' => $pool->valueCents()];
        }

        return $values;
    }

    /**
     * @param  Builder<StockLayer>  $layers
     * @return Builder<StockLayer>
     */
    private function layers(Builder $layers): Builder
    {
        return $layers->selectRaw('COALESCE(SUM(qty_remaining), 0) as qty, COALESCE(SUM('.self::LAYER_VALUE.'), 0) as value');
    }

    private function movements(): QueryBuilder
    {
        return StockMovement::withoutGlobalScopes()->toBase()
            ->select(['id', 'qty_change', 'total_cost_cents', 'journal_entry_id', 'reversal_of_movement_id'])
            ->orderBy('id');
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
