<?php

namespace App\Actions\Banking;

use App\Enums\StatementLineMatchStatus;
use App\Enums\StatementSuggestionSource;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\BankStatementLine;
use App\Services\Banking\Import\KnownTransactions;
use App\Services\Banking\StatementLineCategoryGuard;
use Illuminate\Support\Facades\DB;

/**
 * Keeps a bank statement line, with what was chosen for it, to finish and post
 * later. Nothing reaches the ledger: the line stays Unmatched, so it still
 * waits in For Review, and a payment recorded in the meantime is still offered
 * as its match. What sets it apart from a pre-filled suggestion is that a
 * person saved it: confirming every suggestion at once leaves it alone, an
 * import leaves it behind, and bank rules don't fill it in
 * ({@see BankStatementLine::isDraft()}).
 *
 * The payee, tax, class and description are kept on the line as they are
 * chosen; only the category is passed in, since For Review holds it until the
 * line is saved or posted. The date and amount are the bank's and can't change:
 * the entry has to agree with the statement. Posting the line
 * ({@see RecordStatementLine}) ends the draft.
 */
final class SaveStatementLineDraft
{
    public function __construct(
        private readonly StatementLineCategoryGuard $categories,
        private readonly KnownTransactions $known,
    ) {}

    /**
     * @throws PostingValidationException when the line is in the books, set aside or a possible match, or the category can't be used
     */
    public function handle(BankStatementLine $line, ?int $accountId): void
    {
        DB::transaction(function () use ($line, $accountId): void {
            // Somebody else may have added it since it was read.
            $this->known->lock($line);

            if ($line->created_journal_entry_id !== null) {
                throw new PostingValidationException(__('This transaction has already been added to your books.'));
            }

            $line->ensureNotPossibleMatch();

            if (in_array($line->match_status, [StatementLineMatchStatus::Matched, StatementLineMatchStatus::Duplicate], true)) {
                throw new PostingValidationException(__('This transaction is already in your books.'));
            }

            if ($line->match_status === StatementLineMatchStatus::Ignored) {
                throw new PostingValidationException(__('This transaction was set aside. Include it before saving a draft.'));
            }

            if ($accountId !== null && $accountId === (int) $line->account_id) {
                throw new PostingValidationException(__('Choose a category other than the bank account itself.'));
            }

            if ($accountId !== null) {
                $this->categories->assertUsable($line, [$accountId]);
            }

            $picked = $accountId !== null && $accountId !== (int) $line->suggested_account_id;

            $line->forceFill([
                'match_status' => StatementLineMatchStatus::Unmatched->value,
                'suggested_account_id' => $accountId,
                'suggestion_source' => $picked ? StatementSuggestionSource::User->value : $line->suggestion_source?->value,
                'drafted_at' => now(),
            ])->save();
        });
    }
}
