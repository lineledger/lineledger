<?php

namespace App\Services\Banking\Import;

use App\Actions\Banking\ResolvePossibleMatch;
use App\Enums\BankStatementImportStatus;
use App\Enums\StatementLineMatchStatus;
use App\Models\Account;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which statement line has each entry in the books: one entry, one line.
 *
 * A line has its entry for good once it was matched or added by an imported
 * statement, or added from For Review. Nothing else is offered that entry.
 *
 * A statement still being reviewed only has a claim, which its import checks
 * again ({@see StatementImportCommitter}), because it may never be imported. It
 * keeps the entry from a transaction on another date, but not from a line of
 * the same date and amount: that is most likely the same transaction in a
 * second copy of the statement, and telling it there is no entry would have it
 * added twice.
 *
 * A possible match nobody has confirmed is weaker still. The entry isn't
 * suggested to another line meanwhile, but a line that plainly is that entry
 * can be matched to it, and the suggestion is withdrawn when it is.
 */
final class BookLineClaims
{
    public const string FREE = 'free';

    public const string SUGGESTED = 'suggested';

    public const string CLAIMED = 'claimed';

    /**
     * Leave out the entries other statement lines have for good, and note the
     * weaker claims on the rest ({@see self::standing()}).
     *
     * @param  array<int, list<array{id: int, entry_id: int, date: CarbonImmutable}>>  $bookLines  as {@see UnclearedBookLines} gives them
     * @param  BankStatementImport|null  $for  the import looking; its own lines don't count
     * @return array<int, list<array{id: int, entry_id: int, date: CarbonImmutable, claims: list<array{sure: bool, waiting_on: string|null}>}>>
     */
    public function withoutTaken(array $bookLines, Account $account, ?BankStatementImport $for = null): array
    {
        $claims = BankStatementLine::query()
            ->where('account_id', $account->id)
            ->when($for, fn (Builder $q) => $q->where('bank_statement_import_id', '!=', $for->id))
            ->whereIn('match_status', [
                StatementLineMatchStatus::Matched->value,
                StatementLineMatchStatus::Created->value,
                StatementLineMatchStatus::Suggested->value,
            ])
            ->whereHas('matchedJournalLine', fn (Builder $q) => $q->whereNull('cleared_at')->whereNull('bank_reconciliation_id'))
            ->with('import:id,status')
            ->get(['id', 'bank_statement_import_id', 'txn_date', 'match_status', 'matched_journal_line_id', 'created_journal_entry_id'])
            ->groupBy('matched_journal_line_id');

        $free = [];

        foreach ($bookLines as $cents => $candidates) {
            foreach ($candidates as $candidate) {
                $weaker = [];

                foreach ($claims->get($candidate['id'], []) as $claim) {
                    if ($this->isSettled($claim)) {
                        continue 2;
                    }

                    $weaker[] = [
                        'sure' => $claim->match_status !== StatementLineMatchStatus::Suggested,
                        'waiting_on' => $claim->import?->isCommitted() === true ? null : CarbonImmutable::parse($claim->txn_date)->toDateString(),
                    ];
                }

                $free[$cents][] = $candidate + ['claims' => $weaker];
            }
        }

        return $free;
    }

    /**
     * What a line of this date may do with an entry: FREE to have it, SUGGESTED
     * to another line (so only a sure match takes it), or CLAIMED by one.
     *
     * @param  array{claims: list<array{sure: bool, waiting_on: string|null}>}  $candidate
     */
    public static function standing(array $candidate, string $date): string
    {
        $standing = self::FREE;

        foreach ($candidate['claims'] as $claim) {
            if ($claim['waiting_on'] === $date) {
                continue;
            }

            if ($claim['sure']) {
                return self::CLAIMED;
            }

            $standing = self::SUGGESTED;
        }

        return $standing;
    }

    /**
     * Which of these entries a line of another statement already has.
     *
     * @param  list<int>  $journalLineIds
     * @return array<int, true> by journal line id
     */
    public function takenByOtherImports(BankStatementImport $import, array $journalLineIds): array
    {
        return array_fill_keys($this->settledLinesOf($journalLineIds)
            ->where('bank_statement_import_id', '!=', $import->id)
            ->pluck('matched_journal_line_id')
            ->map(fn ($id): int => (int) $id)
            ->all(), true);
    }

    /**
     * Whether the entry a line points at belongs to another line, on this
     * statement or any other ({@see ResolvePossibleMatch}).
     */
    public function isTakenFrom(BankStatementLine $line): bool
    {
        $sameImport = BankStatementLine::query()
            ->whereKeyNot($line->id)
            ->where('bank_statement_import_id', $line->bank_statement_import_id)
            ->where('matched_journal_line_id', $line->matched_journal_line_id)
            ->whereIn('match_status', [StatementLineMatchStatus::Matched->value, StatementLineMatchStatus::Created->value])
            ->exists();

        return $sameImport || $this->settledLinesOf([(int) $line->matched_journal_line_id])->whereKeyNot($line->id)->exists();
    }

    /**
     * Withdraw the suggestion of these entries from every line that isn't them
     * after all, now that another line is.
     *
     * @param  list<int>  $journalLineIds
     */
    public function withdrawSuggestions(int $accountId, array $journalLineIds): void
    {
        foreach (array_chunk($journalLineIds, 1000) as $ids) {
            BankStatementLine::query()
                ->where('account_id', $accountId)
                ->where('match_status', StatementLineMatchStatus::Suggested->value)
                ->whereIn('matched_journal_line_id', $ids)
                ->update(BankStatementLine::UNMATCHED);
        }
    }

    /**
     * @param  list<int>  $journalLineIds
     * @return Builder<BankStatementLine>
     */
    private function settledLinesOf(array $journalLineIds): Builder
    {
        return BankStatementLine::query()
            ->whereIn('matched_journal_line_id', $journalLineIds)
            ->whereIn('match_status', [StatementLineMatchStatus::Matched->value, StatementLineMatchStatus::Created->value])
            ->where(fn (Builder $q) => $q
                ->whereNotNull('created_journal_entry_id')
                ->orWhereHas('import', fn (Builder $q) => $q->where('status', BankStatementImportStatus::Committed->value)));
    }

    private function isSettled(BankStatementLine $claim): bool
    {
        return $claim->match_status !== StatementLineMatchStatus::Suggested
            && ($claim->created_journal_entry_id !== null || $claim->import?->isCommitted() === true);
    }
}
