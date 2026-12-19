<?php

namespace App\Support\Webhooks;

/**
 * The `LineLedger-Signature` header: `t=<unix time>,v1=<signature>`, where the
 * signature is the hex HMAC-SHA256 of "<t>.<raw body>" keyed with the
 * endpoint's secret. The time is signed too, so a receiver can refuse an old
 * request replayed later.
 */
final class WebhookSignature
{
    public const string HEADER = 'LineLedger-Signature';

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function header(string $secret, int $timestamp, string $body): string
    {
        return 't='.$timestamp.',v1='.self::sign($secret, $timestamp, $body);
    }
}
