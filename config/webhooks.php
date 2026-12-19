<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Outbound webhooks
    |--------------------------------------------------------------------------
    |
    | An organization registers addresses (Settings → Webhooks, or
    | /api/v1/webhook-endpoints) that LineLedger calls when a record the REST
    | API serves is created, changed or deleted.
    |
    */

    // Most endpoints one organization may register.
    'max_endpoints' => (int) env('WEBHOOKS_MAX_ENDPOINTS', 10),

    /*
    |--------------------------------------------------------------------------
    | Where a webhook may be sent
    |--------------------------------------------------------------------------
    |
    | These addresses are typed by members, so App\Support\Http\OutboundUrlGuard
    | checks each one when it is saved and again every time it is called. By
    | default only https:// addresses on the public internet are accepted.
    |
    | allow_http: also accept http:// (local development).
    |
    | allow_private_addresses: also accept loopback, private (10/8, 172.16/12,
    | 192.168/16, fc00::/7), carrier-grade NAT (100.64/10) and this server's
    | own addresses, for an install whose receivers live on its own private
    | network. Link-local addresses, the cloud metadata services (wherever
    | their addresses sit), multicast and reserved ranges are refused whatever
    | this says.
    |
    */

    'allow_http' => (bool) env('WEBHOOKS_ALLOW_HTTP', false),

    'allow_private_addresses' => (bool) env('WEBHOOKS_ALLOW_PRIVATE_ADDRESSES', false),

    /*
    |--------------------------------------------------------------------------
    | Delivery
    |--------------------------------------------------------------------------
    |
    | Seconds allowed to connect and for the whole request. Redirects are never
    | followed.
    |
    */

    'connect_timeout' => (int) env('WEBHOOKS_CONNECT_TIMEOUT', 5),

    'timeout' => (int) env('WEBHOOKS_TIMEOUT', 10),

    // Seconds to wait before each retry of a failed delivery: the first
    // attempt, then one more per entry (nine attempts over about 23 hours).
    'retry_delays' => [60, 300, 900, 3600, 7200, 14400, 28800, 28800],

    // An endpoint is switched to "disabled" once BOTH are true: it has failed
    // this many attempts in a row with no success in between, and it has been
    // failing for at least this many hours. The count alone would switch an
    // endpoint off after a burst of events during a one-minute outage.
    'disable_after_failures' => (int) env('WEBHOOKS_DISABLE_AFTER_FAILURES', 20),

    'disable_after_hours' => (int) env('WEBHOOKS_DISABLE_AFTER_HOURS', 24),

    // Test events and "send again" a person may trigger per organization per
    // minute, from the page and the API together.
    'manual_sends_per_minute' => (int) env('WEBHOOKS_MANUAL_SENDS_PER_MINUTE', 6),

    // Days a delivery stays in the log before webhooks:prune deletes it.
    'retention_days' => (int) env('WEBHOOKS_RETENTION_DAYS', 30),

];
