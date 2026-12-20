<?php

namespace App\Enums;

use App\Support\Translation\StatusCopy;

/**
 * Whether a donation is cash or a gift-in-kind. Cash receipts are record-only
 * (the money is booked elsewhere); a stand-alone in-kind receipt posts the gift
 * to the GL at fair market value, but one spawned from a donation never does —
 * the donation already booked it.
 */
enum GiftType: string
{
    case Cash = 'cash';
    case InKind = 'in_kind';

    public function label(): string
    {
        return match ($this) {
            self::Cash => StatusCopy::inContext('Cash', __('Cash (gift type)')), // plain "Cash" is the account
            self::InKind => __('Gift in kind'),
        };
    }
}
