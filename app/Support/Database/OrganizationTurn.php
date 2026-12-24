<?php

namespace App\Support\Database;

use App\Models\Company;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\EntryNumberGenerator;
use App\Support\Api\OrganizationWriteLock;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;
use WeakMap;

/**
 * Saves of one organization take turns. Every outermost transaction, whoever
 * opens it, begins by locking the organization's row in `api_write_locks`, the
 * one API writes take ({@see OrganizationWriteLock}); a second save waits there
 * until the first has committed. It is taken as the transaction begins, so no
 * Action or poster has to ask for it, and a new one can't forget to.
 *
 * Without it two saves at the same moment cost one of them. Numbering a
 * document or a journal entry locks the newest one and the gap after it
 * ({@see DocumentNumberGenerator}, {@see EntryNumberGenerator}): both lock that
 * gap, then each waits for the other to let it insert. Running the loser again
 * would not do instead. The models it was given look saved from the first
 * attempt (a rollback doesn't undo that), and a save that only overlaps another
 * without deadlocking adds up account balances as they were before it.
 *
 * It is the first statement for the reasons OrganizationWriteLock gives: a save
 * that waits holds nothing another one needs, and everything it then reads is
 * as the one before it left it. What was read BEFORE the transaction isn't: a
 * write that may happen once per record has to look at the record again inside
 * its transaction ({@see LockedRecord}).
 *
 * Long work stands aside ({@see self::aside()}): an import, a backup, a pay run
 * being calculated. It neither waits for a save nor makes one wait, and can
 * still collide with one, as it always could. Nobody waits longer than
 * WAIT_SECONDS either, so that a save stuck behind such work can't hold up the
 * others: after that a save goes ahead without its turn, as every save did
 * before there were any.
 *
 * An API request has its own rules on the same row (it waits for as long as it
 * takes, and then checks the record in its URL), so this leaves one alone.
 */
final class OrganizationTurn
{
    use DetectsConcurrencyErrors;

    /**
     * The longest one request waits for its turns, all together: some forms save
     * in one transaction and post in another. A save ahead of it takes a
     * fraction of a second.
     */
    public const int WAIT_SECONDS = 3;

    /** How many aside() calls are in progress. */
    private int $aside = 0;

    /** How long this request has waited for its turns so far, in seconds. */
    private float $waited = 0;

    /** @var list<Closure(): void> run once the next outermost transaction has its turn */
    private array $checks = [];

    /** @var WeakMap<Connection, true>|null connections watch() has seen */
    private static ?WeakMap $watched = null;

    /**
     * Run long work without taking turns. Whatever it opens a transaction for
     * competes for rows as it would have, and nothing waits for it because of
     * this class.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function aside(Closure $work): mixed
    {
        $turn = app(self::class);
        $turn->aside++;

        try {
            return $work();
        } finally {
            $turn->aside--;
        }
    }

    /**
     * Run a check inside the write that is about to happen: at once in a
     * transaction, and otherwise as soon as the next one has its turn, before
     * anything is written. What it finds stays true until the write commits,
     * which a check made before the wait can't promise. If it throws, nothing
     * is written.
     *
     * @param  Closure(): void  $check
     */
    public static function check(Closure $check): void
    {
        self::inWrite() ? $check() : app(self::class)->checks[] = $check;
    }

    /** Whether a transaction is open on the default connection (a test's own doesn't count). */
    public static function inWrite(): bool
    {
        return self::depth(DB::connection()) > 0;
    }

    /**
     * Called for every connection as it is made. The organization's row has to
     * be there and committed before the transaction that locks it begins (a
     * locking read of a missing row locks the gap it would go in, and two would
     * deadlock on it), so it is made just before one does.
     */
    public static function watch(Connection $connection): void
    {
        self::$watched ??= new WeakMap;

        if (isset(self::$watched[$connection])) {
            return;
        }

        self::$watched[$connection] = true;

        $connection->beforeStartingTransaction(function (Connection $connection): void {
            if (self::depth($connection) === 0 && ($companyId = app(self::class)->companyTakingTurns($connection)) !== null) {
                OrganizationWriteLock::makeRow($connection, $companyId);
            }
        });
    }

    /** Listens to TransactionBeginning: before the transaction's own first statement. */
    public function begin(TransactionBeginning $event): void
    {
        $connection = $event->connection;

        if ($connection !== DB::connection() || self::depth($connection) !== 1) {
            return;
        }

        try {
            if (($companyId = $this->companyTakingTurns($connection)) !== null) {
                $this->take($connection, $companyId);
            }

            $checks = $this->checks;
            $this->checks = [];

            foreach ($checks as $check) {
                $check();
            }
        } catch (Throwable $e) {
            // DB::transaction() only rolls back what fails after it has begun,
            // and this is still part of beginning it.
            $connection->rollBack();

            throw $e;
        }
    }

    /** The organization an outermost transaction takes a turn of, or null when it takes none. */
    private function companyTakingTurns(Connection $connection): ?int
    {
        if ($this->aside > 0 || OrganizationWriteLock::isActive() || ! app()->bound('current_company')) {
            return null;
        }

        $company = app('current_company');

        return $company instanceof Company && $company->exists && $connection === DB::connection()
            ? (int) $company->getKey()
            : null;
    }

    /**
     * Nearly always the row is free, and one statement takes it. When it isn't
     * (or is gone, with its organization), wait in line for it, but not for long.
     */
    private function take(Connection $connection, int $companyId): void
    {
        $row = $connection->table('api_write_locks')->where('company_id', $companyId);

        if ($row->clone()->lock('for update skip locked')->value('company_id') !== null
            || ! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        if (($left = (int) ceil(self::WAIT_SECONDS - $this->waited)) < 1) {
            return;
        }

        // Nothing but a session setting limits how long one statement waits.
        $usual = (int) $connection->scalar('select @@session.innodb_lock_wait_timeout');
        $connection->statement('set session innodb_lock_wait_timeout = '.min($usual, $left));
        $began = hrtime(true);

        try {
            $row->clone()->lockForUpdate()->value('company_id');
        } catch (QueryException $e) {
            if (! $this->causedByConcurrencyError($e)) {
                throw $e;
            }

            // Go ahead without it. A server can be set to roll back the whole
            // transaction when a wait runs out, so begin it again: nothing has
            // been done in it yet.
            if ($connection->transactionLevel() === 1) {
                $pdo = $connection->getPdo();
                $pdo->inTransaction() && $pdo->rollBack();
                $pdo->beginTransaction();
            }
        } finally {
            $this->waited += (hrtime(true) - $began) / 1e9;
            $connection->statement('set session innodb_lock_wait_timeout = '.$usual);
        }
    }

    /**
     * How many transactions are open on a connection, not counting the one a
     * test runs in (the manager of after-commit callbacks leaves it out too).
     */
    private static function depth(Connection $connection): int
    {
        return app('db.transactions')->callbackApplicableTransactions()
            ->where('connection', $connection->getName())
            ->count();
    }
}
