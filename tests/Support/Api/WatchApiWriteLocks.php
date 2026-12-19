<?php

namespace Tests\Support\Api;

use App\Concerns\HasRowVersion;
use App\Support\Api\OrganizationWriteLock;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ShowsLocks;

/**
 * Watches every API request a test under Feature/Api/V1 makes: one that writes
 * must do so in a transaction whose first statement is its organization's lock
 * ({@see OrganizationWriteLock}), and one that reads must not take it. A write
 * about a record must then lock that record's row before any plain read: on
 * MySQL a plain read fixes what the transaction sees, and someone in the web app
 * may be saving the record. And it must have compared the record's version with
 * the one the request read. Runs as a middleware so that it sees the requests,
 * not what the test itself does between them.
 */
final class WatchApiWriteLocks
{
    /**
     * What a request writes outside its transaction on purpose, each in one
     * statement of its own. `webhook_deliveries` is there because a delivery is
     * marked as handed to the queue once the write that caused it has committed.
     */
    private const array OUTSIDE = ['api_idempotency_keys', 'api_write_locks', 'company_api_keys', 'edit_locks', 'webhook_deliveries'];

    /** @var list<string> */
    private static array $violations = [];

    /** @var array<string, true> names of the write routes that answered 2xx */
    private static array $written = [];

    /** @var list<array{sql: string, bindings: array<int, mixed>}> the first statement of each outermost transaction of the last request */
    private static array $first = [];

    private static ?Request $request = null;

    private static int $level = 0;

    private static bool $begun = false;

    /** The table of the record in the URL, until its row is locked. */
    private static ?string $unlocked = null;

    /**
     * Jobs running now. On the sync queue one runs inside the request that
     * dispatched it, but what it writes is its own: a webhook's outcome, on the
     * endpoint it went to, is written after an HTTP call that nothing may wait
     * for with the organization locked.
     */
    private static int $jobs = 0;

    public static function watch(): void
    {
        self::$violations = self::$written = self::$first = [];
        self::$request = null;
        self::$jobs = 0;
        ShowsLocks::inQueryLog();

        Event::listen(QueryExecuted::class, self::see(...));
        Event::listen(JobProcessing::class, fn () => self::$jobs++);
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], fn () => self::$jobs--);

        foreach ([TransactionCommitted::class, TransactionRolledBack::class] as $end) {
            Event::listen($end, function (object $event): void {
                if (self::$request !== null && self::$begun && DB::transactionLevel() === self::$level && $event instanceof TransactionCommitted && self::leftUnchecked()) {
                    self::$violations[] = 'a write whose record was never checked against the version read (OrganizationWriteLock::documentLocked()): '.self::$request->method().' '.self::$request->route()?->uri();
                }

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
        self::$unlocked = null;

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
        if (self::$request === null || self::$jobs > 0) {
            return;
        }

        $what = self::$request->method().' '.self::$request->route()?->uri().': '.$query->sql;
        $locksOrganization = self::isTheLock($query->sql);

        if (self::$request->isMethodSafe()) {
            if ($locksOrganization) {
                self::$violations[] = 'a read took the lock: '.$what;
            }

            return;
        }

        if (DB::transactionLevel() > self::$level) {
            if (! self::$begun) {
                self::$begun = true;
                self::$unlocked = self::$first === [] ? self::recordTable() : null;
                self::$first[] = ['sql' => $query->sql, 'bindings' => $query->bindings];

                // The connect link's exchange has no key to name its organization (ConnectTokenTest checks which it locks).
                $another = $locksOrganization && app()->bound('current_company') && (int) $query->bindings[0] !== (int) app('current_company')->id;

                if (! $locksOrganization || $another) {
                    self::$violations[] = 'a transaction began with another statement: '.$what;
                }
            } elseif (self::$unlocked !== null) {
                $locks = ! str_starts_with(strtolower(ltrim($query->sql)), 'select') || stripos($query->sql, 'for update') !== false;

                if (! $locks) {
                    self::$violations[] = 'a plain read before the record in the URL was locked: '.$what;
                }

                if (! $locks || preg_match('/(?:from|into|update) [`"]'.self::$unlocked.'[`"]/i', $query->sql) === 1) {
                    self::$unlocked = null;
                }
            }

            return;
        }

        if (preg_match('/^\s*(?:insert|update|delete|replace)\b[^`"]*[`"](\w+)/i', $query->sql, $table) && ! in_array($table[1], self::OUTSIDE, true)) {
            self::$violations[] = 'a write in no transaction (use ApiController::writing()): '.$what;
        }
    }

    /** Whether a statement takes an organization's lock for API writes. */
    public static function isTheLock(string $sql): bool
    {
        return preg_match('/^select .*from [`"]api_write_locks[`"] where [`"]company_id[`"] = \?.*for update/i', $sql) === 1;
    }

    /** Whether the write in progress put off the check of its record, and nothing has made it since. */
    private static function leftUnchecked(): bool
    {
        $write = (new ReflectionProperty(OrganizationWriteLock::class, 'current'))->getValue();

        return $write !== null && (new ReflectionProperty(OrganizationWriteLock::class, 'checkedLater'))->getValue($write) !== null;
    }

    private static function recordTable(): ?string
    {
        foreach (self::$request?->route()?->parameters() ?? [] as $record) {
            if ($record instanceof Model && in_array(HasRowVersion::class, class_uses_recursive($record), true)) {
                return $record->getTable();
            }
        }

        return null;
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
