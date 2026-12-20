<?php

namespace App\Services\Reporting;

use App\Models\Company;
use App\Models\Item;
use App\Services\Inventory\StockValuation;
use Illuminate\Support\Collection;

/**
 * Pure read service for Inventory reports. Stock status reads the cached
 * quantities on inventory items; valuation comes from {@see StockValuation},
 * which agrees with the ledger to the cent under both costing methods.
 *
 * Valuation is "as of now" — historical point-in-time valuation would require
 * replaying stock movements with FIFO-layer reconstruction and is deferred.
 * Stock movements carry no class/location, so by-location inventory is also
 * out of scope (see the Phase 2 plan).
 */
class InventoryReportBuilder
{
    public function __construct(private readonly StockValuation $valuation) {}

    /**
     * Current on-hand status for every inventory-tracked item.
     *
     * @return Collection<int, array{item_id: int, name: string, sku: ?string, qty_on_hand: float, reorder_point: ?float, unit_cost_cents: int, below_reorder: bool}>
     */
    public function stockStatus(Company $company): Collection
    {
        return Item::query()
            ->where('company_id', $company->id)
            ->where('track_inventory', true)
            ->orderBy('name')
            ->get()
            ->map(function (Item $item): array {
                $qty = (float) $item->qty_on_hand_cached;
                $reorder = $item->reorder_point !== null ? (float) $item->reorder_point : null;

                return [
                    'item_id' => $item->id,
                    'name' => $item->name,
                    'sku' => $item->sku,
                    'qty_on_hand' => $qty,
                    'reorder_point' => $reorder,
                    'unit_cost_cents' => (int) $item->unit_cost_cents_cached,
                    'below_reorder' => $reorder !== null && $qty <= $reorder,
                ];
            })
            ->values();
    }

    /**
     * Current inventory valuation per item, at what the stock on hand cost.
     *
     * @return array{rows: Collection<int, array{item_id: int, name: string, sku: ?string, qty: float, avg_cost_cents: int, value_cents: int}>, total_value_cents: int}
     */
    public function valuationSummary(Company $company): array
    {
        $values = $this->valuation->byItem($company);

        $rows = Item::query()
            ->where('company_id', $company->id)
            ->where('track_inventory', true)
            ->orderBy('name')
            ->get()
            ->map(function (Item $item) use ($values): array {
                ['qty' => $qty, 'value_cents' => $value] = $values[$item->id] ?? ['qty' => 0.0, 'value_cents' => 0];

                return [
                    'item_id' => $item->id,
                    'name' => $item->name,
                    'sku' => $item->sku,
                    'qty' => $qty,
                    'avg_cost_cents' => $qty > 0.0 ? (int) round($value / $qty) : 0,
                    'value_cents' => $value,
                ];
            })
            ->values();

        return [
            'rows' => $rows,
            'total_value_cents' => (int) $rows->sum('value_cents'),
        ];
    }
}
