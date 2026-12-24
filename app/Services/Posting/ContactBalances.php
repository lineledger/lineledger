<?php

namespace App\Services\Posting;

use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Scopes\CompanyScope;
use App\Support\Accounting\ControlAccountBalances;
use App\Support\Accounting\ControlAccountRoles;
use App\Support\CurrentCompany;
use Illuminate\Database\Eloquent\Model;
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
 * Documents are looked at only when the entry may have taken credit away: one
 * that lowered the balance is voided, reversed, deleted, made smaller or moved to
 * another contact, or its credit is refunded or applied. A new invoice, bill or
 * charge never does that, so it is never why a document opens, not even one an
 * older release left closed. How much credit is left is the reconcilers' to say,
 * from the ledger as it is and not from what the entry changed, so running
 * twice, or late, comes to the same result.
 */
final class ContactBalances
{
    public function __construct(
        private readonly InvoiceReconciler $invoices,
        private readonly BillReconciler $bills,
    ) {}

    /** An entry has been posted. */
    public function posted(JournalEntry $entry): void
    {
        $raised = $this->update((int) $entry->company_id, array_keys($this->on($entry)));

        if ($raised !== [] && $this->givesCreditBack($entry)) {
            $this->reopenAfterSave((int) $entry->company_id, $raised, (int) $entry->id);
        }
    }

    /**
     * What a posted entry does to each customer and vendor on its A/R and A/P
     * lines, as saved: positive for what adds to the balance.
     *
     * @return array<int, array<string, array{home: int, foreign: int}>> contact id => role => change
     */
    public function on(JournalEntry $entry): array
    {
        return ControlAccountBalances::ofEntry((int) $entry->company_id, (int) $entry->id);
    }

    /**
     * A posted entry's lines have been taken off and are being written again.
     *
     * @param  array<int, array<string, array{home: int, foreign: int}>>  $before  what {@see on()} said of the old lines
     */
    public function rewriting(JournalEntry $entry, array $before): void
    {
        $companyId = (int) $entry->company_id;
        $entryId = (int) $entry->id;

        $this->update($companyId, array_keys($before));

        DB::afterCommit(function () use ($companyId, $entryId, $before): void {
            $entry = JournalEntry::withoutGlobalScopes()->find($entryId);

            if ($entry !== null) {
                $this->reopen($companyId, $this->lostCredit($entry, $before, $this->on($entry)), $entryId);
            }
        });
    }

    /** A posted entry's new lines are in place. */
    public function rewritten(JournalEntry $entry): void
    {
        $this->update((int) $entry->company_id, array_keys($this->on($entry)));
    }

    /**
     * Posted entries have been deleted.
     *
     * @param  list<int>|null  $contactIds  whom they named; null for everyone in the organization
     */
    public function deleted(int $companyId, ?array $contactIds): void
    {
        $this->reopenAfterSave($companyId, $this->update($companyId, $contactIds));
    }

    /** A payment's credit has paid this invoice without its own entry changing. */
    public function creditApplied(Invoice $invoice): void
    {
        $this->reopenAfterSave((int) $invoice->company_id, [(int) $invoice->contact_id], (int) $invoice->journal_entry_id);
    }

    /**
     * Cached balances that differ from the ledger.
     *
     * @param  list<int>|null  $contactIds  null for everyone in the organization
     * @return list<array{id: int, ar: int, ap: int, cached_ar: int, cached_ap: int}>
     */
    public function drift(int $companyId, ?array $contactIds = null, bool $lock = false): array
    {
        // The contacts first. An entry posted between the two reads is then in the
        // ledger but not yet in what was read here, and refresh() sees that the
        // stored balance has moved on. The other way round, the old ledger would
        // be written over the balance that entry has just brought up to date.
        $contacts = DB::table('contacts')
            ->where('company_id', $companyId)
            ->when($contactIds !== null, fn ($query) => $query->whereIntegerInRaw('id', $contactIds ?? []))
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['id', 'ar_balance_cents', 'ap_balance_cents']);

        $ledger = ControlAccountBalances::byContact($companyId, $contactIds);
        $drift = [];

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
     * row_version moves and nothing is audited or sent to webhooks. One that a
     * save has changed since it was read here is left to that save.
     *
     * @param  list<int>|null  $contactIds  null for everyone in the organization
     * @return int how many contacts were wrong
     */
    public function refresh(int $companyId, ?array $contactIds = null): int
    {
        return $this->write($this->drift($companyId, $contactIds));
    }

