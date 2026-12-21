<?php

namespace App\Providers;

use App\Services\Inventory\FifoCostingService;
use App\Services\Inventory\InventoryCostingFactory;
use App\Services\Inventory\LinesBeforeEdit;
use App\Services\Inventory\WeightedAverageCostingService;
use Illuminate\Support\ServiceProvider;

class InventoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Not a singleton: one instance serves one document (it keeps what it worked out).
        $this->app->bind(WeightedAverageCostingService::class);
        $this->app->singleton(FifoCostingService::class);
        $this->app->singleton(InventoryCostingFactory::class);
        $this->app->scoped(LinesBeforeEdit::class);
    }
}
