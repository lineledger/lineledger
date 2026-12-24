<?php

namespace App\Actions\MasterData;

use App\Enums\ItemType;
use App\Enums\StockAdjustmentReason;
use App\Models\Company;
use App\Models\Item;
use App\Models\StockAdjustment;
use App\Services\Inventory\ItemInventoryAccount;
use App\Services\Posting\StockAdjustmentPoster;
use App\Services\References\ItemReferenceRegistry;
use App\Services\References\RecordReferences;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates or updates an inventory/service item. Shared by the Livewire items
 * page and the API.
 *
 * When inventory tracking is first enabled on an item (it was not tracked
 * before) and an opening quantity is supplied, this posts a one-time
 * OpeningBalance StockAdjustment via StockAdjustmentPoster — exactly as the
 * Livewire form does. The opening-balance posting is the only GL side effect.
 *
 * Expected $data shape (cents-based):
 *   name:                       string
 *   sku:                        ?string
 *   description:                ?string
 *   type:                       ?string (ItemType; absent → kept on update, else from track_inventory)
 *   income_account_id:          ?int   (required unless the type is Subtotal or Payment)
 *   expense_account_id:         ?int   (purchase/expense account; falls back to income on purchase lines)
 *   default_tax_code_id:        ?int
 *   default_secondary_tax_code_id: ?int   (optional second default tax, e.g. PST alongside GST)
 *   item_category_id:           ?int   (item category for grouping/filtering)
 *   default_price_cents:        ?int   (Discount: the fixed amount off)
 *   default_rate_pct:           ?string (Discount: a percentage off instead)
 *   deposit_account_id:         ?int   (Payment: Undeposited Funds or a bank; required for Payment)
 *   payment_method_id:          ?int   (Payment: how it was received)
 *   is_active:                  ?bool
 *   track_inventory:            ?bool
 *   inventory_asset_account_id: ?int   (when tracking; absent, or no longer tracking → kept on update)
 *   cogs_account_id:            ?int   (when tracking; absent, or no longer tracking → kept on update)
 *   reorder_point:              ?numeric-string|float|null
 *   opening_qty:                ?float (only honored on first enabling tracking)
 *   opening_cost_cents:         ?int
 */
