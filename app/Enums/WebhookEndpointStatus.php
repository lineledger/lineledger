<?php

namespace App\Enums;

/**
 * Whether a webhook endpoint is being sent events. A person pauses and
 * resumes one; LineLedger alone switches one to Disabled, after a run of
 * failed deliveries, and a person turns it back on.
 */
enum WebhookEndpointStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    case Disabled = 'disabled';

    public function label(): string
    {
        return match ($this) {
            self::Active => __('Active'),
            self::Paused => __('Paused'),
            self::Disabled => __('Disabled'),
        };
    }
}
