<?php

namespace App\Services\Posting;

use App\Enums\AccountSubtype;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Support\Accounting\ControlAccountBalances;
use App\Support\Accounting\ControlAccountRoles;
use App\Support\CurrentCompany;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps what hangs off the A/R and A/P control accounts in step with them. The
 * ledger core calls it for every entry that is posted, rebuilt in place, voided
 * or deleted ({@see JournalPoster}, TransactionDeleter), so no document poster
 * has to think of it:
 *
 *  - the cached balances on contacts (ar_balance_cents, ap_balance_cents), at
 *    once and in the same transaction, for everyone the entry names and, when
 *    its lines were rewritten, everyone they named before;
 *  - the invoices and bills "Close settled balance" closed against credit that
 *    is no longer there, re-opened by the reconcilers once the whole save has
 *    committed. An entry is posted before its document is marked posted or
 *    void and before payments are applied, so documents and ledger can only be
 *    held against each other when all of that is done.
 *
 * Both look at the ledger as it is, not at what the entry changed, so running
 * twice, or late, comes to the same result.
 */
final class ContactBalances
{
    public function __construct(
        private readonly InvoiceReconciler $invoices,
        private readonly BillReconciler $bills,
    ) {}

    /**
     * The customers and vendors on the entry's A/R and A/P lines, as saved.
     *
     * @return list<int>
     */
    public function contactsOn(JournalEntry $entry): array
    {
        return DB::table('journal_lines as l')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.journal_entry_id', $entry->id)
            ->whereNotNull('l.contact_id')
            ->whereIn('a.subtype', [AccountSubtype::AccountsReceivable->value, AccountSubtype::AccountsPayable->value])
            ->distinct()
            ->orderBy('l.contact_id')
            ->pluck('l.contact_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /** A posted entry's lines are new, or it has just been posted. */
    public function entryChanged(JournalEntry $entry): void
    {
        $this->changed((int) $entry->company_id, $this->contactsOn($entry), $entry);
    }

    /**
     * The posted ledger has changed for these customers and vendors.
     *
     * @param  list<int>|null  $contactIds  null for everyone in the organization (a bulk import)
     * @param  JournalEntry|null  $entry  the entry that did it, for the audit trail
     */
    public function changed(int $companyId, ?array $contactIds, ?JournalEntry $entry = null): void
    {
        if ($contactIds === []) {
            return;
        }

        $this->refresh($companyId, $contactIds);

        $entryId = $entry?->id;
        DB::afterCommit(fn () => $this->reopen($companyId, $contactIds, $entryId));
    }

    /**
     * Cached balances that differ from the ledger.
     *
     * @param  list<int>|null  $contactIds  null for everyone in the organization
     * @return list<array{id: int, ar: int, ap: int, cached_ar: int, cached_ap: int}>
     */
    public function drift(int $companyId, ?array $contactIds = null): array
    {
        $ledger = ControlAccountBalances::byContact($companyId, $contactIds);
        $drift = [];

        $contacts = DB::table('contacts')
            ->where('company_id', $companyId)
            ->when($contactIds !== null, fn ($query) => $query->whereIntegerInRaw('id', $contactIds ?? []))
            ->orderBy('id')
            ->get(['id', 'ar_balance_cents', 'ap_balance_cents']);

        foreach ($contacts as $contact) {
            $balances = $ledger[(int) $contact->id] ?? [];
            $ar = $balances[ControlAccountRoles::CUSTOMER]['home'] ?? 0;
            $ap = $balances[ControlAccountRoles::VENDOR]['home'] ?? 0;

            if ((int) $contact->ar_balance_cents === $ar && (int) $contact->ap_balance_cents === $ap) {
                continue;
            }

            $drift[] = [
                'id' => (int) $contact->id,
                'ar' => $ar,
                'ap' => $ap,
                'cached_ar' => (int) $contact->ar_balance_cents,
                'cached_ap' => (int) $contact->ap_balance_cents,
            ];
        }

        return $drift;
    }

    /**
     * Bring the cached balances back to the ledger. Plain updates: a customer
     * being invoiced is not a change to the customer, so neither updated_at nor
     * row_version moves and nothing is audited or sent to webhooks.
     *
     * @param  list<int>|null  $contactIds  null for everyone in the organization
     * @return int how many contacts were wrong
     */
    public function refresh(int $companyId, ?array $contactIds = null): int
    {
        $drift = $this->drift($companyId, $contactIds);

        foreach ($drift as $contact) {
            DB::table('contacts')->where('id', $contact['id'])->update([
                'ar_balance_cents' => $contact['ar'],
                'ap_balance_cents' => $contact['ap'],
            ]);
        }

        return count($drift);
    }

    /**
     * Re-open the invoices and bills closed for more than the ledger settles.
     * What caused it has been saved by now, so a failure here is reported and
     * not thrown: the save must not look as if it had failed. The next entry
     * for the same contact, or integrity:check --fix, puts it right.
     *
     * @param  list<int>|null  $contactIds
     */
    private function reopen(int $companyId, ?array $contactIds, ?int $entryId): void
    {
        try {
            $company = Company::query()->find($companyId);

            if ($company === null) {
                return;
            }

            CurrentCompany::during($company, function () use ($company, $contactIds, $entryId): void {
                foreach ([$this->invoices, $this->bills] as $reconciler) {
                    foreach (array_keys($reconciler->excessReconciliation($company, $contactIds)) as $contactId) {
                        DB::transaction(fn () => $reconciler->releaseExcessReconciliation(
                            $company,
                            $contactId,
                            $entryId !== null ? JournalEntry::query()->find($entryId) : null,
                        ));
                    }
                }
            });
        } catch (Throwable $e) {
            report($e);
        }
    }
}
