<?php

namespace App\Enums;

/**
 * Where one delivery of one event to one endpoint stands: still to be sent or
 * retried, answered with a 2xx, or given up on.
 */
enum WebhookDeliveryStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Pending'),
            self::Succeeded => __('Delivered'),
            self::Failed => __('Failed'),
        };
    }
}
