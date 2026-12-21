<?php

use App\Enums\AccountSubtype;
use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Inventory\StockInUseException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Item;
use App\Services\Inventory\MovementContext;
use App\Services\Inventory\WeightedAverageCostingService;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->company = Company::factory()->create(['costing_method' => 'weighted_average']);
    app()->instance('current_company', $this->company);

    $this->inventoryAsset = Account::query()->where('subtype', AccountSubtype::Inventory->value)->first();
    $this->cogs = Account::query()->where('subtype', AccountSubtype::CostOfGoodsSold->value)->first();

    $this->item = Item::factory()->tracked()->create([
        'inventory_asset_account_id' => $this->inventoryAsset->id,
        'cogs_account_id' => $this->cogs->id,
    ]);

    $this->wa = app(WeightedAverageCostingService::class);
    $this->today = CarbonImmutable::parse('2026-05-20');
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('records a receipt and sets the average to the unit cost when starting from zero', function () {
    $movement = $this->wa->recordReceipt($this->item, '100', 500, MovementContext::for($this->today));

    expect($movement->qty_change)->toEqual('100.0000');
    expect($movement->unit_cost_cents)->toBe(500);
    expect($movement->total_cost_cents)->toBe(50000);

    $this->item->refresh();
    expect((float) $this->item->qty_on_hand_cached)->toBe(100.0);
    expect($this->item->unit_cost_cents_cached)->toBe(500);
});

it('updates the weighted average across two receipts', function () {
    $this->wa->recordReceipt($this->item, '100', 500, MovementContext::for($this->today));
    $this->wa->recordReceipt($this->item, '50', 600, MovementContext::for($this->today));

    $this->item->refresh();
    expect((float) $this->item->qty_on_hand_cached)->toBe(150.0);
    expect($this->item->unit_cost_cents_cached)->toBe(533); // (100*500 + 50*600) / 150
});

it('records an issue at the current average cost and decrements qty', function () {
    $this->wa->recordReceipt($this->item, '100', 500, MovementContext::for($this->today));
    $this->wa->recordReceipt($this->item, '50', 600, MovementContext::for($this->today));

    $result = $this->wa->recordIssue($this->item, '120', MovementContext::for($this->today));

    expect($result['cost_cents'])->toBe(64000); // 80000 * 120 / 150, not 120 * the rounded 533
    expect($result['movement']->unit_cost_cents)->toBe(533);
    expect($result['movement']->total_cost_cents)->toBe(-64000);
    expect((float) $result['movement']->qty_change)->toBe(-120.0);

    $this->item->refresh();
    expect((float) $this->item->qty_on_hand_cached)->toBe(30.0);
    expect($this->item->unit_cost_cents_cached)->toBe(533); // unchanged on issue
});

it('throws when issuing more than on hand', function () {
    $this->wa->recordReceipt($this->item, '10', 500, MovementContext::for($this->today));

    expect(fn () => $this->wa->recordIssue($this->item, '20', MovementContext::for($this->today)))
        ->toThrow(InsufficientStockException::class);

    $this->item->refresh();
    expect((float) $this->item->qty_on_hand_cached)->toBe(10.0);
});

it('reverses a receipt and recomputes the average', function () {
    $receipt1 = $this->wa->recordReceipt($this->item, '100', 500, MovementContext::for($this->today));
    $this->wa->recordReceipt($this->item, '50', 600, MovementContext::for($this->today));

    $this->wa->reverse($receipt1);

    $this->item->refresh();
    expect((float) $this->item->qty_on_hand_cached)->toBe(50.0);
    expect($this->item->unit_cost_cents_cached)->toBe(600);
});

it('reverses an issue and restores qty without disturbing the average', function () {
    $this->wa->recordReceipt($this->item, '100', 500, MovementContext::for($this->today));
    $issue = $this->wa->recordIssue($this->item, '40', MovementContext::for($this->today))['movement'];

    $this->wa->reverse($issue);

    $this->item->refresh();
    expect((float) $this->item->qty_on_hand_cached)->toBe(100.0);
    expect($this->item->unit_cost_cents_cached)->toBe(500);
});

it('gives back exactly what a receipt cost when all of it is sold', function () {
    $this->wa->recordReceipt($this->item, '3', 333, MovementContext::for($this->today), 1000);

    expect($this->item->fresh()->unit_cost_cents_cached)->toBe(333)
        ->and($this->wa->recordIssue($this->item, '1', MovementContext::for($this->today))['cost_cents'])->toBe(333)
        ->and($this->wa->recordIssue($this->item, '1', MovementContext::for($this->today))['cost_cents'])->toBe(334)
        ->and($this->wa->recordIssue($this->item, '1', MovementContext::for($this->today))['cost_cents'])->toBe(333);

    // With nothing left, the last cost is still shown.
    expect((float) $this->item->fresh()->qty_on_hand_cached)->toBe(0.0)
        ->and($this->item->fresh()->unit_cost_cents_cached)->toBe(333);
});

it('refuses to reverse a receipt that would leave less than nothing on hand', function () {
    $receipt = $this->wa->recordReceipt($this->item, '10', 500, MovementContext::for($this->today));
    $this->wa->recordIssue($this->item, '4', MovementContext::for($this->today));

    expect(fn () => $this->wa->reverse($receipt))->toThrow(StockInUseException::class, 'the quantity on hand is 6');
    expect((float) $this->item->fresh()->qty_on_hand_cached)->toBe(6.0);
});

it('refuses to reverse the same movement twice', function () {
    $this->wa->recordReceipt($this->item, '10', 500, MovementContext::for($this->today));
    $issue = $this->wa->recordIssue($this->item, '4', MovementContext::for($this->today))['movement'];

    $this->wa->reverse($issue);

    expect(fn () => $this->wa->reverse($issue))->toThrow(RuntimeException::class, 'already been reversed');
    expect((float) $this->item->fresh()->qty_on_hand_cached)->toBe(10.0);
});
