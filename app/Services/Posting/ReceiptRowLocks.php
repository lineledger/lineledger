<?php

namespace App\Services\Posting;

use App\Exceptions\Posting\PostingValidationException;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\DepositLine;
use App\Models\SalesReceipt;
use App\Support\Api\OrganizationWriteLock;
use App\Support\Database\OrganizationTurn;
use App\Support\EditLocks\EditLockables;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The row locks of receipts, the credit memos and payments that refund them and
 * the deposits that hold them, taken in one order by everything that voids,
 * saves, reposts or deletes one of them:
 *
 *   1. sales receipts, by id
 *   2. credit memos, by id
 *   3. customer payments and refunds, by id
 *   4. the deposit
 *
 * A write has taken its organization's turn before any of them: in the web app
 * as {@see OrganizationTurn} says, over the API as {@see OrganizationWriteLock}
 * does. Work that stands aside from the turns meets the others here only.
 *
 * A deposit therefore locks the receipts on it (and those being put on it)
 * before its own row, and a receipt's guard, which reads the deposit holding
 * it, does so with the receipt already locked. The refund of a sales receipt is
 * the same the other way round: voiding or editing its credit memo, or the
 * receipt that pays it back, writes to the sale (its version moves), so each
 * locks the sale first, and the sale's guard reads those credit memos with the
 * sale already locked. Two of these paths wait for each other's row locks but
 * never in a circle.
 *
 * {@see self::transaction()} makes them the first statements after it.
 * On MySQL (REPEATABLE READ) a transaction's plain reads all see the database
 * as it was at its first plain read: one made before the lock would go on
 * showing a receipt or a deposit as it was before whoever held the lock
 * committed. Where a caller has already opened a transaction and read in it (an
 * API create does), that can't be promised, so what is decided about a receipt
 * or a deposit doesn't rest on it: the document is loaded from its locked row,
 * a deposit's lines with it, and the checks in {@see DepositedReceipts},
 * {@see DepositPoster} and {@see SalesReceiptRefunds} look with locking reads,
 * which see rows committed since the transaction began.
 *
 * The order covers these rows only, and writes lock others. Numbering a new
 * document locks the newest one of its kind, and MySQL's locking reads also lock
 * the gap an absent row would go in. So a check that a receipt is on no deposit
 * can meet an unrelated new deposit head on, when that one holds the newest
 * deposit's row. MySQL then rolls one of the two back, and transaction() can run
 * it again from the start, for a caller that says its write stands that.
 */
final class ReceiptRowLocks
{
    /**
     * Run a write in a transaction that begins with the locks: the rows ahead
     * of the document's (and, for a deposit, the receipts $lines would put on it),
     * then the document, which is loaded from its locked row. For a document of
     * any other kind, or a new one, it is a plain transaction after the locks on
     * the receipts $lines name.
     *
     * $write runs once, and a deadlock is thrown to the caller, unless $rerun is
     * set: then the write the database gave up is run a second time. A rollback
     * undoes the rows and nothing else. A model the first run saved still holds
     * the new values and counts as clean, so saving it again writes nothing: the
     * edit would be lost and reported as made. So a caller may set $rerun only
     * when $write
     *
     *  - works on $document, which is loaded from its locked row again each time,
     *    and on models it reads or creates itself, never on another model made
     *    before it (one passed in, one that isn't saved yet, the route's);
     *  - takes the rest from plain values it doesn't change, and changes nothing
     *    outside the database: no by-reference variable, no property, no static
     *    or request-scoped holder that a rollback leaves as it is (one that
     *    waits for DB::afterCommit() is fine).
     *
     * That rules out a closure somebody else handed in, as
     * ApiController::posting() gets. Whatever $rerun says, the write is not run
     * again for a document of a kind that isn't reloaded here, inside a caller's
     * own transaction (only the outermost one can be run again), or while a
     * closed period is overridden: {@see PeriodLockOverride} has noted for the
     * audit trail the dates the first run crossed.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $write
     * @param  iterable<DepositLine|array<string, mixed>>  $lines
     * @return TReturn
     *
     * @throws PostingValidationException {@see self::take()}
     */
    public function transaction(?Model $document, Closure $write, iterable $lines = [], bool $rerun = false): mixed
    {
        // Read before the transaction begins, so that its first statement is a lock.
        $ahead = $this->ahead($document, $lines);
        $reloaded = ($document instanceof SalesReceipt || $document instanceof CreditMemo || $document instanceof CustomerReceipt || $document instanceof Deposit) && $document->exists ? $document : null;

        return DB::transaction(function () use ($reloaded, $write, $ahead): mixed {
            if ($reloaded !== null) {
                $this->take($reloaded, $ahead);
            } elseif ($ahead['sales'] !== [] || $ahead['customer'] !== []) {
                $this->receipts((int) app('current_company')->id, $ahead);
            }

            return $write();
        }, attempts: $rerun && $document === $reloaded && ! PeriodLockOverride::isActive() ? 2 : 1);
    }

