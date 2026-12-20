<?php

namespace App\Enums;

use App\Support\Translation\StatusCopy;

enum CreditMemoStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Posted => __('Posted'),
            self::Void => StatusCopy::void(feminine: true),
        };
    }

    public function isOpen(): bool
    {
        return $this === self::Posted;
    }
}
