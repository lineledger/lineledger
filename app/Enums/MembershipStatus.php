<?php

namespace App\Enums;

use App\Models\Member;
use App\Support\Translation\StatusCopy;

/**
 * Derived lifecycle of a membership. Never persisted — computed from the member's
 * term dates and cancellation on {@see Member::effectiveStatus()}.
 */
enum MembershipStatus: string
{
    case Active = 'active';
    case Lapsed = 'lapsed';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    /** French agrees these with "adhésion", which is feminine. */
    public function label(): string
    {
        return match ($this) {
            self::Active => StatusCopy::inContext('Active', __('Active (membership)')),
            self::Lapsed => __('Lapsed'),
            self::Expired => StatusCopy::inContext('Expired', __('Expired (membership)')),
            self::Cancelled => StatusCopy::inContext('Cancelled', __('Cancelled (membership)')),
        };
    }

    /**
     * Flux badge colour for this status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Active => 'green',
            self::Lapsed => 'amber',
            self::Expired => 'red',
            self::Cancelled => 'zinc',
        };
    }
}