    /**
     * Whether rows of other documents may come before this one's own. An API
     * write locks any other record in its URL as it begins; this one only where
     * its turn comes, which {@see OrganizationWriteLock::documentLocked()} is
     * then told of. Says yes to every kind ahead() names rows for.
     */
    public static function locksOthersFirst(Model $document): bool
    {
        return $document instanceof CreditMemo || $document instanceof CustomerReceipt || $document instanceof Deposit;
    }

    /**
     * The rows that come before the document's own. For a deposit, the receipts
     * on it now and those $lines would put on it; for the credit memo of a sales
     * receipt's refund, that sale; for the refund that pays a credit memo back,
     * the credit memo and its sale; for the refund of a payment, the payment.
     *
     * @param  iterable<DepositLine|array<string, mixed>>  $lines
     * @return array{customer: list<int>, sales: list<int>, credit_memos?: list<int>}
     */
    public function ahead(?Model $document, iterable $lines = []): array
    {
        $named = DepositedReceipts::idsOn($lines);

        if ($document instanceof CreditMemo && $document->exists) {
            return ['customer' => [], 'sales' => $this->id($document->sales_receipt_id)];
        }

        if ($document instanceof CustomerReceipt && $document->exists && $document->isRefund()) {
            $saleId = $document->credit_memo_id === null ? null : CreditMemo::withoutGlobalScopes()
                ->where('company_id', $document->company_id)
                ->whereKey($document->credit_memo_id)
                ->value('sales_receipt_id');

            return [
                'customer' => $this->id($document->refunded_receipt_id),
                'sales' => $this->id($saleId),
                'credit_memos' => $this->id($document->credit_memo_id),
            ];
        }

        if (! $document instanceof Deposit || ! $document->exists) {
            return $named;
        }

        $held = DepositedReceipts::idsOn(
            DepositLine::query()->where('deposit_id', $document->getKey())->get(['customer_receipt_id', 'sales_receipt_id']),
        );

        return [
            'customer' => array_values(array_unique([...$held['customer'], ...$named['customer']])),
            'sales' => array_values(array_unique([...$held['sales'], ...$named['sales']])),
        ];
    }

    /**
     * @return list<int>
     */
    private function id(mixed $id): array
    {
        return $id === null ? [] : [(int) $id];
    }

    /**
     * Lock receipts of one organization (and the credit memos between them) in
     * the order above, and return the receipts as their rows now are.
     *
     * @param  array{customer: list<int>, sales: list<int>, credit_memos?: list<int>}  $ids
     * @return array{customer: Collection<int, CustomerReceipt>, sales: Collection<int, SalesReceipt>}
     */
    public function receipts(int $companyId, array $ids): array
    {
        $sales = $ids['sales'] === [] ? new Collection : SalesReceipt::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids['sales'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if (($ids['credit_memos'] ?? []) !== []) {
            CreditMemo::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereIn('id', $ids['credit_memos'])
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');
        }

        $customer = $ids['customer'] === [] ? new Collection : CustomerReceipt::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids['customer'])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        return ['customer' => $customer, 'sales' => $sales];
    }

    /**
     * Lock the rows $ahead of the document, then its own, and load it from that
     * row: its status, total, accounts and the rest are then what they are now,
     * not what they were when the caller read it, and its relations are read
     * afresh. Unsaved changes on the model are dropped.
     *
     * @param  array{customer: list<int>, sales: list<int>, credit_memos?: list<int>}  $ahead  from ahead()
     *
     * @throws PostingValidationException it has been deleted, or a receipt has been put on the deposit, since it was read
     */
    private function take(SalesReceipt|CreditMemo|CustomerReceipt|Deposit $document, array $ahead): void
    {
        $this->receipts((int) $document->company_id, $ahead);

        $locked = $document->newQueryWithoutScopes()->whereKey($document->getKey())->lockForUpdate()->first();

        if ($locked === null || $locked->getAttribute('deleted_at') !== null) {
            throw new PostingValidationException(__('This :document has already been deleted.', ['document' => EditLockables::noun($document)]));
        }

        OrganizationWriteLock::documentLocked($locked);

        $document->setRawAttributes($locked->getAttributes(), sync: true);
        $document->unsetRelations();

        if ($document instanceof Deposit) {
            $document->setRelation('lines', $this->linesOf($document, $ahead));
        }
    }

    /**
     * A deposit's lines as they now are, with its row locked so that nobody can
     * change them. Refused if a receipt has been put on it since $ahead was
     * read: that one isn't locked, and locking it now would be out of order.
     *
     * @param  array{customer: list<int>, sales: list<int>}  $ahead
     * @return Collection<int, DepositLine>
     *
     * @throws PostingValidationException
     */
    public function linesOf(Deposit $deposit, array $ahead): Collection
    {
        $lines = $deposit->lines()->lockForUpdate()->get();
        $now = DepositedReceipts::idsOn($lines);

        if (array_diff($now['customer'], $ahead['customer']) !== [] || array_diff($now['sales'], $ahead['sales']) !== []) {
            throw new PostingValidationException(__("Someone else opened or changed this :noun after you did. Reload to see the latest version — your unsaved changes can't be saved.", ['noun' => __('deposit')]));
        }

        return $lines;
    }
}
