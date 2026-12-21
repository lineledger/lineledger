<?php

namespace Tests\Support\Inventory;

use App\Enums\CostingMethod;
use App\Models\Company;
use App\Services\Inventory\InventoryCostingFactory;
use App\Services\Inventory\InventoryCostingService;

class OldCostingFactory extends InventoryCostingFactory
{
    public function for(Company $company): InventoryCostingService
    {
        return app($company->costing_method === CostingMethod::Fifo ? OldFifoCosting::class : OldWeightedAverageCosting::class);
    }
}
