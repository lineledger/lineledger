<?php

namespace App\Services\Posting;

use App\Models\Company;
use App\Models\DeletedTransaction;
use App\Models\JournalEntry;
use App\Support\Database\OrganizationTurn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Allocates the next sequential entry number per company.
 * Format: JE-{6-digit-zero-padded-counter}, e.g. JE-000001.
 *
 * Outside a transaction (the journal form suggesting a number as it opens)
 * nothing is kept, so nothing is locked or waited for.
 */
class EntryNumberGenerator
{
    public function next(Company $company): string
    {
        return OrganizationTurn::inWrite()
            ? DB::transaction(fn (): string => $this->find($company, lock: true))
            : $this->find($company, lock: false);
    }

    private function find(Company $company, bool $lock): string
    {
        $last = JournalEntry::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('entry_no', 'like', 'JE-%')
            ->orderByDesc('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->first();

        $nextSeq = 1;

        // A run of more digits than an integer holds isn't a counter to go on from.
        if ($last && preg_match('/JE-(\d{1,18})(?!\d)/', $last->entry_no, $m)) {
            $nextSeq = ((int) $m[1]) + 1;
        }

        // A deleted transaction's entry numbers are never handed out again:
        // the audit trail and the Voided/Deleted report still name them.
        $deleted = (int) DeletedTransaction::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->max('max_entry_seq');

        $nextSeq = max($nextSeq, $deleted + 1);

        // The newest entry usually holds the highest number, but not
        // always: a number typed by hand can sit below the sequence. Step
        // past any number already taken rather than hand out a duplicate.
        // Locking reads see rows committed since this transaction began.
        do {
            $candidate = 'JE-'.str_pad((string) $nextSeq++, 6, '0', STR_PAD_LEFT);
        } while ($this->taken($company, $candidate, $lock));

        return $candidate;
    }

    private function taken(Company $company, string $entryNo, bool $lock): bool
    {
        return JournalEntry::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('entry_no', $entryNo)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->value('id') !== null;
    }
}
