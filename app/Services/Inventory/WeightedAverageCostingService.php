<?php

namespace App\Services\Inventory;

use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Inventory\StockInUseException;
use App\Models\Item;
use App\Models\StockMovement;
use App\Services\Inventory\Concerns\KeepsValueInItemAccount;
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
 * Books from before 1.6.0 don't start out that way: those versions sold at an
 * average rounded to a cent, distorted by an edit, or never corrected when a
 * bill was. What such a sale is off by stays as it is until the sale itself is
 * voided or changed, which takes back what it posted and nothing more. So with
 * every document undone, nothing is left in the ledger either.
 *
 * The average is only shown, rounded to a cent, in `unit_cost_cents_cached`;
 * costs are never computed from it.
 *
 * Each write locks the item first and reads its movements under that lock, so
 * two saves can't sell the same last unit. An instance serves one document and
 * works out an item's pool once for all of its lines.
 */
class WeightedAverageCostingService implements InventoryCostingService
{
    use KeepsValueInItemAccount;

    /** Quantities are kept to four decimals; anything below is float noise. */
    private const EPSILON = 0.00001;

    /** @var array<int, WeightedAveragePool> by item id, as of the last movement written here */
    private array $pools = [];

    public function __construct(protected StockValuation $valuation) {}

    public function recordReceipt(Item $item, string $qty, int $unitCostCents, MovementContext $ctx, ?int $totalCostCents = null): StockMovement
    {
        if ((float) $qty <= 0) {
            throw new RuntimeException(__('Receipt qty must be positive.'));
        }

        return DB::transaction(function () use ($item, $qty, $unitCostCents, $ctx, $totalCostCents): StockMovement {
            $this->lock($item);

            return $this->write($item, $ctx, fn (): array => [
                StockMovement::write($item, $qty, $unitCostCents, $totalCostCents ?? (int) round((float) $qty * $unitCostCents), $ctx),
            ])[0];
        });
    }

    public function recordIssue(Item $item, string $qty, MovementContext $ctx): array
    {
        if ((float) $qty <= 0) {
            throw new RuntimeException(__('Issue qty must be positive.'));
        }

        return DB::transaction(function () use ($item, $qty, $ctx) {
            $pool = $this->lock($item);
            $issueQty = (float) $qty;

            if ($issueQty - $pool->qty() > self::EPSILON) {
                throw InsufficientStockException::for($item, $qty, number_format($pool->qty(), 4, '.', ''));
            }

            $costCents = $pool->costOf($issueQty);

            [$movement] = $this->write($item, $ctx, fn (): array => [
                StockMovement::write($item, '-'.ltrim($qty, '-'), (int) round($costCents / $issueQty), -$costCents, $ctx),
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

            $this->write($item, $ctx ?? $this->contextOf($item, $movement), undone: new Collection([$movement]), reversal: $ctx);

            return StockMovement::withoutGlobalScopes()->where('item_id', $item->id)->where('reversal_of_movement_id', $movement->id)->firstOrFail();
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

            $this->write($item, $correction, fn (): array => array_map(
                fn (StockReceipt $receipt): StockMovement => StockMovement::write($item, $receipt->qty, $receipt->unitCostCents(), $receipt->totalCostCents, $receipt->context),
                $receipts,
            ), $movements, $reversal);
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
        unset($this->pools[(int) $item->id]);

        DB::transaction(fn () => $this->showPool($item, $this->lock($item)));
    }

    /**
     * Take movements back and write new ones, and beside them what that
     * changes the cost of units already sold by: the difference between what the
     * pool's value moves by and what the movements themselves come to.
     *
     * @param  (Closure(): list<StockMovement>)|null  $movements  the new ones
     * @param  Collection<int, StockMovement>|null  $undone
     * @return list<StockMovement> the new ones
     */
    private function write(Item $item, MovementContext $correction, ?Closure $movements = null, ?Collection $undone = null, ?MovementContext $reversal = null): array
    {
        $undone ??= new Collection;
        $costs = $this->costsBeforeUpgrade($item, $undone);

        $pool = $this->pools[(int) $item->id];
        $before = $pool->valueCents();

        $reversals = $undone->map(fn (StockMovement $m): StockMovement => $m->writeReversal($reversal, $correction->accounts));
        $written = $movements === null ? [] : $movements();

        foreach ([...$reversals, ...$written] as $movement) {
            if (! $pool->add($movement)) {
                $pool = $this->valuation->pool((int) $item->id);

                break;
            }
        }

        $cost = $pool->valueCents() - $before
            + $undone->sum(fn (StockMovement $m): int => $costs[(int) $m->id] ?? $m->total_cost_cents)
            - array_sum(array_map(static fn (StockMovement $m): int => $m->total_cost_cents, $written));

        if ($cost !== 0) {
            StockMovement::write($item, '0', 0, $cost, $this->inItemAccount($item, $correction, trim($correction->notes.' (cost of units already sold)')));
        }

        $this->keepInItemAccount($item, $undone, $costs, $written, $correction);
        $this->pools[(int) $item->id] = $pool;
        $this->showPool($item, $pool);

        return $written;
    }

    /**
     * What sales from before 1.6.0 came to when that version was left behind,
     * by movement id and signed like the movement. It isn't always what they
     * were posted at, and later corrections were made from here on.
     *
     * @param  Collection<int, StockMovement>  $movements
     * @return array<int, int>
     */
    private function costsBeforeUpgrade(Item $item, Collection $movements): array
    {
        $sales = $movements->filter(fn (StockMovement $m): bool => (float) $m->qty_change < 0 && $m->accounts() === null);

        if ($sales->isEmpty()) {
            return [];
        }

        $pool = $this->valuation->poolBeforeUpgrade((int) $item->id);

        return $sales->mapWithKeys(fn (StockMovement $m): array => [(int) $m->id => -$pool->costOfSale((int) $m->id)])->all();
    }

    /**
     * Lock the item and load it from its row, then work out its stock.
     */
    private function lock(Item $item): WeightedAveragePool
    {
        $row = Item::withoutGlobalScopes()->whereKey($item->getKey())->lockForUpdate()->firstOrFail();
        $item->setRawAttributes($row->getAttributes(), sync: true);

        return $this->pools[(int) $item->id] ??= $this->valuation->pool((int) $item->id);
    }

    private function showPool(Item $item, WeightedAveragePool $pool): void
    {
        $item->forceFill([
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
        $onHand = $this->lock($item)->qty();

        if ($takenBack > self::EPSILON && $takenBack - $onHand > self::EPSILON) {
            throw StockInUseException::notEnoughLeft($item, $takenBack, $onHand);
        }
    }

    private function contextOf(Item $item, StockMovement $movement): MovementContext
    {
        return new MovementContext($movement->movement_date, $movement->source_type, $movement->source_id, null, $movement->journal_entry_id, $movement->notes,
            $movement->accounts() ?? new StockAccounts(StockAccounts::inventoryOf($item), (int) $item->cogs_account_id));
    }
}
