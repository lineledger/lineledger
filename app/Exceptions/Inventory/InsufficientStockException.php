<?php

namespace App\Exceptions\Inventory;

use App\Contracts\ClientSafeException;
use App\Models\Item;
use App\Support\Api\ProblemType;
use RuntimeException;

class InsufficientStockException extends RuntimeException implements ClientSafeException
{
    public function __construct(
        public readonly Item $item,
        public readonly string $requestedQty,
        public readonly string $availableQty,
    ) {
        parent::__construct(__('Insufficient stock for :name (SKU :sku): requested :requested, on hand :available.', ['name' => $item->name, 'sku' => $item->sku ?? '—', 'requested' => $requestedQty, 'available' => $availableQty]));
    }

    public static function for(Item $item, string $requestedQty, string $availableQty): self
    {
        return new self($item, $requestedQty, $availableQty);
    }

    public function clientSafeMessage(): string
    {
        return __('Insufficient stock to complete this transaction.');
    }

    public function problemType(): ProblemType
    {
        return ProblemType::InsufficientStock;
    }
}
