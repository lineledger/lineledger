<?php

namespace App\Exceptions\Inventory;

use App\Contracts\ClientSafeException;
use App\Models\Item;
use App\Support\Api\ProblemType;
use App\Support\Quantity;
use RuntimeException;

/**
 * Voiding, deleting or changing a document would take back stock that has
 * since been sold or used. On hand never goes below zero, so it is refused.
 */
class StockInUseException extends RuntimeException implements ClientSafeException
{
    /**
     * FIFO: what the document received is its own layer, and some of it is gone.
     */
    public static function consumed(Item $item, float $used, float $received): self
    {
        return new self(__('Some of the stock this document brought in has been sold or used since (:item: :used of :received), so its quantity and cost can’t be changed or taken back. Void the sales or adjustments that used it first.', [
            'item' => $item->name,
            'used' => self::quantity($used),
            'received' => self::quantity($received),
        ]));
    }

    /**
     * Weighted average: the units on hand are all alike, so what counts is
     * whether enough of them are left.
     */
    public static function notEnoughLeft(Item $item, float $takenBack, float $onHand): self
    {
        return new self(__('This would take :quantity of :item back out of stock, but the quantity on hand is :onhand: the rest has been sold or used since. Void the sales or adjustments that used it first.', [
            'item' => $item->name,
            'quantity' => self::quantity($takenBack),
            'onhand' => self::quantity($onHand),
        ]));
    }

    public function clientSafeMessage(): string
    {
        return 'Stock this document brought in has been sold or used since, so it cannot be changed or taken back.';
    }

    public function problemType(): ProblemType
    {
        return ProblemType::InsufficientStock;
    }

    private static function quantity(float $quantity): string
    {
        return Quantity::format(number_format($quantity, 4, '.', ''));
    }
}
