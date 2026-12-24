<?php

namespace App\Enums;

use App\Support\Translation\StatusCopy;

enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Partial = 'partial';
    case Paid = 'paid';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Posted => __('Posted'),
            self::Partial => __('Partial'),
            self::Paid => __('Paid'),
            self::Void => StatusCopy::void(feminine: true),
        };
    }

    public function isOpen(): bool
    {
        return in_array($this, [self::Posted, self::Partial]);
    }
}
