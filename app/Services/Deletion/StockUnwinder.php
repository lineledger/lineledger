<?php

namespace App\Services\Deletion;

use App\Exceptions\Inventory\StockInUseException;
use App\Models\Company;
use App\Models\Item;
use App\Models\StockMovement;
use App\Services\Inventory\InventoryCostingFactory;
use App\Services\Inventory\StockAccounts;
use App\Services\Inventory\WeightedAverageCostingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Takes a deleted transaction's stock movements out of the inventory, as if
 * they had never been recorded.
 *
 * Every movement a posting writes carries its journal entry's id, and so does
 * the movement a void writes to undo it, so the movements of a transaction's
 * entries are all of its stock.
 *
 * A movement can only come out when nothing has happened to the item since:
 * a later sale consumed FIFO layers in order, and took its cost from everything
 * on hand under the weighted average. Removing an earlier movement would
 * change what those later transactions cost, but their cost of goods is
 * already posted. So {@see blockers()} refuses while another transaction moved
 * the same item later (by id, the order stock is costed in, or by date), and
 * the user voids instead.
 */
final class StockUnwinder
{
    public function __construct(private readonly InventoryCostingFactory $costing) {}

    /**
     * @param  list<int>  $entryIds
     * @return list<DeletionBlocker>
     */
    public function blockers(Company $company, array $entryIds, string $noun): array
    {
        $own = $this->movements($company, $entryIds)->get();

        $blockers = [];

        foreach ($own->groupBy('item_id') as $itemId => $moves) {
            $firstId = (int) $moves->min('id');
            $firstDate = (string) $moves->map(fn (StockMovement $m): string => (string) SnapshotValue::date($m->movement_date))->min();

            $movedSince = StockMovement::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('item_id', $itemId)
                ->where(fn (Builder $q) => $q->whereNull('journal_entry_id')->orWhereNotIn('journal_entry_id', $entryIds))
                ->where(fn (Builder $q) => $q->where('id', '>', $firstId)->orWhere('movement_date', '>', $firstDate))
                ->exists();

            $item = Item::withoutGlobalScopes()->find($itemId);

            if ($movedSince) {
                $blockers[] = new DeletionBlocker(__('Stock of :item has moved since this :document (a later sale, purchase or adjustment). Deleting it would change what those transactions cost, so void it instead.', [
                    'item' => (string) ($item->name ?? '#'.$itemId),
                    'document' => $noun,
                ]), clientMessage: __('Stock on this :document has moved since (a later sale, purchase or adjustment). Deleting it would change what those transactions cost, so void it instead.', ['document' => $noun]));

                continue;
            }

            if ($item !== null && $this->accountChanged($item, $moves)) {
                $blockers[] = new DeletionBlocker(__('The inventory account of :item has changed since this :document was posted, and only a void moves the value of its stock to the new one. So it can be voided, but not deleted.', [
                    'item' => $item->name,
                    'document' => $noun,
                ]), clientMessage: __('The inventory account of an item on this :document has changed since it was posted, so it can be voided, but not deleted.', ['document' => $noun]));

                continue;
            }

            // What the document still brings in: nothing once it is voided. On
            // hand can only fall short of it for an item an older version let
            // go below zero.
            $bringsIn = $this->stillBringsIn($moves);

            if ($item !== null && $bringsIn > 0.00001 && $bringsIn - (float) $item->qty_on_hand_cached > 0.00001) {
                $blockers[] = DeletionBlocker::fromException(StockInUseException::notEnoughLeft($item, $bringsIn, (float) $item->qty_on_hand_cached));
            }
        }

        return $blockers;
    }

    /**
     * Whether deleting these movements would leave value in an inventory
     * account the item had before: they brought it in or took it out there, or
     * moved it to the item's new account when they were undone.
     *
     * @param  Collection<int, StockMovement>  $movements
     */
    private function accountChanged(Item $item, Collection $movements): bool
    {
        $now = StockAccounts::inventoryOf($item);

        return $this->inEffect($movements)
            ->groupBy(fn (StockMovement $m): int => $m->valueAccount($now))
            ->contains(fn (Collection $ofAccount, int $accountId): bool => $accountId !== $now && (int) $ofAccount->sum('total_cost_cents') !== 0);
    }

    /**
     * The quantity these movements come to, leaving out the ones that were
     * undone, whether once or, by an older version, twice.
     *
     * @param  Collection<int, StockMovement>  $movements
     */
    private function stillBringsIn(Collection $movements): float
    {
        return (float) $this->inEffect($movements)->sum(fn (StockMovement $m): float => (float) $m->qty_change);
    }

    /**
     * @param  Collection<int, StockMovement>  $movements
     * @return Collection<int, StockMovement>
     */
    private function inEffect(Collection $movements): Collection
    {
        $undone = $movements->pluck('reversal_of_movement_id')->filter()->all();

        return $movements->filter(fn (StockMovement $m): bool => $m->reversal_of_movement_id === null && ! in_array($m->id, $undone, true));
    }

    /**
     * Undo and remove every stock movement of these entries. Movements a void
     * already undid are just removed; the rest are reversed first, which puts
     * FIFO layers back as they were (or removes the layer a receipt created),
     * then removed with the reversal rows that writes.
     *
     * @param  list<int>  $entryIds
     */
    public function unwind(Company $company, array $entryIds, DeletionWork $work): void
    {
        $movements = $this->movements($company, $entryIds)->orderByDesc('id')->get();

        if ($movements->isEmpty()) {
            return;
        }

        $costing = $this->costing->for($company);
        $undone = $movements->pluck('reversal_of_movement_id')->filter()->map(fn ($id): int => (int) $id)->all();

        foreach ($movements as $movement) {
            $work->item((int) $movement->item_id);

            if ($movement->reversal_of_movement_id === null && ! in_array((int) $movement->id, $undone, true)) {
                $costing->reverse($movement);
            }
        }

        $this->movements($company, $entryIds)->delete();

        // FIFO caches come from the layers, which removing movement rows leaves
        // alone. The weighted average is worked out from the movements, so
        // do that again now that these are gone.
        if ($costing instanceof WeightedAverageCostingService) {
            foreach (array_keys($work->itemIds) as $itemId) {
                $item = Item::withoutGlobalScopes()->find($itemId);

                if ($item !== null) {
                    $costing->recomputeItemFromMovements($item);
                }
            }
        }
    }

    /**
     * @param  list<int>  $entryIds
     * @return Builder<StockMovement>
     */
    private function movements(Company $company, array $entryIds): Builder
    {
        return StockMovement::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('journal_entry_id', $entryIds === [] ? [0] : $entryIds);
    }
}
