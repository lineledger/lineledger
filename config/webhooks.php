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
    | On by default. WEBHOOKS_ENABLED=false turns the whole feature off for the
    | installation at once: nothing is sent any more (retries, test events and
    | deliveries already on the queue included), no event is recorded, and the
    | page and the API resource answer 404. Endpoints are kept. Turned back on,
    | they work again: what happened meanwhile is not sent, and a delivery that
    | was waiting still goes if it is within its retry schedule (retry_delays).
    | A queue worker reads this when it starts, so restart it after a change.
    |
    */

    'enabled' => filter_var(env('WEBHOOKS_ENABLED', true), FILTER_VALIDATE_BOOL),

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

    'allow_http' => filter_var(env('WEBHOOKS_ALLOW_HTTP', false), FILTER_VALIDATE_BOOL),

    'allow_private_addresses' => filter_var(env('WEBHOOKS_ALLOW_PRIVATE_ADDRESSES', false), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Delivery
    |--------------------------------------------------------------------------
    |
    | Seconds allowed to connect and for the whole attempt, looking the name up
    | included. Redirects are never followed, and an outbound proxy
    | (HTTPS_PROXY, ALL_PROXY) is never used: it would look the name up itself,
    | past the check above. The server must be able to reach receivers directly.
    |
    | The queue they run on is queue.webhooks (WEBHOOKS_QUEUE).
    |
    */

    'connect_timeout' => (int) env('WEBHOOKS_CONNECT_TIMEOUT', 5),

    'timeout' => (int) env('WEBHOOKS_TIMEOUT', 10),

    // Seconds to wait before each retry of a failed delivery: the first
    // attempt, then one more per entry (nine attempts over about 23 hours). An
    // hour after that a delivery still waiting, for whatever reason, is given up.
    'retry_delays' => [60, 300, 900, 3600, 7200, 14400, 28800, 28800],

    // Most deliveries of one organization on the queue, or being sent, at once.
    // The rest wait in the database and follow as these finish, so however much
    // an organization has to send, other queued work (and other organizations)
    // waits for no more than this many: at most this times the timeout above.
    'max_queued_per_organization' => (int) env('WEBHOOKS_MAX_QUEUED', 3),

    // Most deliveries of all organizations together on the queue at once while
    // webhooks share the default queue (WEBHOOKS_QUEUE empty), so however many
    // organizations have something to send, mail and backups wait for no more
    // than this many. Each place that comes free goes to the organization with
    // the fewest on the queue; the rest wait in the database. A queue of their
    // own needs no such limit, and this is ignored there.
    'max_queued_on_shared_queue' => (int) env('WEBHOOKS_MAX_QUEUED_SHARED', 6),

    // After this many attempts in a row with no answer at all (a timeout, a
    // refused connection) nothing more is sent to an endpoint for a minute, then
    // one delivery tries it again: five minutes more if that fails too, then
    // fifteen at a time. Its other deliveries wait without using up an attempt.
    'hold_after_unanswered' => (int) env('WEBHOOKS_HOLD_AFTER_UNANSWERED', 3),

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
