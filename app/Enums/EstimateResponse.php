<?php

namespace App\Enums;

/**
 * What a customer answered through the link in an estimate email.
 */
enum EstimateResponse: string
{
    case Accepted = 'accepted';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Accepted => __('Accepted'),
            self::Rejected => __('Rejected'),
        };
    }

    /** The status the estimate takes. */
    public function status(): EstimateStatus
    {
        return match ($this) {
            self::Accepted => EstimateStatus::Accepted,
            self::Rejected => EstimateStatus::Rejected,
        };
    }
}
