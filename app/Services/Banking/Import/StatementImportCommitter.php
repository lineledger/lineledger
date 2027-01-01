<?php

namespace App\Services\Banking\Import;

use App\Actions\Banking\RecordStatementLine;
use App\Enums\BankStatementImportStatus;
use App\Enums\StatementLineMatchStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\JournalLine;
use App\Services\Banking\AccountCurrencyAmounts;
use App\Services\Reconciliation\BankReconciliationService;
use App\Support\Database\LockedRecord;
use App\Support\Database\OrganizationTurn;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Turns a reviewed statement import into a pre-filled, in-progress bank
 * reconciliation. It creates real journal entries for the lines the user chose to
 * "Add", collects those plus every confirmed match, and ticks them all on a
 * reconciliation (reusing one if already open). It deliberately stops at an
 * in-progress rec so the existing, audited complete() path does the actual clearing.
 *
 * Created "Add" entries are real, posted transactions linked to the import for
 * traceability; like QuickBooks' "add from feed", they persist even if the user
 * later cancels the reconciliation.
 *
 * Suggestions are pre-fill only: a line the pipeline categorized but the user
 * never confirmed is still Unmatched, and commit refuses to run over it unless
 * told to leave such lines behind (they then wait in the For Review feed). A
 * draft always stays behind: saving it is what said so.
 *
 * Days may pass between matching a statement and importing it, so everything is
 * checked again here, while nobody else can add to the account: a transaction
 * another statement brought in since is skipped, and a match whose entry was
 * changed or taken goes back to the person to decide ({@see self::recheck()}).
 * Nothing may wrap it in {@see OrganizationTurn::aside()}: it locks the bank
 * account before it posts, the other way round from an ordinary post
 * ({@see KnownTransactions::lock()}).
 */
class StatementImportCommitter
{
    public function __construct(
        private readonly BankReconciliationService $reconciliations,
        private readonly RecordStatementLine $recordLine,
        private readonly KnownTransactions $known,
        private readonly BookLineClaims $claims,
    ) {}

    /**
     * Lines carrying a pre-filled category / bill the user has not confirmed.
     */
    public function unconfirmedSuggestionCount(BankStatementImport $import): int
    {
        return $import->lines()->unconfirmedSuggestions()->count();
    }

    /**
     * Lines someone saved to finish later, which the import leaves in For Review.
     */
    public function draftCount(BankStatementImport $import): int
    {
        return $import->lines()->drafts()->count();
    }

    public function commit(BankStatementImport $import, ?int $userId = null, bool $leaveUnconfirmed = false): BankReconciliation
    {
        if ($import->isCommitted()) {
            throw new RuntimeException(__('This statement has already been committed.'));
        }

        if (! $leaveUnconfirmed) {
            $unconfirmed = $this->unconfirmedSuggestionCount($import);

            if ($unconfirmed > 0) {
                throw new PostingValidationException(trans_choice(
                    '{1} :count suggested line has not been confirmed — confirm or clear it, or import without it.|[2,*] :count suggested lines have not been confirmed — confirm or clear them, or import without them.',
                    $unconfirmed,
                    ['count' => $unconfirmed],
                ));
            }
        }

        /** @var Account $account */
        $account = $import->account()->firstOrFail();

        $undecided = 0;

        $rec = DB::transaction(function () use ($import, $account, &$undecided): ?BankReconciliation {
            $this->known->lockAccounts([(int) $account->id]);
            LockedRecord::reload($import);

            if ($import->isCommitted()) {
                throw new PostingValidationException(__('This statement has already been imported.'));
            }

            $this->claims->relink($account);
            $lines = $import->lines()->orderBy('txn_date')->orderBy('id')->get();
            $undecided = $this->recheck($import, $account, $lines);

            if ($undecided > 0) {
                return null;
            }

            $markedIds = [];
            $createdCount = 0;

            foreach ($lines as $line) {
                $status = $line->match_status;

                if ($line->created_journal_entry_id !== null) {
                    // Added from For Review while the statement was waiting.
                    $markedIds[] = (int) $line->matched_journal_line_id;
                    $createdCount++;
                } elseif ($status === StatementLineMatchStatus::Matched) {
                    $markedIds[] = (int) $line->matched_journal_line_id;
                } elseif ($status === StatementLineMatchStatus::Created) {
                    $markedIds[] = $this->createEntryForLine($line);
                    $createdCount++;
                }
            }

            $rec = $this->openReconciliation($account, $import);

            $this->reconciliations->markLines($rec, $markedIds);
            $this->claims->withdrawSuggestions((int) $account->id, $markedIds);

            $this->attachStatementFile($import, $rec);

            $import->forceFill([
                'bank_reconciliation_id' => $rec->id,
                'created_count' => $createdCount,
                'duplicate_count' => $lines->where('match_status', StatementLineMatchStatus::Duplicate)->count(),
                'status' => BankStatementImportStatus::Committed->value,
            ])->save();

            return $rec->fresh();
        });

        if ($rec === null) {
            throw new PostingValidationException(trans_choice(
                '{1} :count line changed since this statement was matched, so nothing was imported. Check the lines marked Unmatched or Possible match, then import again.|[2,*] :count lines changed since this statement was matched, so nothing was imported. Check the lines marked Unmatched or Possible match, then import again.',
                $undecided,
                ['count' => $undecided],
            ));
        }

        return $rec;
    }

