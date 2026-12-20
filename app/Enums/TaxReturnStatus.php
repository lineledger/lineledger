<?php

namespace App\Enums;

use App\Support\Translation\StatusCopy;

enum TaxReturnStatus: string
{
    case Draft = 'draft';
    case Filed = 'filed';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Filed => __('Filed'),
            self::Void => StatusCopy::void(feminine: true),
        };
    }

    public function isOpen(): bool
    {
        return $this === self::Filed;
    }
}
