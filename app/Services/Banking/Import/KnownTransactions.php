<?php

namespace App\Services\Banking\Import;

use App\Actions\Banking\ResolvePossibleMatch;
use App\Enums\BankStatementImportStatus;
use App\Enums\StatementLineMatchStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Services\Banking\Import\Support\StatementFingerprint;
use App\Support\Database\LockedRecord;
use App\Support\Database\OrganizationTurn;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Which bank transactions an account's other statements already brought in, so
 * one that appears on two statements is recorded once.
 *
 * The statements' lines are compared with each other, not with the books: the
 * entry may be reconciled already, or not be there yet. Every line stands for
 * one transaction, except those marked Duplicate, which repeat a line of
 * another statement. {@see StatementRepeats} says which lines repeat one:
 *
 *  - the same line ({@see StatementFingerprint}), as on overlapping statements;
 *  - the same date and amount in another format: a CSV and an OFX of one
 *    statement;
 *  - the same date and amount, but otherwise different, in a file of the same
 *    kind. The bank may have changed the description, or it may be another
 *    transaction, so a person is asked ({@see ResolvePossibleMatch}).
 */
final class KnownTransactions
{
    /**
     * Compare lines of one statement with the account's other statements. A
     * statement still being reviewed doesn't count, except for the lines of it
     * already added from For Review.
     *
     * @param  Collection<int, BankStatementLine>  $lines
     * @param  bool  $inBooks  compare only with what is in the books, not with lines waiting in For Review or skipped
     */
    public function elsewhere(BankStatementImport $import, Collection $lines, bool $inBooks = false): StatementRepeats
    {
        if ($lines->isEmpty()) {
            return new StatementRepeats([], false, []);
        }

        $others = fn (): Builder => BankStatementLine::query()
            ->where('account_id', $import->account_id)
            ->where('bank_statement_import_id', '!=', $import->id)
            ->where('match_status', '!=', StatementLineMatchStatus::Duplicate->value)
            ->when($inBooks, fn (Builder $q) => $q->whereIn('match_status', [StatementLineMatchStatus::Matched->value, StatementLineMatchStatus::Created->value]))
            ->where(fn (Builder $q) => $q
                ->whereNotNull('created_journal_entry_id')
                ->orWhereHas('import', fn (Builder $q) => $q->where('status', BankStatementImportStatus::Committed->value)))
            ->with('matchedJournalLine:id,journal_entry_id')
            ->orderBy('id')
            ->select(['id', 'bank_statement_import_id', 'txn_date', 'amount_cents', 'description', 'external_id', 'fingerprint', 'match_status', 'matched_journal_line_id', 'created_journal_entry_id']);

        $dates = $lines->map(fn (BankStatementLine $line): string => CarbonImmutable::parse($line->txn_date)->toDateString());
        $found = $others()->whereDate('txn_date', '>=', $dates->min())->whereDate('txn_date', '<=', $dates->max())->get();

        // The bank's own id finds a transaction on whatever date it was then.
        $bankIds = $lines->filter(fn (BankStatementLine $line): bool => $line->hasBankId())->pluck('external_id')->unique();

        foreach ($bankIds->chunk(1000) as $ids) {
            $found = $found->concat($others()->whereIn('external_id', $ids->values())->get());
        }

        $found = $found->unique('id')->values();

        if ($found->isEmpty()) {
            return new StatementRepeats([], false, []);
        }

        $withBankIds = BankStatementLine::query()
            ->whereIn('bank_statement_import_id', $found->pluck('bank_statement_import_id')->push($import->id)->unique()->values())
            ->whereNotNull('external_id')
            ->where('external_id', '!=', '')
            ->distinct()
            ->pluck('bank_statement_import_id', 'bank_statement_import_id')
            ->all();

        // Two lines with one entry are one transaction: an older version matched
        // the second format of a statement to the entries the first one had.
        $known = $found
            ->groupBy(fn (BankStatementLine $line): string => self::entryLineOf($line) !== null ? 'entry-'.self::entryLineOf($line) : 'line-'.$line->id)
            ->map(function (Collection $same): KnownTransaction {
                /** @var BankStatementLine $first */
                $first = $same->first();
                $journalLineId = self::entryLineOf($first);

                return new KnownTransaction(
                    $journalLineId !== null ? $first->matchedJournalLine?->journal_entry_id : $first->created_journal_entry_id,
                    $journalLineId,
                    array_values($same->all()),
                );
            });

        return new StatementRepeats(array_values($known->all()), isset($withBankIds[$import->id]), $withBankIds);
    }