    /**
     * Bring the lines up to date with what happened since the statement was
     * matched, and say how many a person has to look at before it is imported.
     *
     * A transaction another statement brought in meanwhile becomes a duplicate,
     * or a possible match when only a person can tell that it is the same one.
     * A line marked a duplicate of a statement that was since undone, or by a
     * version that took the second of two identical transactions for a repeat,
     * is new after all. A line whose entry was voided, deleted or given another
     * amount, or belongs to another statement line by now, takes another entry
     * of its date and amount, or goes back to the person when there is none.
     *
     * An entry reconciled meanwhile is still this line's: it stays matched, and
     * is not ticked again ({@see BankReconciliationService::markLines()}).
     *
     * @param  Collection<int, BankStatementLine>  $lines  the import's, changed in place
     */
    private function recheck(BankStatementImport $import, Account $account, Collection $lines): int
    {
        $undecided = 0;
        $repeats = $this->known->elsewhere($import, $lines);
        $duplicates = $repeats->certain($lines);

        foreach ($lines as $line) {
            if (array_key_exists($line->id, $duplicates) && $line->match_status !== StatementLineMatchStatus::Duplicate) {
                $this->update($line, StatementLineMatchStatus::Duplicate, null, __('Already imported in a previous statement.'));
            }
        }

        $open = $lines->filter(fn (BankStatementLine $line): bool => $line->created_journal_entry_id === null
            && $line->match_status !== StatementLineMatchStatus::Ignored
            && ! array_key_exists($line->id, $duplicates));

        $lost = $this->letGoOfLostEntries($import, $account, $open);
        $possible = $repeats->possible($open);

        foreach ($open as $line) {
            $status = $line->match_status;
            $known = $possible[$line->id] ?? null;

            if ($status === StatementLineMatchStatus::Duplicate) {
                // Someone confirmed it is the one the other statement has.
                if ($known === null) {
                    $this->update($line, StatementLineMatchStatus::Unmatched, null, __('This one is not a repeat after all. Add it, or skip it.'));
                    $undecided++;
                }
            } elseif ($known?->journalLineId !== null) {
                // Only what was about to be imported has to wait for an answer.
                $undecided += in_array($status, [StatementLineMatchStatus::Matched, StatementLineMatchStatus::Created], true) ? 1 : 0;
                $this->update($line, StatementLineMatchStatus::Suggested, $known->journalLineId, KnownTransactions::question());
            } elseif (isset($lost[$line->id])) {
                $this->update($line, StatementLineMatchStatus::Unmatched, null, __('The entry it matched was changed, or belongs to another transaction. Add it, or skip it.'));
                $undecided++;
            }
        }

        return $undecided;
    }

