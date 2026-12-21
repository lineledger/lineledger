<?php

namespace App\Actions\Banking;

use App\Enums\StatementLineMatchStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use App\Models\JournalLine;
use App\Services\Banking\AccountCurrencyAmounts;
use App\Services\Banking\Import\BookLineClaims;
use App\Services\Banking\Import\KnownTransactions;
use App\Services\Banking\Import\LateMatchFinder;
use App\Services\Banking\Import\StatementMatcher;
use App\Services\Reconciliation\BankReconciliationService;
use Illuminate\Support\Facades\DB;

/**
 * Settles a "Possible match": an entry already in the books for the same amount
 * that a person has to decide on. The import found it on another date or among
 * several ({@see StatementMatcher}), or it was recorded after the import
 * ({@see LateMatchFinder}). Or another statement has a transaction of the same
 * date and amount, and the entry is that one's ({@see KnownTransactions}).
 *
 * confirm() links the line to that entry and posts nothing. The entry may have
 * changed since the import suggested it, so it is checked again: still posted,
 * not voided, not cleared, the same amount, and not taken by another statement
 * line. When the reconciliation the import filled in is still open the entry is
 * ticked there, as a match confirmed before the import would have been. When
 * the entry is another statement's, the line is the same transaction again: it
 * becomes a duplicate, and the entry stays with the line that has it.
 *
 * reject() drops the suggestion, so the line can be categorized like any other,
 * and remembers the entry so For Review doesn't offer it again.
 */
final class ResolvePossibleMatch
{
    public function __construct(
        private readonly BankReconciliationService $reconciliations,
        private readonly BookLineClaims $claims,
        private readonly KnownTransactions $known,
    ) {}

    /**
     * @throws PostingValidationException when the suggested entry can no longer be this line
     */
    public function confirm(BankStatementLine $line): void
    {
        DB::transaction(function () use ($line): void {
            $this->known->lockAccounts([(int) $line->account_id]);
            $line = $this->lockPossibleMatch($line);

            if ($this->known->isRepeatOf($line, (int) $line->matched_journal_line_id)) {
                $line->forceFill([
                    ...BankStatementLine::UNMATCHED,
                    'match_status' => StatementLineMatchStatus::Duplicate->value,
                    'match_reason' => __('Already imported in a previous statement.'),
                ])->save();
                $line->import()->increment('duplicate_count');

                return;
            }

            // Locked so two statement lines can't both take the same entry.
            $bookLine = JournalLine::query()->lockForUpdate()->find($line->matched_journal_line_id);

            if ($bookLine === null || ! $this->stillMatches($line, $bookLine)) {
                throw new PostingValidationException(__('That entry no longer matches this transaction. It may have been changed, voided or matched already. Choose Not a match to categorize the transaction instead.'));
            }

            $line->forceFill(['match_status' => StatementLineMatchStatus::Matched->value])->save();
            $this->claims->withdrawSuggestions((int) $line->account_id, [(int) $bookLine->id]);

            $reconciliation = $this->openReconciliationFor($line);

            if ($reconciliation !== null) {
                $this->reconciliations->markLines($reconciliation, [(int) $bookLine->id]);
            }
        });
    }

    public function reject(BankStatementLine $line): void
    {
        DB::transaction(function () use ($line): void {
            $line = $this->lockPossibleMatch($line);
            $entryId = JournalLine::query()->whereKey($line->matched_journal_line_id)->value('journal_entry_id');

            $line->forceFill([
                'rejected_journal_entry_ids' => $entryId === null
                    ? $line->rejected_journal_entry_ids
                    : array_values(array_unique([...$line->rejectedJournalEntryIds(), (int) $entryId])),
                'match_status' => StatementLineMatchStatus::Unmatched->value,
                'matched_journal_line_id' => null,
                'match_confidence' => null,
                'match_reason' => null,
            ])->save();
        });
    }

    private function lockPossibleMatch(BankStatementLine $line): BankStatementLine
    {
        $fresh = BankStatementLine::query()->lockForUpdate()->find($line->id);

        if ($fresh === null || ! $fresh->isPossibleMatch()) {
            throw new PostingValidationException(__('This transaction is no longer waiting for a match to be confirmed.'));
        }

        return $fresh;
    }

    private function stillMatches(BankStatementLine $line, JournalLine $bookLine): bool
    {
        $amounts = AccountCurrencyAmounts::for($line->account()->firstOrFail());

        $candidate = $amounts->withAmounts(JournalLine::query()
            ->whereKey($bookLine->id)
            ->where('account_id', $line->account_id)
            ->where('is_posted', true)
            ->whereNull('cleared_at')
            ->whereNull('bank_reconciliation_id')
            ->whereHas('journalEntry', fn ($q) => $q->where('is_posted', true)->whereNull('voided_at'))
            ->withoutUnsettledVoids())
            ->first();

        return $candidate !== null
            && $amounts->signedCents($candidate) === (int) $line->amount_cents
            && ! $this->claims->isTakenFrom($line);
    }

    /**
     * The reconciliation the line's import filled in, while it is in progress.
     * None before the import is finished: that step ticks its matches itself.
     */
    private function openReconciliationFor(BankStatementLine $line): ?BankReconciliation
    {
        $id = $line->import()->value('bank_reconciliation_id');

        return $id === null ? null : BankReconciliation::query()->inProgress()->find($id);
    }
}