    /**
     * refresh() for the contacts an entry names, within the entry's own
     * transaction: their rows are locked first, so nothing can change them in
     * between.
     *
     * @param  list<int>|null  $contactIds
     * @return list<int> those whose balance went up
     */
    private function update(int $companyId, ?array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }

        $drift = $this->drift($companyId, $contactIds, lock: $contactIds !== null);
        $this->write($drift);

        return array_column(array_filter(
            $drift,
            fn (array $contact): bool => $contact['ar'] > $contact['cached_ar'] || $contact['ap'] > $contact['cached_ap'],
        ), 'id');
    }

    /**
     * @param  list<array{id: int, ar: int, ap: int, cached_ar: int, cached_ap: int}>  $drift
     * @return int how many were still as they were read
     */
    private function write(array $drift): int
    {
        $written = 0;

        foreach ($drift as $contact) {
            $written += DB::table('contacts')
                ->where('id', $contact['id'])
                ->where('ar_balance_cents', $contact['cached_ar'])
                ->where('ap_balance_cents', $contact['cached_ap'])
                ->update([
                    'ar_balance_cents' => $contact['ar'],
                    'ap_balance_cents' => $contact['ap'],
                ]);
        }

        return $written;
    }

    /** Whether the entry undoes another one or pays a customer's credit back. */
    private function givesCreditBack(JournalEntry $entry): bool
    {
        if ($entry->reverses_entry_id !== null) {
            return true;
        }

        $source = $this->source($entry);

        return ($source instanceof Cheque || $source instanceof CustomerReceipt) && $source->isRefund();
    }

    /** The document an entry belongs to, where it matters here which one that is. */
    private function source(JournalEntry $entry): ?Model
    {
        return in_array($entry->source_type, [Invoice::class, Bill::class, CustomerReceipt::class, BillPayment::class, Cheque::class], true)
            ? $entry->source()->withoutGlobalScope(CompanyScope::class)->first()
            : null;
    }

    /**
     * The customers and vendors who may hold less credit since an entry was
     * rewritten.
     *
     * @param  array<int, array<string, array{home: int, foreign: int}>>  $before
     * @param  array<int, array<string, array{home: int, foreign: int}>>  $after
     * @return list<int>
     */
    private function lostCredit(JournalEntry $entry, array $before, array $after): array
    {
        $source = $this->source($entry);

        // An invoice or bill holds no credit, but may have left its own behind: it
        // moved to another contact, or was made smaller than what it was closed
        // for and then larger again.
        if ($source instanceof Invoice || $source instanceof Bill) {
            $role = $source instanceof Invoice ? ControlAccountRoles::CUSTOMER : ControlAccountRoles::VENDOR;
            $was = $before[(int) $source->contact_id][$role][$source->isForeignCurrency() ? 'foreign' : 'home'] ?? 0;

            return (int) $source->reconciled_cents > max(0, $was - (int) $source->amount_paid_cents) ? [(int) $source->contact_id] : [];
        }

        $contactIds = array_keys($before + $after);

        // What a payment is applied to can change without its own lines changing.
        if ($source instanceof CustomerReceipt || $source instanceof BillPayment) {
            return $contactIds;
        }

        $givesBack = $this->givesCreditBack($entry);
        $lost = [];

        foreach ($contactIds as $contactId) {
            foreach ([ControlAccountRoles::CUSTOMER, ControlAccountRoles::VENDOR] as $role) {
                $was = $before[$contactId][$role]['home'] ?? 0;
                $is = $after[$contactId][$role]['home'] ?? 0;

                // Making a charge larger takes no credit.
                if ($is > $was && ($was < 0 || $givesBack)) {
                    $lost[] = $contactId;
                }
            }
        }

        return array_values(array_unique($lost));
    }

    /** @param  list<int>  $contactIds */
    private function reopenAfterSave(int $companyId, array $contactIds, ?int $entryId = null): void
    {
        if ($contactIds !== []) {
            DB::afterCommit(fn () => $this->reopen($companyId, $contactIds, $entryId));
        }
    }

    /**
     * Re-open the invoices and bills closed for more than the credit that is left.
     * What caused it has been saved by now, so a failure here is reported and
     * not thrown: the save must not look as if it had failed. integrity:check
     * lists what is left closed, and its --fix opens it.
     *
     * @param  list<int>  $contactIds
     */
    private function reopen(int $companyId, array $contactIds, ?int $entryId = null): void
    {
        if ($contactIds === []) {
            return;
        }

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
