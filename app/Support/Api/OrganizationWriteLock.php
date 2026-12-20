<?php

namespace App\Support\Api;

use App\Concerns\HasRowVersion;
use App\Exceptions\Api\ProblemException;
use App\Http\Middleware\LockOrganizationForApiWrite;
use App\Services\Posting\ReceiptRowLocks;
use App\Support\Database\OrganizationTurn;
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
 * opens begins by locking the organization's row in `api_write_locks`. A second
 * write for that organization waits there for the first to commit; one for
 * another organization locks another row and waits for nobody. Saves in the web
 * app take the same row, by rules of their own ({@see OrganizationTurn}).
 *
 * Without it two creates at the same moment always cost one of them. Numbering
 * a document or a journal entry locks the newest one and the gap after it
 * (DocumentNumberGenerator, EntryNumberGenerator). Both can lock that gap, then
 * each waits for the other to let it insert.
 *
 * Those rows are for this and nothing else. The organization's row in
 * `companies` would not do: every insert with a company_id foreign key takes a
 * shared lock on it, so a long import in the web app would hold up the API, and
 * an API write would hold up that import. No foreign key may point to
 * `api_write_locks`, or the same happens here. The row is made the first time an
 * organization writes over the API, before any transaction of the request and in
 * a statement of its own, so that nothing the insert locked is still locked
 * while the request runs ({@see self::makeRow()}).
 *
 * It has to be the FIRST statement. In the order locks are taken in, it comes
 * before everything else, the receipt rows ({@see ReceiptRowLocks}) included: a
 * write that waited here while it already held another lock could be holding one
 * that the write ahead of it needs. And on MySQL (REPEATABLE READ) a plain read
 * before it would fix what the transaction sees as of before the wait.
 *
 * It is taken as the transaction begins, whoever opens it (posting(), the
 * transaction around a create, TransactionDeleter, DeleteListRecord), rather
 * than by each of them: those two check the edit lock first and are shared with
 * the web app. A write in no transaction at all
 * isn't covered, so an API write always has one (ApiController::writing()).
 *
 * The request's own record was read before the wait, and whoever was ahead may
 * have posted, voided or changed it. The controller has decided things by it
 * already, and posters trust it: an invoice posted twice at the same moment
 * would be in the ledger twice. So when it isn't the version that was read,
 * the write stops and nothing is saved ({@see self::ensureUnchanged()}).
 *
 * Someone in the web app may be in the middle of changing that record without a
 * turn (long work takes none, and nor does an update outside a transaction). The
 * check therefore locks its row, as the writes that follow do, and waits for
 * them: a plain read would see the old version, and go on to show everything
 * else as it was before that save.
 */
final class OrganizationWriteLock
{
    /** The API write in progress, if any. */
    private static ?self $current = null;

    private bool $recordsChecked = false;

    /** @var array{Model, int}|null the record in the URL and the version read of it, when its row is locked after others */
    private ?array $checkedLater = null;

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
        self::makeRow($connection, $companyId);
        self::$current = new self($companyId, $request, $connection, $connection->transactionLevel());

        try {
            return $run();
        } finally {
            self::$current = $outer;
        }
    }

    /** Whether an API write is in progress: its transactions take their turn here, and not in OrganizationTurn. */
    public static function isActive(): bool
    {
        return self::$current !== null;
    }

    /** Listens to TransactionBeginning: before the transaction's own first statement. */
    public static function begin(TransactionBeginning $event): void
    {
        self::$current?->lock($event->connection);
    }

    /**
     * A document's row has been locked, after those that come before it. If it is
     * the record in the URL, it must be the version the request read.
     *
     * @param  Model  $document  as its locked row is
     *
     * @throws ProblemException
     * @throws DeadlockException
     */
    public static function documentLocked(Model $document): void
    {
        $write = self::$current;

        if ($write?->checkedLater !== null && $write->checkedLater[0]->is($document)) {
            $read = $write->checkedLater[1];
            $write->checkedLater = null;
            $write->ensureVersion($document, $read, (int) $document->getAttribute('row_version'));
        }
    }

    /**
     * The row to lock has to be there and committed first. A locking read that
     * finds none locks the gap it would go in, which two requests can do at once,
     * and each would then wait for the other to let it insert.
     *
     * Two first writes at the same moment both insert it, and the second insert
     * does nothing.
     */
    public static function makeRow(Connection $connection, int $companyId): void
    {
        $rows = $connection->table('api_write_locks');

        if ($rows->clone()->where('company_id', $companyId)->doesntExist()) {
            $rows->insertOrIgnore(['company_id' => $companyId]);
        }
    }

    private function lock(Connection $connection): void
    {
        if ($connection !== $this->connection || $connection->transactionLevel() !== $this->level + 1) {
            return;
        }

        try {
            $row = $connection->table('api_write_locks')->where('company_id', $this->companyId)->lockForUpdate()->value('company_id');

            // Purged since the request began. Nothing is locked, so nothing may be written.
            if ($row === null) {
                throw self::changed('api_write_locks');
            }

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
     * may have changed the record. For a document whose row is locked after
     * others, such as a deposit after the receipts on it, that is once those are
     * locked ({@see self::documentLocked()}).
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

            $read = (int) $record->getAttribute('row_version');

            if (ReceiptRowLocks::locksOthersFirst($record)) {
                $this->checkedLater = [$record, $read];

                continue;
            }

            $current = $record->newQuery()->whereKey($record->getKey())->lockForUpdate()->toBase()->value('row_version');

            $this->ensureVersion($record, $read, $current === null ? null : (int) $current);
        }
    }

    /**
     * @param  int|null  $current  null when the record is gone
     *
     * @throws ProblemException
     * @throws DeadlockException
     */
    private function ensureVersion(Model $record, int $read, ?int $current): void
    {
        if ($current === $read) {
            return;
        }

        if ($current !== null) {
            Preconditions::ensureMet($this->request, $record, $current);
        }

        throw self::changed($record->getTable());
    }

    private static function changed(string $table): DeadlockException
    {
        return new DeadlockException("Record has changed since last read in table '{$table}'");
    }
}
