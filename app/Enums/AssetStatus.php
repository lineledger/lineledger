<?php

namespace App\Enums;

enum AssetStatus: string
{
    case InService = 'in-service';
    case Disposed = 'disposed';
    case Sold = 'sold';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::InService => __('In service'),
            self::Disposed => __('Disposed'),
            self::Sold => __('Sold'),
            self::Lost => __('Lost'),
        };
    }

    public function isRetired(): bool
    {
        return $this !== self::InService;
    }
}
