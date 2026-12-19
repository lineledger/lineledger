<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\BatchRequest;
use App\Models\CompanyApiKey;
use App\Support\Api\Batch\BatchAllowance;
use App\Support\Api\Batch\BatchResult;
use App\Support\Api\Batch\BatchRunner;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Route;

/**
 * POST /batch: up to fifty operations in one request, for imports that would
 * otherwise spend the key's sixty requests a minute one record at a time.
 *
 * Each operation is a method, a path under /api/v1 and, where it has one, a
 * body. They run in order, each as the request it describes would have run on
 * its own (BatchRunner), and each succeeds or fails by itself: nothing stops
 * at a failure and nothing is rolled back across operations. A batch that ran
 * answers 200 with one entry per operation, holding that operation's status,
 * the headers a client acts on, and its body (BatchResult); a malformed
 * envelope is a 422 (BatchRequest) and nothing runs.
 *
 * The batch needs no scope: every operation is checked on its own route. It
 * is one request against the key's ordinary limit; its operations draw on the
 * key's operations allowance (BatchAllowance), and a batch that needs more
 * than is left is refused whole, 429, before any of it runs.
 */
class BatchController extends ApiController
{
    public function __invoke(BatchRequest $request, BatchAllowance $allowance, BatchRunner $runner): JsonResponse
    {
        $operations = $request->operations();

        /** @var CompanyApiKey $key */
        $key = app('current_api_key');

        // On request(), the request the middleware sees on the way out; $request is a copy.
        $drawn = $allowance->draw($key, count($operations), request());

        if ($drawn['retry_after'] !== null) {
            return ProblemResponse::make(
                ProblemType::RateLimited,
                sprintf(
                    'This batch has %d %s, and this key has only %d left of the %d it may run a minute. Nothing was run. Wait Retry-After seconds, then send it again.',
                    count($operations),
                    count($operations) === 1 ? 'operation' : 'operations',
                    $drawn['remaining'],
                    $drawn['limit'],
                ),
                headers: ['Retry-After' => (string) $drawn['retry_after']],
                request: $request,
            );
        }

        $route = $request->route();
        assert($route instanceof Route);

        // The operations' paths are relative to where the batch itself lives: /api/v1.
        $results = $runner->run($operations, '/'.dirname($route->uri()));

        // Operations the batch had no time or room left to start don't count against the key.
        $allowance->giveBack($key, count(array_filter($results, fn (BatchResult $result): bool => ! $result->ran)), request());

        // Each body goes in as the text its operation sent, and is let go as
        // soon as it has: the answer is never held twice, or as decoded data.
        $json = '{"data":[';
        $separator = '';

        while ($results !== []) {
            $json .= $separator;
            $json .= array_shift($results)->toJson();
            $separator = ',';
        }

        $json .= ']}';

        return JsonResponse::fromJsonString($json);
    }
}
