<?php

namespace App\Services\Banking\Import;

use App\Enums\BankStatementImportStatus;
use App\Enums\StatementLineMatchStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Services\Banking\Import\Support\StatementFingerprint;
use App\Support\Database\LockedRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Which bank transactions an account's other statements already brought in, so
 * one that appears on two statements is recorded once.
 *
 * Two lines with one {@see StatementFingerprint} look the same, but they need
 * not be the same transaction: two coffees on one day are two withdrawals. So
 * they are counted. Every line stands for one transaction, except those marked
 * Duplicate, which repeat a line of another statement; a statement listing
 * three where the others hold two brings in one. A line with the bank's own id
 * (OFX) is that one transaction however often it is listed.
 */
final class KnownTransactions
{
    /**
     * How many transactions with each fingerprint the account's other
     * statements hold. A statement still being reviewed doesn't count, except
     * for the lines of it already added from For Review.
     *
     * @return array<string, int>
     */
    public function onOtherStatements(BankStatementImport $import): array
    {
        return BankStatementLine::query()
            ->where('account_id', $import->account_id)
            ->where('bank_statement_import_id', '!=', $import->id)
            ->where('match_status', '!=', StatementLineMatchStatus::Duplicate->value)
            ->where(fn (Builder $q) => $q
                ->whereNotNull('created_journal_entry_id')
                ->orWhereHas('import', fn (Builder $q) => $q->where('status', BankStatementImportStatus::Committed->value)))
            ->toBase()
            ->selectRaw('fingerprint, count(*) as n')
            ->groupBy('fingerprint')
            ->pluck('n', 'fingerprint')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * Of one statement's lines with the same fingerprint, how many are
     * transactions no other statement brought in.
     *
     * @param  Collection<int, BankStatementLine>  $same
     */
    public static function newAmong(Collection $same, int $known): int
    {
        return $same->contains(fn (BankStatementLine $line): bool => $line->hasBankId())
            ? ($known > 0 ? 0 : 1)
            : max(0, $same->count() - $known);
    }

    /**
     * Take the lines about to be added, as they are now. Their bank accounts are
     * locked first, always before a line: an import of an overlapping statement
     * holds the account while it works, so each sees what the other added.
     */
    public function lock(BankStatementLine ...$lines): void
    {
        $this->lockAccounts(array_map(fn (BankStatementLine $line): int => (int) $line->account_id, $lines));

        foreach ($lines as $line) {
            LockedRecord::reload($line);
        }
    }

    /**
     * @param  array<int, int>  $accountIds
     */
    public function lockAccounts(array $accountIds): void
    {
        Account::query()->whereKey(array_values(array_unique($accountIds)))->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * Refuse a line that is in the books already: matched to an entry since the
     * page was loaded, or recorded from another statement that shows it too.
     * Call it with the line locked ({@see self::lock()}).
     *
     * @throws PostingValidationException
     */
    public function ensureNotInBooks(BankStatementLine $line): void
    {
        if (in_array($line->match_status, [StatementLineMatchStatus::Matched, StatementLineMatchStatus::Duplicate], true)) {
            throw new PostingValidationException(__('This transaction is already in your books.'));
        }

        $same = BankStatementLine::query()
            ->where('account_id', $line->account_id)
            ->where('fingerprint', $line->fingerprint)
            ->with('import:id,status')
            ->get(['id', 'bank_statement_import_id', 'external_id', 'match_status', 'created_journal_entry_id']);

        [$here, $elsewhere] = $same->partition(fn (BankStatementLine $l): bool => $l->bank_statement_import_id === $line->bank_statement_import_id);

        $added = $here->filter(fn (BankStatementLine $l): bool => $l->created_journal_entry_id !== null
            || $l->match_status === StatementLineMatchStatus::Matched)->count();
        $addedElsewhere = $elsewhere->filter(fn (BankStatementLine $l): bool => $l->created_journal_entry_id !== null
            || ($l->match_status === StatementLineMatchStatus::Matched && $l->import?->isCommitted() === true))->count();

        if ($added >= self::newAmong($here, $addedElsewhere)) {
            throw new PostingValidationException(__('This transaction was already added from another statement. Exclude it.'));
        }
    }
}
