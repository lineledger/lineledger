<?php

namespace App\Services\Inventory;

use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Inventory\StockInUseException;
use App\Models\Item;
use App\Models\StockLayer;
use App\Models\StockMovement;
use App\Services\Inventory\Concerns\KeepsValueInItemAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * FIFO costing using a layer table:
 *   On receipt:  create a layer (qty_remaining = qty, value = what it cost).
 *   On issue:    consume oldest layers until qty satisfied, recording each
 *                layer consumption in the movement's consumed_layers JSON. The
 *                last of a layer takes whatever value is left in it, so a layer
 *                that is used up has given back exactly what it cost.
 *   On reverse:  for a receipt, the layer is unwound (refund layer or fail
 *                if partially consumed). For an issue, each consumed layer
 *                gets its quantity and value back.
 */
class FifoCostingService implements InventoryCostingService
{
    use KeepsValueInItemAccount;

    public function __construct(protected StockValuation $valuation) {}

    public function recordReceipt(Item $item, string $qty, int $unitCostCents, MovementContext $ctx, ?int $totalCostCents = null): StockMovement
    {
        if ((float) $qty <= 0) {
            throw new RuntimeException(__('Receipt qty must be positive.'));
        }

        return DB::transaction(function () use ($item, $qty, $unitCostCents, $ctx, $totalCostCents) {
            $item->refresh();

            $movement = $this->addLayer($item, $qty, $unitCostCents, $totalCostCents ?? (int) round((float) $qty * $unitCostCents), $ctx);

            $this->keepInItemAccount($item, [], [], [$movement], $ctx);
            $this->refreshItemCaches($item);

            return $movement;
        });
    }

    public function recordIssue(Item $item, string $qty, MovementContext $ctx): array
    {
        if ((float) $qty <= 0) {
            throw new RuntimeException(__('Issue qty must be positive.'));
        }

        return DB::transaction(function () use ($item, $qty, $ctx) {
            $item->refresh();

            $available = (float) $item->qty_on_hand_cached;
            $issueQty = (float) $qty;

            if ($issueQty - $available > 0.00001) {
                throw InsufficientStockException::for($item, $qty, (string) $item->qty_on_hand_cached);
            }

            $remaining = $issueQty;
            $consumed = [];
            $costCents = 0;

            $layers = StockLayer::query()
                ->where('item_id', $item->id)
                ->where('qty_remaining', '>', 0)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($layers as $layer) {
                if ($remaining <= 0.00001) {
                    break;
                }

                $available = (float) $layer->qty_remaining;
                $take = min($available, $remaining);
                $value = $layer->valueCents();
                $layerCost = $available - $take <= 0.00001 ? $value : (int) round($value * $take / $available);

                $consumed[] = [
                    'layer_id' => $layer->id,
                    'qty' => number_format($take, 4, '.', ''),
                    'unit_cost_cents' => (int) $layer->unit_cost_cents,
                    'cost_cents' => $layerCost,
                ];

                $costCents += $layerCost;
                $remaining -= $take;

                $layer->forceFill([
                    'qty_remaining' => round($available - $take, 4),
                    'value_remaining_cents' => $value - $layerCost,
                ])->save();
            }

            if ($remaining > 0.00001) {
                // Should not happen because qty_on_hand_cached agrees with sum of layers,
                // but guard anyway.
                throw InsufficientStockException::for($item, $qty, (string) $item->qty_on_hand_cached);
            }

            $unitCostAvg = $issueQty > 0 ? (int) round($costCents / $issueQty) : 0;

            $movement = StockMovement::write($item, '-'.ltrim($qty, '-'), $unitCostAvg, -$costCents, $ctx, $consumed);

            $this->keepInItemAccount($item, [], [], [$movement], $ctx);
            $this->refreshItemCaches($item);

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
            $reversal = $this->takeBack($item, $movement, $ctx);

            $this->keepInItemAccount($item, [$movement], [], [], $ctx ?? new MovementContext($movement->movement_date, $movement->source_type, $movement->source_id, null, $movement->journal_entry_id, $movement->notes));
            $this->refreshItemCaches($item);

            return $reversal;
        });
    }

    /**
     * Write a movement's reversal, and put the layers back as they were.
     */
    private function takeBack(Item $item, StockMovement $movement, ?MovementContext $ctx, ?StockAccounts $accounts = null): StockMovement
    {
        $reversal = $movement->writeReversal($ctx, $accounts);

        if ((float) $movement->qty_change > 0) {
            // Receipt reversal: unwind the layer this movement created.
            $layer = StockLayer::query()
                ->where('stock_movement_id', $movement->id)
                ->lockForUpdate()
                ->first();

            if ($layer) {
                $originalQty = (float) $movement->qty_change;
                $consumed = $originalQty - (float) $layer->qty_remaining;

                if ($consumed > 0.00001) {
                    throw StockInUseException::consumed($item, $consumed, $originalQty);
                }

                $layer->delete();
            }
        } else {
            // Issue reversal: give each consumed layer back what it gave up.
            $consumedLayers = is_array($movement->consumed_layers) ? $movement->consumed_layers : [];

            foreach ($consumedLayers as $row) {
                $layer = StockLayer::query()->where('id', $row['layer_id'])->lockForUpdate()->first();
                if (! $layer) {
                    continue; // Layer hard-deleted via a receipt reversal — skip.
                }
                $layer->forceFill([
                    'qty_remaining' => bcadd((string) $layer->qty_remaining, (string) $row['qty'], 4),
                    'value_remaining_cents' => $layer->valueCents() + (int) $row['cost_cents'],
                ])->save();
            }
        }

        return $reversal;
    }

