<?php

namespace App\Support\Api\Batch;

use App\Http\Middleware\AuthenticateApiKey;
use App\Services\Access\PermissionResolver;
use App\Support\Access\ApiViewer;
use App\Support\Access\PayrollDetail;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Runs the operations of a POST /api/v1/batch in order, each through the HTTP
 * kernel as a request of its own: the global middleware (trusted hosts and
 * proxies, trimmed strings), then its route's whole stack (the API key, its
 * scopes, its creator's permissions, validation, Idempotency-Key, If-Match,
 * the edit lock), and, for anything thrown, the problem response a top-level
 * call gets. Nothing here re-implements a check, so an operation can't be
 * treated differently from the same request sent alone. No transaction spans
 * operations: each commits or fails by itself, and several go through
 * EditLockManager, which must never run inside one.
 *
 * The app assumes one request per process, so whatever it keeps for "the
 * request" is cleared before each operation and the batch's own is put back
 * at the end:
 *
 *  - the container's `request`, which FormRequests, the URL generator, the
 *    paginator, IdempotencyClaims and Preconditions all read: the kernel binds
 *    each operation's;
 *  - `current_company`, `current_api_key` and the key's permissions
 *    (ApiViewer), bound by the API middleware: forgotten, so an operation
 *    starts unauthenticated and authenticates itself;
 *  - the permission and payroll-detail memos (PermissionResolver,
 *    PayrollDetail): forgotten, so one operation's write is seen by the next;
 *  - the route's cached controller, and the posters it holds: flushed;
 *  - the router's current route and request: put back afterwards.
 *
 * A holder added later (a container instance bound per request, a scoped
 * memo, a static) needs a decision recorded in BatchRequestStateGuardTest,
 * which fails until it has one, and belongs in forgetRequestState() if that
 * decision is to reset it.
 *
 * Four limits keep a batch from doing what its operations could not do
 * alone:
 *
 *  - It stays on routes that take the API key. An operation is refused when
 *    the request built for it has another base URL than the batch's, a path
 *    outside the API's prefix, or a route without `auth.api_key`. That is
 *    decided on the request Symfony built and the route the router matches,
 *    not on how the path was spelt (see refusal()).
 *  - It keeps only each operation's status, headers and body text
 *    (BatchResult), not its response object.
 *  - It stops starting operations once the time budget is spent
 *    (`api.batch.time_budget_seconds`). The ones left are answered 503
 *    operation-not-run in their places, so the batch still answers with an
 *    entry for every operation before a PHP or proxy timeout would cut it
 *    off and leave the client not knowing which of them ran.
 *  - It stops the same way once the answers it has collected reach the
 *    response budget (`api.batch.response_budget_mb`). They are all held until
 *    the last operation ends and then joined, so fifty pages of large records
 *    would run PHP out of memory with the writes before them already saved.
 *    Whatever ran is reported: the answer that passes the budget goes in
 *    whole, and one that is larger than the entire budget, wherever it comes
 *    in the batch, is replaced by what it did (BatchResult::withoutItsAnswer())
 *    and takes no room from the rest. So a reply stays under twice the budget.
 *
 * Two things the kernel does per request stay as they are: it fires
 * RequestHandled for each operation, and restarts the clock that request
 * lifecycle handlers measure from. Neither is restored, since both only feed
 * monitoring.
 */
final class BatchRunner
{
    /** Bound by the API middleware for the request being handled. */
    private const array REQUEST_BINDINGS = ['current_company', 'current_api_key', ApiViewer::BINDING];

    public function __construct(
        private readonly Application $app,
        private readonly Kernel $kernel,
        private readonly Router $router,
    ) {}

    /**
     * Seconds after which a batch starts no further operation. An operation
     * that has started is always finished.
     */
    public static function timeBudgetSeconds(): int
    {
        return max(1, (int) config('api.batch.time_budget_seconds', 20));
    }

    /**
     * Megabytes of collected answers after which a batch starts no further
     * operation, and the largest answer one operation may have in it.
     */
    public static function responseBudgetMegabytes(): int
    {
        return max(1, (int) config('api.batch.response_budget_mb', 16));
    }

    /**
     * @param  list<BatchOperation>  $operations
     * @param  string  $prefix  what each operation's path is relative to: `/api/v1`
     * @return list<BatchResult> one per operation, in order
     */
    public function run(array $operations, string $prefix): array
    {
        /** @var Request $batch */
        $batch = $this->app->make('request');
        $route = $this->router->current();
        $routedRequest = $this->router->getCurrentRequest();

        $bound = [];
        foreach (self::REQUEST_BINDINGS as $binding) {
            if ($this->app->bound($binding)) {
                $bound[$binding] = $this->app->make($binding);
            }
        }

        // Carbon's clock, so a test can let time pass inside an operation.
        $stopAt = now()->getTimestampMs() + self::timeBudgetSeconds() * 1000;
        $room = self::responseBudgetMegabytes() * 1024 * 1024;
        $results = [];

        try {
            foreach ($operations as $operation) {
                $results[] = $result = match (true) {
                    now()->getTimestampMs() >= $stopAt => $this->outOfTime($batch),
                    $room <= 0 => $this->outOfRoom($batch),
                    default => $this->handle($batch, $operation, $prefix),
                };

                if ($result->ran) {
                    $room -= strlen($result->content);
                }
            }

            return $results;
        } finally {
            $this->forgetRequestState();

            foreach ($bound as $binding => $instance) {
                $this->app->instance($binding, $instance);
            }

            // Rebinding also hands the batch's request back to the URL generator.
            $this->app->instance('request', $batch);
            Facade::clearResolvedInstance('request');

            $this->restoreRouter($route, $routedRequest);

            // A validator given an after() check holds itself, and through it
            // the body it checked, parsed, until PHP looks for such cycles.
            // Every create and update has one (AcceptsMetadata), and the reply
            // is about to need that memory.
            gc_collect_cycles();
        }
    }

