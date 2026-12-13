<?php

namespace App\Enums;

/**
 * QuickBooks-style product/service typing. Inventory is the only type that tracks
 * quantity on hand and posts COGS; Service, Non-inventory and Other charge are flat
 * sell-through lines. Bundle is QuickBooks' Group: other items sold together
 * (expanded into component lines on a sale).
 *
 * Subtotal, Discount and Payment are QuickBooks Desktop's special sales-form items.
 * They don't describe something sold; they shape the lines around them:
 *  - Subtotal adds up the lines above it, back to the previous subtotal. No GL effect.
 *  - Discount takes a fixed amount or a percentage off the line above it (often a
 *    subtotal), posting to its own account with its own tax code.
 *  - Payment records money taken at the time of sale, lowering the balance due.
 */
enum ItemType: string
{
    case Service = 'service';
    case NonInventory = 'non_inventory';
    case OtherCharge = 'other_charge';
    case Inventory = 'inventory';
    case Bundle = 'bundle';
    case Subtotal = 'subtotal';
    case Discount = 'discount';
    case Payment = 'payment';

    public function label(): string
    {
        return match ($this) {
            self::Service => __('Service'),
            self::NonInventory => __('Non-inventory'),
            self::OtherCharge => __('Other charge'),
            self::Inventory => __('Inventory'),
            self::Bundle => __('Bundle'),
            self::Subtotal => __('Subtotal'),
            self::Discount => __('Discount'),
            self::Payment => __('Payment'),
        };
    }

    /**
     * The help text shown beside the type on the item form.
     */
    public function description(): string
    {
        return match ($this) {
            self::Service => __('Use for services you charge for or purchase, like specialized labour, consulting hours or professional fees.'),
            self::NonInventory => __('Use for goods you buy but don’t track, like office supplies, or materials for a specific job that you charge back to the customer.'),
            self::OtherCharge => __('Use for miscellaneous labour, material or part charges, such as delivery charges, setup fees and service charges.'),
            self::Inventory => __('Use for goods you purchase, track as inventory and resell.'),
            self::Bundle => __('Use to quickly enter a group of individual items that you often sell together.'),
            self::Subtotal => __('Totals all items above it on a form, up to the last subtotal. Use it to apply a percentage discount or charge to several items.'),
            self::Discount => __('Subtracts a percentage or fixed amount from the line above it, or from a subtotal.'),
            self::Payment => __('Records a partial payment received at the time of sale. It reduces the amount owed on an invoice.'),
        };
    }

    public function tracksInventory(): bool
    {
        return $this === self::Inventory;
    }

    /**
     * Subtotal, Discount and Payment: lines that shape a sales form rather than
     * describe something sold.
     */
    public function isSpecialLine(): bool
    {
        return in_array($this, [self::Subtotal, self::Discount, self::Payment], true);
    }

    /**
     * Whether the item posts to an income account. A Subtotal has no account at
     * all, and a Payment posts to its deposit account instead.
     */
    public function requiresIncomeAccount(): bool
    {
        return ! in_array($this, [self::Subtotal, self::Payment], true);
    }

    /**
     * Whether the item can be bought: offered on bills, purchase orders, vendor
     * credits and time entries. The special sales-form items can't.
     */
    public function purchasable(): bool
    {
        return ! $this->isSpecialLine();
    }

    /**
     * Whether the item can go on the given sales form. A Payment item only makes
     * sense on an invoice, where it lowers the balance the customer owes.
     */
    public function allowedOn(SalesDocumentKind $kind): bool
    {
        return $this !== self::Payment || $kind === SalesDocumentKind::Invoice;
    }

    /**
     * Whether the item can be a component of a bundle.
     */
    public function bundleable(): bool
    {
        return $this !== self::Bundle && ! $this->isSpecialLine();
    }

    /**
     * @return list<string>
     */
    public static function purchasableValues(): array
    {
        return array_values(array_map(
            fn (self $type) => $type->value,
            array_filter(self::cases(), fn (self $type) => $type->purchasable()),
        ));
    }

    /**
     * @return list<string>
     */
    public static function valuesAllowedOn(SalesDocumentKind $kind): array
    {
        return array_values(array_map(
            fn (self $type) => $type->value,
            array_filter(self::cases(), fn (self $type) => $type->allowedOn($kind)),
        ));
    }
}