    /**
     * Each receipt is a layer of its own, so one that has been sold from can't
     * change: the document is refused, and the sales that used it come first.
     */
    public function replace(Item $item, Collection $movements, array $receipts, MovementContext $correction, ?MovementContext $reversal = null, int $roundingCents = 0): void
    {
        DB::transaction(function () use ($item, $movements, $receipts, $correction, $reversal, $roundingCents): void {
            // A sale's stock goes back to the layers it came from.
            [$received, $issued] = $movements->partition(fn (StockMovement $m): bool => (float) $m->qty_change >= 0);

            foreach ($issued as $movement) {
                $this->takeBack($item, $movement, $reversal, $correction->accounts);
            }

            // Counted over the whole document first, so the message says how much of it is gone.
            $layers = StockLayer::query()->whereIn('stock_movement_id', $received->pluck('id'))->lockForUpdate()->get();
            $brought = (float) $received->whereIn('id', $layers->pluck('stock_movement_id'))->sum(fn (StockMovement $m): float => (float) $m->qty_change);
            $used = $brought - (float) $layers->sum(fn (StockLayer $layer): float => (float) $layer->qty_remaining);

            if ($used > 0.00001) {
                if (! $this->followRounding($item, $received, $receipts, $correction, $roundingCents)) {
                    throw StockInUseException::consumed($item, $used, $brought);
                }

                return;
            }

            foreach ($received as $movement) {
                $this->takeBack($item, $movement, $reversal, $correction->accounts);
            }

            $written = array_map(fn (StockReceipt $receipt): StockMovement => $this->addLayer($item, $receipt->qty, $receipt->unitCostCents(), $receipt->totalCostCents, $receipt->context), $receipts);

            $this->keepInItemAccount($item, $movements, [], $written, $correction);
            $this->refreshItemCaches($item);
        });
    }

    /**
     * A bill in another currency is converted as a whole, so adding a fee can
     * move the cost of a stock line by a cent or two though nothing about the
     * line changed. Its layer keeps its value; the receipt is written anew at
     * the new cost, and the cents go to cost of goods sold.
     *
     * @param  Collection<int, StockMovement>  $received
     * @param  list<StockReceipt>  $receipts
     * @return bool false when the receipts differ by more than that
     */
    private function followRounding(Item $item, Collection $received, array $receipts, MovementContext $correction, int $roundingCents): bool
    {
        $held = $received->filter(fn (StockMovement $m): bool => (float) $m->qty_change > 0)->keyBy('id');
        $pairs = [];

        foreach ($receipts as $receipt) {
            $same = $held->last(fn (StockMovement $m): bool => (float) $m->qty_change === (float) $receipt->qty
                && abs($m->total_cost_cents - $receipt->totalCostCents) <= $roundingCents);

            if ($same === null) {
                return false;
            }

            $held->forget($same->id);
            $pairs[] = [$same, $receipt];
        }

        if ($held->isNotEmpty()) {
            return false;
        }

        $cents = 0;
        $written = [];

        foreach ($pairs as [$movement, $receipt]) {
            $movement->writeReversal(accounts: $correction->accounts);
            $written[] = $new = StockMovement::write($item, $receipt->qty, $receipt->unitCostCents(), $receipt->totalCostCents, $receipt->context);

            StockLayer::query()->where('stock_movement_id', $movement->id)->update(['stock_movement_id' => $new->id]);

            $cents += $receipt->totalCostCents - $movement->total_cost_cents;
        }

        if ($cents !== 0) {
            StockMovement::write($item, '0', 0, -$cents, $this->inItemAccount($item, $correction, $correction->notes));
        }

        $this->keepInItemAccount($item, array_column($pairs, 0), [], $written, $correction);

        return true;
    }

    public function projectedOnHandAfterIssues(Item $item, string $totalIssueQty): string
    {
        return bcsub((string) $item->qty_on_hand_cached, $totalIssueQty, 4);
    }

    private function addLayer(Item $item, string $qty, int $unitCostCents, int $totalCostCents, MovementContext $ctx): StockMovement
    {
        $movement = StockMovement::write($item, $qty, $unitCostCents, $totalCostCents, $ctx);

        StockLayer::create([
            'company_id' => $item->company_id,
            'item_id' => $item->id,
            'stock_movement_id' => $movement->id,
            'qty_remaining' => $qty,
            'unit_cost_cents' => $unitCostCents,
            'value_remaining_cents' => $totalCostCents,
        ]);

        return $movement;
    }

    protected function refreshItemCaches(Item $item): void
    {
        ['qty' => $qty, 'value_cents' => $value] = $this->valuation->ofLayers((int) $item->id);

        $item->forceFill([
            'qty_on_hand_cached' => $qty,
            'unit_cost_cents_cached' => $qty > 0 ? (int) round($value / $qty) : 0,
        ])->save();
    }
}