    /**
     * Check every matched line still has its entry: posted, for the same
     * amount, and no other line's. One that hasn't is given another entry of
     * its date and amount, if there is a free one, and is let go of otherwise.
     *
     * @param  Collection<int, BankStatementLine>  $lines
     * @return array<int, true> by line id, those left without one
     */
    private function letGoOfLostEntries(BankStatementImport $import, Account $account, Collection $lines): array
    {
        $matched = $lines->where('match_status', StatementLineMatchStatus::Matched);
        $ids = $matched->pluck('matched_journal_line_id')->filter()->map(fn ($id): int => (int) $id)->values()->all();
        $taken = $this->claims->takenByOtherImports($import, $ids);

        $amounts = AccountCurrencyAmounts::for($account);
        $entries = $amounts->withAmounts(JournalLine::query()
            ->whereIn('id', $ids)
            ->where('account_id', $account->id)
            ->where('is_posted', true)
            ->whereHas('journalEntry', fn ($q) => $q->where('is_posted', true)->whereNull('voided_at')))
            ->get()
            ->keyBy('id');

        $without = [];

        foreach ($matched as $line) {
            $id = (int) $line->matched_journal_line_id;
            $entry = $entries->get($id);

            if ($entry === null || isset($taken[$id]) || $amounts->signedCents($entry) !== (int) $line->amount_cents) {
                $without[] = $line;
            } else {
                $taken[$id] = true; // and no other line of this statement's
            }
        }

        $lost = [];

        foreach ($without as $line) {
            $line->forceFill(['matched_journal_line_id' => null])->save();
            $free = $this->claims->freeEntryFor($line, $account);

            if ($free !== null) {
                $this->update($line, StatementLineMatchStatus::Matched, $free, __('Exact amount and date.'), 100);
            } else {
                $lost[$line->id] = true;
            }
        }

        return $lost;
    }

    private function update(BankStatementLine $line, StatementLineMatchStatus $status, ?int $journalLineId, string $reason, ?int $confidence = null): void
    {
        $line->forceFill([
            'match_status' => $status->value,
            'matched_journal_line_id' => $journalLineId,
            'match_confidence' => $confidence ?? ($status === StatementLineMatchStatus::Suggested ? 60 : null),
            'match_reason' => $reason,
        ])->save();
    }

    /**
     * Record an "Add" line through the shared action (journal entry, expense to
     * the chosen vendor, or payment of the chosen bill or invoice) and return its bank-side
     * line id (used to tick the reconciliation).
     */
    private function createEntryForLine(BankStatementLine $line): int
    {
        $allocations = $line->suggestedBillAllocations();
        $invoiceAllocations = $line->suggestedInvoiceAllocations();

        if ($line->suggested_account_id === null && $line->suggested_bill_id === null && $allocations === [] && $invoiceAllocations === []) {
            throw new RuntimeException(__('Choose a category for the added line dated :date before committing.', ['date' => $line->txn_date?->toDateString()]));
        }

        [$taxCodeId, $secondaryTaxCodeId] = $line->suggestedTaxCodeIds();

        // A stale bill set raises a client-safe error here; the whole commit rolls
        // back (no partial import) and the wizard names the bill to reopen.
        $this->recordLine->handle(
            $line,
            $line->suggested_account_id !== null ? (int) $line->suggested_account_id : null,
            $line->suggested_contact_id !== null ? (int) $line->suggested_contact_id : null,
            $line->suggested_bill_id !== null ? (int) $line->suggested_bill_id : null,
            taxCodeId: $taxCodeId,
            secondaryTaxCodeId: $secondaryTaxCodeId,
            billAllocations: $allocations !== [] ? $allocations : null,
            invoiceAllocations: $invoiceAllocations !== [] ? $invoiceAllocations : null,
            classId: $line->suggested_class_id !== null ? (int) $line->suggested_class_id : null,
        );

        return (int) $line->matched_journal_line_id;
    }

    /**
     * Reuse an in-progress reconciliation for the account, or open a fresh one dated
     * to the statement's close, seeding the ending balance from the file when known.
     */
    private function openReconciliation(Account $account, BankStatementImport $import): BankReconciliation
    {
        $existing = BankReconciliation::query()
            ->forAccount($account->id)
            ->inProgress()
            ->first();

        if ($existing) {
            return $existing;
        }

        $statementDate = $import->statement_end_date
            ? CarbonImmutable::parse($import->statement_end_date)
            : $account->company->currentDateTime();

        return $this->reconciliations->begin(
            $account,
            $statementDate,
            (int) ($import->statement_end_balance_cents ?? 0),
        );
    }

    /**
     * Re-point the uploaded statement file at the reconciliation so it shows in the
     * rec's "Statement & documents" panel and is purged with it.
     */
    private function attachStatementFile(BankStatementImport $import, BankReconciliation $rec): void
    {
        if ($import->attachment_id === null) {
            return;
        }

        Attachment::query()
            ->whereKey($import->attachment_id)
            ->update([
                'attachable_type' => $rec->getMorphClass(),
                'attachable_id' => $rec->id,
            ]);
    }
}
