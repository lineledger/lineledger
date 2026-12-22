<?php

use App\Enums\ItemType;
use App\Models\Item;
use Database\Seeders\DemoCompanySeeder;

it('seeds the demo\'s stock item as an Inventory item, the only type that tracks stock', function () {
    $this->seed(DemoCompanySeeder::class);
    app()->forgetInstance('current_company');

    $mug = Item::query()->where('name', 'Branded Mug')->sole();

    expect($mug->type)->toBe(ItemType::Inventory)
        ->and($mug->track_inventory)->toBeTrue()
        ->and((float) $mug->qty_on_hand_cached)->toBe(50.0)
        ->and(Item::query()->where('track_inventory', true)->where('type', '!=', ItemType::Inventory->value)->count())->toBe(0);
});
