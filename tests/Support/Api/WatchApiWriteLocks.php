<?php

namespace Tests\Support\Api;

use App\Support\Api\OrganizationWriteLock;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ShowsLocks;

/**
 * Watches every API request a test under Feature/Api/V1 makes: one that writes
 * must do so in a transaction whose first statement locks its organization
 * ({@see OrganizationWriteLock}), and one that reads must not take that lock.
 * Runs as a middleware so that it sees the requests, not what the test itself
 * does between them.
 */
final class WatchApiWriteLocks
{
    /** What a request writes outside its transaction on purpose, each in one statement of its own. */
    private const array OUTSIDE = ['api_idempotency_keys', 'company_api_keys', 'edit_locks'];

    /** @var list<string> */
    private static array $violations = [];

    /** @var array<string, true> names of the write routes that answered 2xx */
    private static array $written = [];

    /** @var list<array{sql: string, bindings: array<int, mixed>}> the first statement of each outermost transaction of the last request */
    private static array $first = [];

    private static ?Request $request = null;

    private static int $level = 0;

    private static bool $begun = false;

    public static function watch(): void
    {
        self::$violations = self::$written = self::$first = [];
        self::$request = null;
        ShowsLocks::inQueryLog();

        Event::listen(QueryExecuted::class, self::see(...));

        foreach ([TransactionCommitted::class, TransactionRolledBack::class] as $end) {
            Event::listen($end, function (): void {
                self::$begun = self::$begun && DB::transactionLevel() > self::$level;
            });
        }
    }

    public function handle(Request $request, Closure $next): Response
    {
        self::$request = $request;
        self::$level = DB::transactionLevel();
        self::$begun = false;
        self::$first = [];

        try {
            $response = $next($request);
        } finally {
            self::$request = null;
        }

        if (! $request->isMethodSafe() && $response->isSuccessful()) {
            self::$written[(string) $request->route()?->getName()] = true;
        }

        return $response;
    }

    /** What a test does in the middle of a request as another one or the web app would: not the request's own. */
    public static function asSomeoneElse(Closure $other): mixed
    {
        [$request, self::$request] = [self::$request, null];

        try {
            return $other();
        } finally {
            self::$request = $request;
        }
    }

    private static function see(QueryExecuted $query): void
    {
        if (self::$request === null) {
            return;
        }

        $what = self::$request->method().' '.self::$request->route()?->uri().': '.$query->sql;
        $locksOrganization = preg_match('/from [`"]companies[`"] where [`"]id[`"] = \?.*for update/i', $query->sql) === 1;

        if (self::$request->isMethodSafe()) {
            if ($locksOrganization) {
                self::$violations[] = 'a read took the lock: '.$what;
            }

            return;
        }

        if (DB::transactionLevel() > self::$level) {
            if (! self::$begun) {
                self::$begun = true;
                self::$first[] = ['sql' => $query->sql, 'bindings' => $query->bindings];

                if (! $locksOrganization || (int) $query->bindings[0] !== (int) app('current_company')->id) {
                    self::$violations[] = 'a transaction began with another statement: '.$what;
                }
            }

            return;
        }

        if (preg_match('/^\s*(?:insert|update|delete|replace)\b[^`"]*[`"](\w+)/i', $query->sql, $table) && ! in_array($table[1], self::OUTSIDE, true)) {
            self::$violations[] = 'a write in no transaction (use ApiController::writing()): '.$what;
        }
    }

    /** @return list<string> */
    public static function violations(): array
    {
        return array_values(array_unique(self::$violations));
    }

    /** @return list<string> */
    public static function writtenRoutes(): array
    {
        return array_keys(self::$written);
    }

    /** @return list<array{sql: string, bindings: array<int, mixed>}> */
    public static function firstStatements(): array
    {
        return self::$first;
    }
}
