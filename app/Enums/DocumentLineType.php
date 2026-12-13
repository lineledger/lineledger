<?php

namespace App\Enums;

use App\Models\Item;

/**
 * What a sales-form line is. Standard lines sell something; the others are
 * QuickBooks Desktop's special items (see ItemType). The type is copied from the
 * line's item when the document is saved, never taken from the client, and kept
 * on the line so a saved document doesn't change meaning if the item is edited.
 *
 * How each stores its money:
 *  - Standard: quantity × rate, less any line discount, taxed as usual.
 *  - Subtotal: no account, every amount zero; the amount shown is worked out
 *    from the lines above (DocumentLineSequence).
 *  - Discount: quantity 1 at a negative rate, taxed with its own tax code, so its
 *    subtotal and tax are negative and post as debits.
 *  - Payment: the amount received in unit_price_cents, every computed amount zero;
 *    the money moves through the customer receipt it creates.
 */
enum DocumentLineType: string
{
    case Standard = 'standard';
    case Subtotal = 'subtotal';
    case Discount = 'discount';
    case Payment = 'payment';

    public static function forItem(?Item $item): self
    {
        return self::forItemType($item?->type);
    }

    public static function forItemType(ItemType|string|null $type): self
    {
        if (is_string($type)) {
            $type = ItemType::tryFrom($type);
        }

        return match ($type) {
            ItemType::Subtotal => self::Subtotal,
            ItemType::Discount => self::Discount,
            ItemType::Payment => self::Payment,
            default => self::Standard,
        };
    }

    /**
     * Whether the line's amounts are income: Standard and Discount lines post to
     * the ledger and count as sales; Subtotal and Payment lines never do.
     */
    public function postsIncome(): bool
    {
        return $this === self::Standard || $this === self::Discount;
    }

    /**
     * Whether quantity, rate and the per-line discount/markup apply.
     */
    public function hasQuantity(): bool
    {
        return $this === self::Standard;
    }

    public function isSpecial(): bool
    {
        return $this !== self::Standard;
    }

    public static function fromLine(mixed $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        return self::tryFrom((string) $value) ?? self::Standard;
    }
}
