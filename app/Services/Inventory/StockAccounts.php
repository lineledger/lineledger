<?php

namespace App\Services\Inventory;

use App\Models\Company;
use App\Models\Item;

/**
 * The accounts an item's stock is posted to: its own, or the organization's
 * defaults from Settings → Inventory. 0 when neither is set.
 */
final readonly class StockAccounts
{
    public function __construct(public int $inventory, public int $cogs) {}

    public static function of(Item $item, Company $company): self
    {
        return new self(
            (int) ($item->inventory_asset_account_id ?? $company->default_inventory_asset_account_id),
            (int) ($item->cogs_account_id ?? $company->default_cogs_account_id),
        );
    }

    /** The account the value of an item's stock belongs in now. */
    public static function inventoryOf(Item $item): int
    {
        return (int) ($item->inventory_asset_account_id
            ?? Company::withoutGlobalScopes()->whereKey($item->company_id)->value('default_inventory_asset_account_id'));
    }
}
