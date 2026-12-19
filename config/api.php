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

    // POST /api/v1/batch: several operations in one request, each run as if
    // it had been sent on its own. See App\Support\Api\Batch\BatchRunner.
    'batch' => [

        // The most operations one batch may carry. Each one can post to the
        // ledger, so a batch runs for as long as that many requests would.
        'max_operations' => (int) env('API_BATCH_MAX_OPERATIONS', 50),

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

    ],

];
