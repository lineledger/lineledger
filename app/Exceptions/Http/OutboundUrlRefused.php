<?php

namespace App\Exceptions\Http;

use App\Support\Http\OutboundUrlGuard;
use RuntimeException;

/**
 * {@see OutboundUrlGuard} will not let the app call this address. The message
 * is written for the person who typed it; `reason` is one of the guard's
 * REASON_* constants.
 */
class OutboundUrlRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
