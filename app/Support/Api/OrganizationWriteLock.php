<?php

namespace App\Support\Api;

use App\Concerns\HasRowVersion;
use App\Exceptions\Api\ProblemException;
use App\Http\Middleware\LockOrganizationForApiWrite;
use App\Services\Posting\ReceiptRowLocks;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One API write at a time per organization. While a request that writes is
 * running ({@see LockOrganizationForApiWrite}), every outermost transaction it
 * opens begins by locking the organization's own row in `companies`. A second
 * write for that organization waits there for the first to commit; one for
 * another organization locks another row and waits for nobody.
 *
 * Without it two creates at the same moment always cost one of them. Numbering
 * a document or a journal entry locks the newest one and the gap after it
 * (DocumentNumberGenerator, EntryNumberGenerator). Both can lock that gap, then
 * each waits for the other to let it insert.
 *
 * It has to be the FIRST statement. Inserting any row with a company_id foreign
 * key takes a shared lock on the same `companies` row: two transactions that
 * had each inserted something and then asked for this exclusive lock would wait
 * for each other. It must also come before any plain read, which on MySQL
 * (REPEATABLE READ) would fix what the transaction sees as of before the wait.
 * In the order locks are taken in it comes before everything else, the receipt
 * rows ({@see ReceiptRowLocks}) included.
 *
 * It is taken as the transaction begins, whoever opens it (posting(), the
 * transaction around a create, TransactionDeleter, DeleteListRecord), rather
 * than by each of them: those two check the edit lock first and are shared with
 * the web app, which doesn't take this one. A write in no transaction at all
 * isn't covered, so an API write always has one (ApiController::writing()).
 *
 * The request's own record was read before the wait, and whoever was ahead may
 * have posted, voided or changed it. The controller has decided things by it
 * already, and posters trust it: an invoice posted twice at the same moment
 * would be in the ledger twice. So when it isn't the version that was read,
 * the write stops and nothing is saved ({@see self::ensureUnchanged()}).
 */
final class OrganizationWriteLock
{
    /** The API write in progress, if any. */
    private static ?self $current = null;

    private bool $recordsChecked = false;

    private function __construct(
        private readonly int $companyId,
        private readonly Request $request,
        private readonly Connection $connection,
        /** The transactions open around the request: none, but for a test's own. */
        private readonly int $level,
    ) {}

    /**
     * Run a request that writes to an organization.
     *
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    public static function during(int $companyId, Request $request, Closure $run): mixed
    {
        $outer = self::$current;
        $connection = DB::connection();
        self::$current = new self($companyId, $request, $connection, $connection->transactionLevel());

        try {
            return $run();
        } finally {
            self::$current = $outer;
        }
    }

    /** Listens to TransactionBeginning: before the transaction's own first statement. */
    public static function begin(TransactionBeginning $event): void
    {
        self::$current?->lock($event->connection);
    }

    private function lock(Connection $connection): void
    {
        if ($connection !== $this->connection || $connection->transactionLevel() !== $this->level + 1) {
            return;
        }

        try {
            $connection->table('companies')->where('id', $this->companyId)->lockForUpdate()->value('id');

            $this->ensureUnchanged();
        } catch (Throwable $e) {
            // DB::transaction() only rolls back what fails after it has begun,
            // and this is still part of beginning it.
            $connection->rollBack();

            throw $e;
        }
    }

    /**
     * Stop the write if a record in its URL is no longer at the version the
     * request read: 412 when If-Match named one, and otherwise what it is, a
     * write that met another one, reported as the database reports those (the
     * message is MySQL's own for it). Nothing has been written, and the same
     * request sent again starts from the record as it is now.
     *
     * Once per request, before its first write: after that the request itself
     * may have changed the record.
     *
     * @throws ProblemException
     * @throws DeadlockException
     */
    private function ensureUnchanged(): void
    {
        if ($this->recordsChecked) {
            return;
        }

        $this->recordsChecked = true;

        foreach ($this->request->route()?->parameters() ?? [] as $record) {
            if (! $record instanceof Model || ! in_array(HasRowVersion::class, class_uses_recursive($record), true)) {
                continue;
            }

            $current = $record->newQuery()->whereKey($record->getKey())->toBase()->value('row_version');

            if ($current !== null && (int) $current === (int) $record->getAttribute('row_version')) {
                continue;
            }

            if ($current !== null) {
                Preconditions::ensureMet($this->request, $record, (int) $current);
            }

            throw new DeadlockException("Record has changed since last read in table '{$record->getTable()}'");
        }
    }
}