final class SaveItem
{
    public function __construct(protected StockAdjustmentPoster $stockPoster, protected ItemInventoryAccount $inventoryAccount) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Item $item = null): Item
    {
        return DB::transaction(function () use ($data, $item): Item {
            $company = app('current_company');

            $type = $this->resolveType($data, $item);
            $tracking = $type->tracksInventory();

            $this->ensureTypeFields($type, $data);
            $this->ensureTypeChangeAllowed($type, $item);
            $inventoryAssetAccountId = $this->inventoryAccountId('inventory_asset_account_id', $tracking, $data, $item);
            $this->ensureStockStaysAccountedFor($tracking, $inventoryAssetAccountId, $item, $company);

            $payload = [
                'name' => $data['name'],
                'sku' => $data['sku'] ?? null,
                'description' => $data['description'] ?? null,
                'type' => $type->value,
                // The API has no field for it, so an update that doesn't say keeps it.
                'item_category_id' => array_key_exists('item_category_id', $data) ? $data['item_category_id'] : $item?->item_category_id,
                'income_account_id' => $type->requiresIncomeAccount() ? $data['income_account_id'] : null,
                'expense_account_id' => $type->purchasable() ? ($data['expense_account_id'] ?? null) : null,
                'default_tax_code_id' => $type->requiresIncomeAccount() ? ($data['default_tax_code_id'] ?? null) : null,
                'default_secondary_tax_code_id' => $type->requiresIncomeAccount() ? ($data['default_secondary_tax_code_id'] ?? null) : null,
                'default_price_cents' => $type === ItemType::Subtotal ? 0 : (int) ($data['default_price_cents'] ?? 0),
                // A Discount is either a percentage or a fixed amount, never both.
                'default_rate_pct' => $type === ItemType::Discount && isset($data['default_rate_pct']) && $data['default_rate_pct'] !== ''
                    ? $data['default_rate_pct']
                    : null,
                'deposit_account_id' => $type === ItemType::Payment ? $data['deposit_account_id'] : null,
                'payment_method_id' => $type === ItemType::Payment ? ($data['payment_method_id'] ?? null) : null,
                'track_inventory' => $tracking,
                // Its stock was posted to the default if it had no account of its own.
                'inventory_asset_account_id' => $inventoryAssetAccountId
                    ?? (! $tracking && $item?->track_inventory ? $company->default_inventory_asset_account_id : null),
                'cogs_account_id' => $this->inventoryAccountId('cogs_account_id', $tracking, $data, $item),
                'reorder_point' => isset($data['reorder_point']) && $data['reorder_point'] !== '' ? $data['reorder_point'] : null,
            ];

            if ($payload['default_rate_pct'] !== null) {
                $payload['default_price_cents'] = 0;
            }

            if (array_key_exists('is_active', $data)) {
                $payload['is_active'] = (bool) $data['is_active'];
            }

            $wasTrackedBefore = (bool) ($item?->track_inventory);

            if ($item && $item->exists) {
                $item->update($payload);
            } else {
                $item = Item::create($payload + ['is_active' => $data['is_active'] ?? true]);
            }

            // Bundle components: dropped when the item is no longer a bundle, and
            // rebuilt when components are sent. An update that sends none (the
            // API has no components field) keeps the bundle's components.
            if ($type !== ItemType::Bundle || array_key_exists('components', $data)) {
                $item->components()->delete();
                // Lines are rewritten without touching the header: move its version.
                if (! $item->wasRecentlyCreated) {
                    $item->bumpRowVersion();
                }
            }

            if ($type === ItemType::Bundle && array_key_exists('components', $data)) {

                foreach (array_values($data['components'] ?? []) as $index => $component) {
                    if (empty($component['component_item_id'])) {
                        continue;
                    }

                    $item->components()->create([
                        'component_item_id' => $component['component_item_id'],
                        'quantity' => $component['quantity'] ?? '1',
                        'line_order' => $index,
                    ]);
                }
            }

            $openingQty = (float) ($data['opening_qty'] ?? 0);

            if ($tracking && ! $wasTrackedBefore && $openingQty > 0) {
                $adjustment = StockAdjustment::create([
                    'adjustment_no' => $this->stockPoster->nextAdjustmentNumber($company),
                    'adjustment_date' => $company->currentDateTime()->toDateString(),
                    'reason' => StockAdjustmentReason::OpeningBalance,
                    'notes' => 'Opening balance for '.$item->name,
                ]);

                $adjustment->lines()->create([
                    'item_id' => $item->id,
                    'qty_change' => $openingQty,
                    'unit_cost_cents' => (int) ($data['opening_cost_cents'] ?? 0),
                    'line_order' => 0,
                ]);

                $this->stockPoster->post($adjustment->fresh('lines.item'));
            }

            return $item->fresh();
        });
    }

    /**
     * The item's type: `type` when given (the Livewire form and the API send it).
     * Without it, a new item is Inventory or Service from track_inventory, and an
     * existing one keeps its type, so an update that only sends track_inventory
     * can't turn a Bundle, Discount or other type into a Service.
     *
     * @param  array<string, mixed>  $data
     */
    protected function resolveType(array $data, ?Item $item): ItemType
    {
        if (isset($data['type'])) {
            return $data['type'] instanceof ItemType ? $data['type'] : ItemType::from((string) $data['type']);
        }

        $existing = $item && $item->exists ? $item->type : null;

        if (! array_key_exists('track_inventory', $data)) {
            // An import can have tracked an item of another type; it stays tracked.
            return $existing !== null && $item->track_inventory ? ItemType::Inventory : ($existing ?? ItemType::Service);
        }

        $tracking = (bool) $data['track_inventory'];

        if ($tracking) {
            return ItemType::Inventory;
        }

        return $existing === null || $existing === ItemType::Inventory ? ItemType::Service : $existing;
    }

    /**
     * The fields each type can't do without. The forms and API requests check
     * these too; this is the last line for any other caller.
     *
     * @param  array<string, mixed>  $data
     */
    protected function ensureTypeFields(ItemType $type, array $data): void
    {
        if ($type->requiresIncomeAccount() && empty($data['income_account_id'])) {
            throw ValidationException::withMessages([
                'income_account_id' => __('Choose an account for this item.'),
            ]);
        }

        if ($type === ItemType::Payment && empty($data['deposit_account_id'])) {
            throw ValidationException::withMessages([
                'deposit_account_id' => __('Choose where this payment is deposited.'),
            ]);
        }
    }

    /**
     * An item already on a document can't become, or stop being, a Subtotal,
     * Discount or Payment item: re-saving those documents would change what their
     * lines mean (a sold line turning into a discount, say). QuickBooks refuses the
     * same change.
     */
    protected function ensureTypeChangeAllowed(ItemType $type, ?Item $item): void
    {
        if (! $item || ! $item->exists || $item->type === $type) {
            return;
        }

        if (! $item->type->isSpecialLine() && ! $type->isSpecialLine()) {
            return;
        }

        $reference = RecordReferences::firstReference(ItemReferenceRegistry::class, (int) $item->id);

        if ($reference !== null) {
            throw ValidationException::withMessages([
                'type' => __('This item is already used on :where, so it can’t change to or from a :type item.', [
                    'where' => RecordReferences::describe($reference),
                    'type' => ($type->isSpecialLine() ? $type : $item->type)->label(),
                ]),
            ]);
        }
    }

    /**
     * The account given, or the one the item has: on an update that doesn't
     * send it, which must not move the item to the organization's default, and
     * on an item that stops being tracked, whose old documents still use it.
     *
     * @param  array<string, mixed>  $data
     */
    private function inventoryAccountId(string $field, bool $tracking, array $data, ?Item $item): ?int
    {
        $id = $tracking && array_key_exists($field, $data) ? $data[$field] : $item?->getAttribute($field);

        return $id === null ? null : (int) $id;
    }

    /**
     * While an item has stock, its value sits in its inventory account and only
     * a sale or an adjustment of a tracked item takes it out. Stop tracking the
     * item, or give it another account, and that value is left behind.
     */
    private function ensureStockStaysAccountedFor(bool $tracking, ?int $accountId, ?Item $item, Company $company): void
    {
        if (! $item || ! $item->exists) {
            return;
        }

        $default = $company->default_inventory_asset_account_id;
        $now = (int) ($item->inventory_asset_account_id ?? ($item->track_inventory ? $default : null));
        $new = (int) ($accountId ?? $default);

        $onHand = $this->inventoryAccount->onHand($item);
        $quantity = ['quantity' => Quantity::format(number_format($onHand, 4, '.', ''))];

        if (! $tracking) {
            if ($item->track_inventory && $onHand !== 0.0) {
                throw ValidationException::withMessages([
                    'type' => $onHand > 0
                        ? __('This item still has :quantity in stock, so it must stay an Inventory item. Bring its stock to zero first, with a sale or a stock adjustment.', $quantity)
                        : __('This item has :quantity in stock, so it must stay an Inventory item. Bring its stock to zero first, with a purchase or a stock adjustment.', $quantity),
                ]);
            }

            return;
        }

        // An older version took the account away from an item that stopped being tracked.
        if ($now === 0 && $onHand === 0.0) {
            $now = $this->inventoryAccount->postedTo($item);
        }

        if ($now === 0 || $now === $new) {
            return;
        }

        if (! $this->inventoryAccount->canChange($item, $new)) {
            throw ValidationException::withMessages([
                'inventory_asset_account_id' => $onHand > 0
                    ? __('This item still has :quantity in stock, and its value would stay in the old inventory account. Bring its stock to zero first, with a sale or a stock adjustment, then change the account.', $quantity)
                    : __('This item has :quantity in stock, and its value would stay in the old inventory account. Bring its stock to zero first, with a purchase or a stock adjustment, then change the account.', $quantity),
            ]);
        }

        $this->inventoryAccount->change($item, $now, $new);
    }
}