    /** What a line says while a person has to tell whether it repeats another statement's. */
    public static function question(): string
    {
        return __('Another statement already has a transaction with this date and amount. Confirm if it is the same one, so it is not recorded twice.');
    }

    /**
     * Whether the entry a line points at is there because another statement has
     * this transaction too, so that confirming it means: the same one again.
     */
    public function isRepeatOf(BankStatementLine $line, int $journalLineId): bool
    {
        /** @var BankStatementImport $import */
        $import = $line->import()->firstOrFail();

        // What the statement's other repeats stand for is not this line.
        $repeats = $this->sameDay($line)
            ->whereKeyNot($line->id)
            ->where('match_status', StatementLineMatchStatus::Duplicate->value)
            ->when($line->hasBankId(), fn (Builder $q) => $q->where('fingerprint', '!=', $line->fingerprint))
            ->get();

        $elsewhere = $this->elsewhere($import, $repeats->concat([$line]), inBooks: true);
        $certain = $elsewhere->certain($repeats);
        $elsewhere->possible($repeats->reject(fn (BankStatementLine $l): bool => array_key_exists($l->id, $certain)));

        return $elsewhere->offers($line, $journalLineId);
    }

    /**
     * Take the lines about to be added, as they are now. Their bank accounts are
     * locked first, always before a line: an import of an overlapping statement
     * holds the account while it works, so each sees what the other added.
     *
     * A post takes these the other way round: journal_entries, for its number,
     * and then the account its line is on. What keeps the two from waiting for
     * each other is that both take the organization's turn before either
     * ({@see OrganizationTurn}), so nothing that comes here may stand aside.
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

        /** @var BankStatementImport $import */
        $import = $line->import()->firstOrFail();
        $here = $this->sameDay($line)->get();

        if ($line->hasBankId()) {
            $here = $here->concat($import->lines()->where('fingerprint', $line->fingerprint)->get())->unique('id');
        }

        // Last, so that of two that look the same the other one is the repeat.
        $here = $here->reject(fn (BankStatementLine $l): bool => $l->id === $line->id)->push($line);

        $elsewhere = $this->elsewhere($import, $here, inBooks: true);
        $certain = $elsewhere->certain($here);

        if (array_key_exists($line->id, $certain)) {
            throw new PostingValidationException(__('This transaction was already added from another statement. Exclude it.'));
        }

        $undecided = $here->reject(fn (BankStatementLine $l): bool => array_key_exists($l->id, $certain)
            || $l->match_status === StatementLineMatchStatus::Ignored);

        if (array_key_exists($line->id, $elsewhere->possible($undecided))) {
            throw new PostingValidationException(__('A transaction with this date and amount was already added from another statement. Reload the page, then confirm the match or choose Not a match.'));
        }
    }

    /**
     * The lines of a line's own statement with its date and amount, itself included.
     *
     * @return Builder<BankStatementLine>
     */
    private function sameDay(BankStatementLine $line): Builder
    {
        return BankStatementLine::query()
            ->where('bank_statement_import_id', $line->bank_statement_import_id)
            ->where('amount_cents', $line->amount_cents)
            ->whereDate('txn_date', CarbonImmutable::parse($line->txn_date)->toDateString())
            ->orderBy('id');
    }

    /** The line in the books a statement line has: matched or added, not only suggested, or left there by a skip. */
    private static function entryLineOf(BankStatementLine $line): ?int
    {
        return $line->matched_journal_line_id !== null && in_array($line->match_status, [StatementLineMatchStatus::Matched, StatementLineMatchStatus::Created], true)
            ? (int) $line->matched_journal_line_id
            : null;
    }
}
