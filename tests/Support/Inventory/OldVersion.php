<?php

namespace Tests\Support\Inventory;

use App\Models\StockMovement;
use App\Services\Inventory\DocumentStock;
use App\Services\Inventory\InventoryCostingFactory;
use Closure;

/**
 * Keeps books the way 1.5.8 did, with the stock code it had then (see the
 * other Old… classes here), to go on with them in this version. The document
 * posters are today's: what they write besides stock is the same.
 */
final class OldVersion
{
    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function run(Closure $work): mixed
    {
        $last = (int) StockMovement::withoutGlobalScopes()->max('id');

        app()->bind(DocumentStock::class, OldDocumentStock::class);
        app()->instance(InventoryCostingFactory::class, new OldCostingFactory);

        try {
            return $work();
        } finally {
            app()->bind(DocumentStock::class);
            app()->forgetInstance(InventoryCostingFactory::class);
            app()->singleton(InventoryCostingFactory::class);

            // It didn't keep the accounts a movement was posted to.
            StockMovement::withoutGlobalScopes()->where('id', '>', $last)->update(['inventory_account_id' => null, 'cogs_account_id' => null]);
        }
    }
}
