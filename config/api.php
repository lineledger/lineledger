<?php

/*
|--------------------------------------------------------------------------
| REST API (/api/v1)
|--------------------------------------------------------------------------
|
| Tunables for the JSON API. The request limits themselves (60 a minute per
| key, 120 per address) are fixed in App\Http\Middleware\AddRateLimitHeaders.
|
*/

return [

    // The connect link (/connect/authorize): an app sends someone here to
    // approve it and collects its own API key, with nobody copying one. On by
    // default. Off, the link and the consent page say so with a 404, and a
    // code already handed out can't be swapped for a key. Keys that apps have
    // already received are ordinary API keys and keep working; revoke them
    // under Settings → Security → API keys. Anything but a clear yes is off:
    // a switch thrown in a hurry as "off" or "no" must not leave it on.
    'connect' => [
        'enabled' => filter_var(env('CONNECT_LINK_ENABLED', true), FILTER_VALIDATE_BOOL),
    ],

    // POST /api/v1/batch: several operations in one request, each run as if
    // it had been sent on its own. See App\Support\Api\Batch\BatchRunner.
    'batch' => [

        // The most operations one batch may carry. Each one can post to the
        // ledger, so a batch runs for as long as that many requests would.
        'max_operations' => (int) env('API_BATCH_MAX_OPERATIONS', 50),

        // The most kilobytes of JSON a batch may be sent as. A larger one is
        // refused whole (422) before anything runs. Fifty invoices of five
        // lines are about 40 KB. What was sent is held in memory, parsed,
        // while the operations run, and JSON made of tiny arrays takes up to
        // 350 times its length: at the default, that and the largest reply
        // fit a memory_limit of 256M. Raise the two together.
        'max_request_kb' => (int) env('API_BATCH_MAX_REQUEST_KB', 512),

        // How many batch operations one API key may run a minute. A batch
        // counts as a single request against the key's 60 a minute; its
        // operations draw on this allowance instead, and a batch that needs
        // more than is left is refused whole (429) before anything runs.
        'operations_per_minute' => (int) env('API_BATCH_OPERATIONS_PER_MINUTE', 600),

        // Seconds after which a batch starts no further operation. The ones
        // it has not reached are answered 503 operation-not-run in their
        // places, so the batch replies with an entry for every operation
        // before PHP's max_execution_time or a proxy's read timeout would cut
        // it off. An operation that has started is always finished, so keep
        // this well below both.
        'time_budget_seconds' => (int) env('API_BATCH_TIME_BUDGET_SECONDS', 20),

        // Megabytes of answers after which a batch starts no further
        // operation; the ones left are answered 503 operation-not-run, as
        // above. An operation whose own answer is larger than this is
        // reported without it. The answers are held in memory until the last
        // operation ends, then joined and sent, which takes about four times
        // this much. Measured at the defaults, the largest replies peaked at
        // 89 MB with the app itself, and at 215 MB beside the densest JSON
        // max_request_kb lets in. Running out would lose the reply after
        // operations had been saved, so keep this below a sixth of
        // memory_limit. (What an operation needs while it runs, it needs in
        // a batch as well.)
        'response_budget_mb' => (int) env('API_BATCH_RESPONSE_BUDGET_MB', 16),

    ],

];
