<?php

namespace App\Services\Inventory\Concerns;

use App\Models\Item;
use App\Models\StockMovement;
use App\Services\Inventory\DocumentStock;
use App\Services\Inventory\MovementContext;
use App\Services\Inventory\StockAccounts;
use RuntimeException;

/**
 * Keeps the value of an item's stock in the inventory account the item has
 * now. A document keeps the accounts it was posted to, so a void or an edit can
 * bring units back to, or take them from, an account the item had before. This
 * moves their value, in a pair of movements with a cost and no quantity that
 * the document books on its own entry ({@see DocumentStock::correctionLines()}).
 *
 * Undoing a document takes its amounts off the accounts it was posted to. The
 * value of the stock has to come from the account it was in, or go back to it,
 * and then be in the item's account ({@see StockMovement::valueAccount()}). The
 * two only differ where an older version let the account change with stock on
 * hand. Nothing was moved then, and undoing the document puts that right.
 */
trait KeepsValueInItemAccount
{
    /**
     * @param  iterable<StockMovement>  $undone  movements just taken back
     * @param  array<int, int>  $costs  what they came to, by movement id, where that isn't the cost they were posted at
     * @param  iterable<StockMovement>  $written  new movements just written
     */
    private function keepInItemAccount(Item $item, iterable $undone, array $costs, iterable $written, MovementContext $ctx): void
    {
        $now = StockAccounts::inventoryOf($item);

        if ($now === 0) {
            return;
        }

        $move = [];

        foreach ($undone as $movement) {
            $wasIn = $movement->valueAccount($now);
            $move[$wasIn] = ($move[$wasIn] ?? 0) + ($costs[(int) $movement->id] ?? $movement->total_cost_cents);
        }

        foreach ($written as $movement) {
            $postedTo = (int) ($movement->inventory_account_id ?? $now);
            $move[$postedTo] = ($move[$postedTo] ?? 0) - $movement->total_cost_cents;
        }

        // What leaves the other accounts goes to the item's.
        unset($move[$now]);
        $move = array_filter($move);

        if (array_sum($move) !== 0) {
            $move[$now] = -array_sum($move);
        }

        $notes = trim($ctx->notes.' (value moved to the item’s inventory account)');

        foreach ($move as $accountId => $cents) {
            StockMovement::write($item, '0', 0, $cents, $this->correction($ctx, $notes, new StockAccounts($accountId, 0)));
        }
    }

    /**
     * Where to write what units already sold turned out to cost: the other side
     * of cost of goods sold is the stock, in the account it is in now.
     */
    private function inItemAccount(Item $item, MovementContext $ctx, ?string $notes): MovementContext
    {
        if ($ctx->accounts?->cogs === 0) {
            throw new RuntimeException(__('Item \':name\' is tracked but missing COGS or Inventory account configuration.', ['name' => $item->name]));
        }

        return $this->correction($ctx, $notes, $ctx->accounts === null
            ? null
            : new StockAccounts(StockAccounts::inventoryOf($item) ?: $ctx->accounts->inventory, $ctx->accounts->cogs));
    }

    private function correction(MovementContext $ctx, ?string $notes, ?StockAccounts $accounts): MovementContext
    {
        return new MovementContext($ctx->movementDate, $ctx->sourceType, $ctx->sourceId, null, $ctx->journalEntryId, $notes, $accounts);
    }
}
