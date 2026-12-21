<?php

namespace App\Concerns;

use App\Services\Posting\JournalPoster;
use App\Services\Tax\TaxPeriodLockGuard;

/**
 * For a posted document that is edited in place. Its Save action rewrites the
 * lines before its poster reposts the entry, so the poster could no longer see
 * a tax code the edit took off. The action notes the codes first, and the
 * poster hands them to {@see JournalPoster::ensureTaxNotFiled()}.
 *
 * The entry itself shows any tax that was charged; this also covers a code
 * that charges none (zero-rated, exempt), which a UK return counts in its sales
 * and purchase totals.
 */
trait RemembersReplacedTaxCodes
{
    /** @var list<int> */
    protected array $replacedTaxCodeIds = [];

    /**
     * Call just before the document's lines are deleted to be written again.
     */
    public function rememberTaxCodesBeingReplaced(): void
    {
        // A draft has nothing in the ledger, so nothing a return has counted.
        if ($this->getAttribute('journal_entry_id') === null) {
            return;
        }

        $this->replacedTaxCodeIds = TaxPeriodLockGuard::codesOn($this->lines()->get())
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->merge($this->replacedTaxCodeIds)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    public function replacedTaxCodeIds(): array
    {
        return $this->replacedTaxCodeIds;
    }
}
