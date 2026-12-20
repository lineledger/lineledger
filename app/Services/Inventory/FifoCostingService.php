<?php

namespace App\Services\Inventory;

use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Inventory\StockInUseException;
use App\Models\Item;
use App\Models\StockLayer;
use App\Models\StockMovement;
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
    public function __construct(protected StockValuation $valuation) {}

    public function recordReceipt(Item $item, string $qty, int $unitCostCents, MovementContext $ctx, ?int $totalCostCents = null): StockMovement
    {
        if ((float) $qty <= 0) {
            throw new RuntimeException('Receipt qty must be positive.');
        }

        return DB::transaction(function () use ($item, $qty, $unitCostCents, $ctx, $totalCostCents) {
            $item->refresh();

            $totalCost = $totalCostCents ?? (int) round((float) $qty * $unitCostCents);

            $movement = StockMovement::create([
                'company_id' => $item->company_id,
                'item_id' => $item->id,
                'movement_date' => $ctx->movementDate->toDateString(),
                'qty_change' => $qty,
                'unit_cost_cents' => $unitCostCents,
                'total_cost_cents' => $totalCost,
                'source_type' => $ctx->sourceType,
                'source_id' => $ctx->sourceId,
                'source_line_id' => $ctx->sourceLineId,
                'journal_entry_id' => $ctx->journalEntryId,
                'notes' => $ctx->notes,
            ]);

            StockLayer::create([
                'company_id' => $item->company_id,
                'item_id' => $item->id,
                'stock_movement_id' => $movement->id,
                'qty_remaining' => $qty,
                'unit_cost_cents' => $unitCostCents,
                'value_remaining_cents' => $totalCost,
            ]);

            $this->refreshItemCaches($item);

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

            $movement = StockMovement::create([
                'company_id' => $item->company_id,
                'item_id' => $item->id,
                'movement_date' => $ctx->movementDate->toDateString(),
                'qty_change' => '-'.ltrim($qty, '-'),
                'unit_cost_cents' => $unitCostAvg,
                'total_cost_cents' => -$costCents,
                'source_type' => $ctx->sourceType,
                'source_id' => $ctx->sourceId,
                'source_line_id' => $ctx->sourceLineId,
                'journal_entry_id' => $ctx->journalEntryId,
                'consumed_layers' => $consumed,
                'notes' => $ctx->notes,
            ]);

            $this->refreshItemCaches($item);

            return ['movement' => $movement, 'cost_cents' => $costCents];
        });
    }

    public function reverse(StockMovement $movement, ?MovementContext $ctx = null): StockMovement
    {
        if ($movement->reversal_of_movement_id !== null) {
            throw new RuntimeException("Cannot reverse a reversing movement (id {$movement->id}).");
        }

        return DB::transaction(function () use ($movement, $ctx) {
            // Undoing the same sale twice would put its stock back twice.
            if (StockMovement::withoutGlobalScopes()->where('item_id', $movement->item_id)->where('reversal_of_movement_id', $movement->id)->exists()) {
                throw new RuntimeException("Movement {$movement->id} has already been reversed.");
            }

            $item = Item::withoutGlobalScopes()->findOrFail($movement->item_id);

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

            $reversal = StockMovement::create([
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

            $this->refreshItemCaches($item);

            return $reversal;
        });
    }

    /**
     * Each receipt is a layer of its own, so one that has been sold from can't
     * change: the document is refused, and the sales that used it come first.
     */
    public function replaceReceipts(Item $item, Collection $received, array $receipts, ?MovementContext $ctx = null): void
    {
        DB::transaction(function () use ($item, $received, $receipts, $ctx): void {
            // Counted over the whole document first, so the message says how much of it is gone.
            $layers = StockLayer::query()->whereIn('stock_movement_id', $received->pluck('id'))->lockForUpdate()->get();
            $brought = (float) $received->whereIn('id', $layers->pluck('stock_movement_id'))->sum(fn (StockMovement $m): float => (float) $m->qty_change);
            $used = $brought - (float) $layers->sum(fn (StockLayer $layer): float => (float) $layer->qty_remaining);

            if ($used > 0.00001) {
                throw StockInUseException::consumed($item, $used, $brought);
            }

            foreach ($received as $movement) {
                $this->reverse($movement, $ctx);
            }

            foreach ($receipts as $receipt) {
                $this->recordReceipt($item, $receipt->qty, $receipt->unitCostCents(), $receipt->context, $receipt->totalCostCents);
            }
        });
    }

    public function projectedOnHandAfterIssues(Item $item, string $totalIssueQty): string
    {
        return bcsub((string) $item->qty_on_hand_cached, $totalIssueQty, 4);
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