    private function handle(Request $batch, BatchOperation $operation, string $prefix): BatchResult
    {
        $this->forgetRequestState();
        $transactions = DB::transactionLevel();
        $request = null;

        try {
            $request = BatchOperationRequest::make($batch, $operation, $prefix);

            // Reduced at once: the response, and the models it was built from, go here.
            $result = BatchResult::of($this->refusal($batch, $request, $prefix) ?? $this->kernel->handle($request));
            $megabytes = self::responseBudgetMegabytes();

            return strlen($result->content) > $megabytes * 1024 * 1024
                ? $result->withoutItsAnswer($operation->method === 'GET', $megabytes, $request)
                : $result;
        } catch (Throwable $e) {
            // The kernel renders whatever an operation throws. This is for a
            // failure outside it (building the request, or the rendering
            // itself): still that operation's alone.
            report($e);

            return BatchResult::of(ProblemResponse::make(ProblemType::InternalError, 'This request could not be completed.', request: $request ?? $batch));
        } finally {
            // A transaction left open would have died with the operation's own
            // process; here it would swallow the operations after it.
            while (DB::transactionLevel() > $transactions) {
                DB::rollBack();
            }

            $route = $request?->route();

            if ($route instanceof Route) {
                $route->flushController();
            }
        }
    }

    /**
     * Why the operation may not run in a batch at all, or null when it may.
     *
     * BatchOperationPath turns away a full URL and `..` when the envelope is
     * validated, but what a path reaches is settled by Symfony and the router,
     * not by its spelling. Where the front controller isn't a prefix of the
     * address (a document root above `public/`, rewritten to
     * `public/index.php`), a path with `/public/index.php/` in it is read as
     * naming the script again, and what follows becomes the whole path:
     * `/x/public/index.php/up` would be the health check. And a route under
     * /api/v1 that takes no key (the OpenAPI document; an endpoint that hands
     * out a key in exchange for a code) is not something a batch should fetch
     * with the caller's key and copy into its answer. So the answer is read
     * off the built request and the route the router gives it, the same one
     * it will give the kernel a moment later.
     */
    private function refusal(Request $batch, Request $request, string $prefix): ?Response
    {
        if (! BatchOperationRequest::staysWithin($batch, $request, $prefix)) {
            return $this->refused($request, 'This path leads outside '.$prefix.', so it can\'t be part of a batch.');
        }

        try {
            $route = $this->router->getRoutes()->match($request);
        } catch (HttpExceptionInterface) {
            // No such route, or not with this method: the kernel answers that as it would alone.
            return null;
        }

        if (! in_array(AuthenticateApiKey::class, $this->router->gatherRouteMiddleware($route), true)) {
            return $this->refused($request, 'This path isn\'t an endpoint that takes the API key, so it can\'t be part of a batch. Call it on its own.');
        }

        return null;
    }

    private function refused(Request $request, string $message): Response
    {
        return ProblemResponse::make(ProblemType::ValidationFailed, $message, ['errors' => ['path' => [$message]]], request: $request);
    }

    /**
     * The answer for an operation the batch ran out of time to start.
     */
    private function outOfTime(Request $batch): BatchResult
    {
        $seconds = self::timeBudgetSeconds();

        return $this->notRun($batch, sprintf(
            'This operation was not run: the batch had been running for %d %s, and starts no more after that. Nothing was changed by it. Send it again in another batch.',
            $seconds,
            $seconds === 1 ? 'second' : 'seconds',
        ));
    }

    /**
     * The answer for an operation the batch had no room left to report.
     *
     * Sending the whole batch again would not reach it either: the operations
     * before it would be replayed, as large as they were.
     */
    private function outOfRoom(Request $batch): BatchResult
    {
        return $this->notRun($batch, sprintf(
            'This operation was not run: the answers to the operations before it had reached %d MB, and the batch starts no more after that. Nothing was changed by it. Send it again in another batch, without the operations that ran.',
            self::responseBudgetMegabytes(),
        ));
    }

    private function notRun(Request $batch, string $detail): BatchResult
    {
        return BatchResult::of(ProblemResponse::make(
            ProblemType::OperationNotRun,
            $detail,
            headers: ['Retry-After' => '1'],
            request: $batch,
        ), ran: false);
    }

    private function forgetRequestState(): void
    {
        foreach (self::REQUEST_BINDINGS as $binding) {
            $this->app->forgetInstance($binding);
        }

        $this->app->forgetInstance(PermissionResolver::class);
        PayrollDetail::forget();
    }

    /**
     * The router has no setter for these: dispatching is the only thing that
     * moves them, and dispatching an operation moved them off the batch.
     */
    private function restoreRouter(?Route $route, ?Request $request): void
    {
        (function () use ($route, $request): void {
            $this->current = $route;
            $this->currentRequest = $request;
        })->call($this->router);

        $route === null
            ? $this->app->forgetInstance(Route::class)
            : $this->app->instance(Route::class, $route);
    }
}
