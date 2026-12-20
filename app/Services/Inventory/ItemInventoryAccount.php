<?php

namespace App\Services\Inventory;

use App\Models\Company;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Gives items another inventory account. The documents already posted keep
 * theirs, so the value of stock on hand would stay behind in the old account:
 * an item's stock has to be at zero first. A document voided or edited later
 * moves what it brings back from the account it was in to the new one
 * ({@see Concerns\KeepsValueInItemAccount}). Movements from before 1.6.0 don't
 * name an account, so they are given the one the item had.
 *
 * Older versions let the account change with stock on hand, and then the stock
 * isn't in the account the item has. It can always be given the account its
 * stock was posted to: that only puts right what the item says.
 */
class ItemInventoryAccount
{
    public function __construct(private DocumentStock $stock) {}

    /** Whether an item can change over without leaving the value of stock behind. */
    public function canChange(Item $item, int $to): bool
    {
        return $this->onHand($item) === 0.0 || $this->isIn($item, $to);
    }

    /** Call it before the item itself is changed. */
    public function change(Item $item, int $from, int $to): void
    {
        if ($from === $to) {
            return;
        }

        $movements = StockMovement::withoutGlobalScopes()->where('item_id', $item->id)->whereNull('item_account_id');

        if ($this->isIn($item, $to)) {
            // The stock was never in the other account, whatever was posted there since.
            $movements->whereNotNull('inventory_account_id')->where('inventory_account_id', '!=', $to)->update(['item_account_id' => $to]);
        } else {
            $movements->whereNull('inventory_account_id')->update(['item_account_id' => $from ?: null]);
        }
    }

    /**
     * Items that would leave value behind if the organization's default became
     * this account: they have none of their own, and stock that isn't in it.
     *
     * @return Collection<int, Item>
     */
    public function heldByDefault(Company $company, int $to): Collection
    {
        return $this->onDefault($company)->where('qty_on_hand_cached', '!=', 0)->orderBy('name')->get()
            ->reject(fn (Item $item): bool => $this->isIn($item, $to))->values();
    }

    /** Call it before the organization itself is changed, once {@see heldByDefault()} is empty. */
    public function changeDefault(Company $company, int $to): void
    {
        $from = (int) $company->default_inventory_asset_account_id;

        $this->onDefault($company)->eachById(fn (Item $item) => $this->change($item, $from, $to));
    }

    /** The inventory account the stock an item still has from its documents is in, or 0 without any. */
    public function postedTo(Item $item): int
    {
        $movement = StockMovement::withoutGlobalScopes()->inEffect('item_id', (int) $item->id)->where('qty_change', '!=', 0)->orderByDesc('id')->first();

        return $movement === null ? 0 : (int) ($movement->item_account_id ?? $this->accountOf($movement));
    }

    public function onHand(Item $item): float
    {
        return (float) Item::withoutGlobalScopes()->whereKey($item->id)->value('qty_on_hand_cached');
    }

    /**
     * Whether the stock was posted to this account all along: what is on hand
     * came in there, and neither this version nor the item moved it since.
     */
    private function isIn(Item $item, int $accountId): bool
    {
        $movements = StockMovement::withoutGlobalScopes()->where('item_id', $item->id);

        if ((clone $movements)->where(fn (Builder $query): Builder => $query->whereNotNull('item_account_id')->orWhere('qty_change', 0))->exists()) {
            return false;
        }

        $toFind = $this->onHand($item);
        $found = 0.0;

        foreach ((clone $movements)->inEffect('item_id', (int) $item->id)->where('qty_change', '>', 0)->lazyByIdDesc(50) as $receipt) {
            if ($this->accountOf($receipt) !== $accountId) {
                return false;
            }

            $found += (float) $receipt->qty_change;

            if ($toFind > 0 && $found >= $toFind) {
                return true;
            }
        }

        return $found > 0;
    }

    private function accountOf(StockMovement $movement): int
    {
        if ($movement->inventory_account_id !== null) {
            return (int) $movement->inventory_account_id;
        }

        $entry = JournalEntry::withoutGlobalScopes()->find($movement->journal_entry_id);

        return $entry === null ? 0 : $this->stock->accountsOf($entry)[(int) $movement->item_id]->inventory ?? 0;
    }

    /**
     * @return Builder<Item>
     */
    private function onDefault(Company $company): Builder
    {
        return Item::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('track_inventory', true)
            ->whereNull('inventory_asset_account_id')
            ->whereIn('id', StockMovement::withoutGlobalScopes()->where('company_id', $company->id)->select('item_id'));
    }
}
