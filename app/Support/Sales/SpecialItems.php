<?php

namespace App\Support\Sales;

use App\Enums\ItemType;
use App\Models\Item;
use Illuminate\Validation\ValidationException;

/**
 * Guards for places that take a single item but can't hold a Subtotal, Discount or
 * Payment item, such as a billable time entry. CompanyScope keeps the lookup
 * inside the current company.
 */
final class SpecialItems
{
    public static function refuse(mixed $itemId, string $field = 'item_id'): void
    {
        if ($itemId === null || $itemId === '') {
            return;
        }

        $type = Item::query()->whereKey((int) $itemId)->value('type');
        $type = $type instanceof ItemType ? $type : ItemType::tryFrom((string) $type);

        if ($type?->isSpecialLine()) {
            throw ValidationException::withMessages([
                $field => __('A :type item can only be used on a sales form.', ['type' => $type->label()]),
            ]);
        }
    }
}
