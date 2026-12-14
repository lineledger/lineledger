<?php

namespace App\Services\Banking\Import;

use App\Enums\BankReconciliationStatus;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Deletion\DeletableDocuments;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Reconciliation\BankReconciliationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Takes a committed statement import back out, as if the file had never been
 * imported: every transaction its lines created (journal entries, expenses,
 * bill payments, transfers, …) is deleted through {@see TransactionDeleter},
 * so each leaves its usual tombstone and audit row; the existing transactions
 * it matched are unticked from the reconciliation the commit filled in; and
 * the import and its lines are removed, so the same file can be imported
 * again without its rows counting as duplicates.
 *
 * All or nothing up front: {@see blockers()} runs every delete preview, plus
 * the checks a delete only makes when it runs (closed periods, completed
 * reconciliations), and {@see undo()} refuses while any remain. The deletes
 * themselves cannot share one transaction (the deleter takes edit locks
 * first), so a failure part-way stops with what is left still linked to the
 * import; running the undo again finishes it.
 */
class StatementImportUndoer
{
    public function __construct(
        private readonly TransactionDeleter $deleter,
        private readonly BankReconciliationService $reconciliations,
    ) {}

    /**
     * The transactions the import's lines created, one per document (a
     * transfer pairs two lines on one entry).
     *
     * @return list<Model>
     */
    public function createdDocuments(BankStatementImport $import): array
    {
        $entryIds = $import->lines()
            ->whereNotNull('created_journal_entry_id')
            ->pluck('created_journal_entry_id')
            ->unique()
            ->all();

        $documents = [];

        foreach (JournalEntry::query()->whereIn('id', $entryIds)->orderBy('id')->get() as $entry) {
            $document = $this->documentFor($entry);
            $documents[$document::class.'#'.$document->getKey()] = $document;
        }

        return array_values($documents);
    }

    /**
     * Why the import can't be undone right now; empty when it can.
     *
     * @return list<string>
     */
    public function blockers(BankStatementImport $import): array
    {
        if (! $import->isCommitted()) {
            return [__('Only an imported statement can be undone. Use Start over for one still being reviewed.')];
        }

        $company = $import->account()->firstOrFail()->company;
        $blockers = [];

        foreach ($this->createdDocuments($import) as $document) {
            $label = $this->label($document);

            if (! DeletableDocuments::supports($document)) {
                $blockers[] = __(':document can’t be deleted, so the import can’t be undone. Void it instead.', ['document' => $label]);

                continue;
            }

            foreach ($this->deleter->preview($document)->blockers as $blocker) {
                $blockers[] = $label.': '.$blocker->message;
            }

            $entryIds = $this->entryIdsOf($document);
            $entryDates = JournalEntry::query()
                ->where(fn ($q) => $q->whereKey($entryIds)->orWhereIn('reverses_entry_id', $entryIds))
                ->pluck('entry_date');

            foreach ($entryDates as $date) {
                if ($date !== null && $company->isLockedFor($date)) {
                    $blockers[] = __(':document is dated in a closed period. Move the closing date back first.', ['document' => $label]);

                    break;
                }
            }
        }

        $reconciled = DB::table('journal_lines')
            ->join('bank_reconciliations', 'bank_reconciliations.id', '=', 'journal_lines.bank_reconciliation_id')
            ->where('bank_reconciliations.status', BankReconciliationStatus::Completed->value)
            ->whereIn('journal_lines.id', $this->bankLineIds($import))
            ->exists();

        if ($reconciled) {
            $blockers[] = __('Some of its transactions are on a completed reconciliation. Undo that reconciliation first.');
        }

        return array_values(array_unique($blockers));
    }

    /**
     * Undo the import. Returns how many transactions were deleted.
     *
     * @throws RuntimeException when anything blocks it
     */
    public function undo(BankStatementImport $import, ?User $actor = null): int
    {
        $blockers = $this->blockers($import);

        if ($blockers !== []) {
            throw new RuntimeException(implode(' ', $blockers));
        }

        $reason = __('Undo statement import: :file', ['file' => (string) $import->original_filename]);
        $deleted = 0;

        foreach ($this->createdDocuments($import) as $document) {
            try {
                $this->deleter->delete($document, $reason, $actor);
                $deleted++;
            } catch (Throwable $e) {
                throw new RuntimeException(__(':count of the import’s transactions were deleted before :document stopped it: :reason Undo the import again to finish.', [
                    'count' => $deleted,
                    'document' => $this->label($document),
                    'reason' => $e->getMessage(),
                ]), previous: $e);
            }
        }

        DB::transaction(function () use ($import): void {
            $import->refresh();
            $rec = $import->bank_reconciliation_id !== null
                ? BankReconciliation::query()->find($import->bank_reconciliation_id)
                : null;

            if ($rec !== null && $rec->isInProgress()) {
                $matched = $this->matchedJournalLineIds($import);
                $rec->forceFill([
                    'marked_line_ids' => array_values(array_diff($rec->markedLineIds(), $matched)),
                ])->save();
            }

            $import->lines()->delete();
            $import->delete();

            // A reconciliation the import filled in and nothing else uses goes
            // with it, taking the statement file the commit moved onto it.
            if ($rec !== null && $rec->isInProgress() && $this->isUntouched($rec->fresh())) {
                $this->reconciliations->cancel($rec);
            }
        });

        return $deleted;
    }

    /**
     * The document that owns an entry: the entry itself for a bank-feed or
     * manual entry, otherwise the expense, payment, transfer, … that posted it.
     */
    private function documentFor(JournalEntry $entry): Model
    {
        if ($entry->source_type === null || in_array($entry->source_type, JournalEntry::JOURNAL_DELETABLE_SOURCES, true)) {
            return $entry;
        }

        return $entry->source()->first() ?? $entry;
    }

    /**
     * @return list<int>
     */
    private function entryIdsOf(Model $document): array
    {
        if ($document instanceof JournalEntry) {
            return [(int) $document->id];
        }

        return JournalEntry::query()
            ->where('source_type', $document->getMorphClass())
            ->where('source_id', $document->getKey())
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Every ledger line the import's lines point at, matched or created.
     *
     * @return list<int>
     */
    private function bankLineIds(BankStatementImport $import): array
    {
        return $import->lines()
            ->whereNotNull('matched_journal_line_id')
            ->pluck('matched_journal_line_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Ledger lines the import matched rather than created.
     *
     * @return list<int>
     */
    private function matchedJournalLineIds(BankStatementImport $import): array
    {
        return $import->lines()
            ->whereNull('created_journal_entry_id')
            ->whereNotNull('matched_journal_line_id')
            ->pluck('matched_journal_line_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    private function isUntouched(BankReconciliation $rec): bool
    {
        return $rec->markedLineIds() === []
            && $rec->service_charge_entry_id === null
            && $rec->interest_earned_entry_id === null
            && ! BankStatementImport::query()->where('bank_reconciliation_id', $rec->id)->exists();
    }

    private function label(Model $document): string
    {
        $handler = DeletableDocuments::supports($document) ? DeletableDocuments::handlerFor($document) : null;
        $summary = $handler?->summary($document) ?? [];
        $noun = $handler?->type()->noun() ?? __('transaction');

        return trim(ucfirst($noun).' '.($summary['document_number'] ?? ''));
    }
}
