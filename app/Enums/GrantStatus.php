<?php

namespace App\Enums;

use App\Support\Translation\StatusCopy;

/**
 * Lifecycle of a grant. Draft books no GL; posting the award writes the cash-in /
 * deferral entry; the grant is Active while revenue is being recognized and
 * Completed once fully recognized. Void reverses the award and recognitions.
 */
enum GrantStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Completed = 'completed';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Active => __('Active'),
            self::Completed => __('Completed'),
            self::Void => StatusCopy::void(feminine: true),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'zinc',
            self::Active => 'blue',
            self::Completed => 'green',
            self::Void => 'red',
        };
    }

    public function isDraft(): bool
    {
        return $this === self::Draft;
    }

    public function isPosted(): bool
    {
        return $this === self::Active || $this === self::Completed;
    }
}
