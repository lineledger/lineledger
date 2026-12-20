<?php

namespace App\Services\Posting;

use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Audit\AuditMute;
use App\Support\Accounting\ContactCurrency;
use App\Support\Accounting\ControlAccountBalances;
use App\Support\Accounting\ControlAccountRoles;
use App\Support\Accounting\HomeCurrency;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Closes bill document balances that the general ledger has *already* settled
 * outside the bill-payment system — e.g. a write-off or rounding adjustment booked
 * as a journal entry against the AP control account (common after a full-history
 * import).
 *
 * It posts NO journal entry: the GL is already correct, only the bill document
 * lags. The amount closed is recorded in {@see Bill::$reconciled_cents}, distinct
 * from amount_paid_cents (which the bill-payment poster owns).
 *
 * Hard safety rule: a vendor's open-bill balances are never reconciled below their
 * GL AP balance. We only ever close the "phantom" balance — the difference between
 * what the bill documents show open and what the ledger actually carries — so a
 * vendor the company genuinely still owes is never marked paid.
 *
 * Mirror of {@see InvoiceReconciler}. AP is a liability (credit-normal), so the GL
 * balance is summed as credit − debit (the opposite sign from AR). Only vendor bills
 * hit the AP control account; reimbursements use a separate control account and are
 * excluded.
 */
class BillReconciler
{
    public function __construct(protected AccountingAuditRecorder $auditRecorder) {}

    /**
     * Close as much of this bill's balance as the ledger has already settled for its
     * vendor. Returns the cents reconciled (0 if nothing was eligible).
     */
    public function reconcileBill(Bill $bill): int
    {
        $amount = $this->closableCents($bill);

        if ($amount <= 0) {
            return 0;
        }

        $this->applyReconciliation($bill, $amount);

        return $amount;
    }

    /**
     * How much of this bill's balance the ledger has already settled for its vendor.
     * Nothing for one in another currency than theirs: the credit they hold isn't
     * in its currency.
     */
    public function closableCents(Bill $bill): int
    {
        $company = $bill->company;

        if ($bill->contact_id === null || ! $bill->status->isOpen() || ! ContactCurrency::documents(Bill::query()->whereKey($bill->id), $company)->exists() || $bill->bill_type !== BillType::Vendor) {
            return 0;
        }

        return min($bill->balanceCents(), $this->availableToReconcile($company, (int) $bill->contact_id, $company->currentDateTime()));
    }

    /**
     * Reconcile every vendor's ledger-settled balance across their open bills, oldest
     * first. One-pass cleanup for a migrated book.
     *
     * @return array{bills: int, cents: int} cents: the total closed, in home currency
     */
    public function reconcileCompany(Company $company): array
    {
        $asOf = $company->currentDateTime();
        $apAccountIds = $this->apAccountIds($company);

        if ($apAccountIds === []) {
            return ['bills' => 0, 'cents' => 0];
        }

        $openByContact = ContactCurrency::documents(Bill::query(), $company)
            ->vendor()
            ->whereIn('status', [BillStatus::Posted->value, BillStatus::Partial->value])
            ->whereNotNull('contact_id')
            ->orderBy('bill_date')
            ->orderBy('id')
            ->get()
            ->groupBy('contact_id');

        $billCount = 0;
        $totalCents = 0;

        foreach ($openByContact as $contactId => $bills) {
            $foreign = $this->contactIsForeign($company, (int) $contactId);
            $openDoc = (int) $bills->sum(fn (Bill $b) => $b->balanceCents());
            $gl = $this->glApForContact($company, $apAccountIds, (int) $contactId, $asOf, $foreign);
            $available = max(0, $openDoc - $gl);

            foreach ($bills as $bill) {
                if ($available <= 0) {
                    break;
                }

                $amount = min($bill->balanceCents(), $available);

                if ($amount <= 0) {
                    continue;
                }

                $this->applyReconciliation($bill, $amount);

                $available -= $amount;
                $totalCents += HomeCurrency::of($company, $bill, $amount);
                $billCount++;
            }
        }

        return ['bills' => $billCount, 'cents' => $totalCents];
    }

    /**
     * The portion of a vendor's open-bill document balance that the ledger has already
     * settled — i.e. open-document AP minus GL AP, floored at zero.
     */
    public function availableToReconcile(Company $company, int $contactId, CarbonImmutable $asOf): int
    {
        $apAccountIds = $this->apAccountIds($company);

        if ($apAccountIds === []) {
            return 0;
        }

        $openDoc = (int) ContactCurrency::documents(Bill::query(), $company)
            ->vendor()
            ->where('contact_id', $contactId)
            ->whereIn('status', [BillStatus::Posted->value, BillStatus::Partial->value])
            ->get()
            ->sum(fn (Bill $b) => $b->balanceCents());

        $gl = $this->glApForContact($company, $apAccountIds, $contactId, $asOf, $this->contactIsForeign($company, $contactId));

        return max(0, $openDoc - $gl);
    }

    /**
     * Vendors whose bills are closed for more than the credit the ledger
     * holds for them, and by how much: the vendor credit, payment or entry behind a
     * close has since been made smaller or taken away.
     *
     * The credit a vendor holds is what the bills show owing, less the ledger's
     * balance without the charges no bill stands for
     * ({@see ControlAccountBalances::withoutCharges()}). A new charge uses up no
     * credit, so it never counts against a close. Where a line can't be told apart
     * from a charge, the bill stays closed.
     *
     * Every posted entry counts here, dated ahead or not, as every posted bill does:
     * a payment dated next month has paid its bill already.
     *
     * @param  list<int>|null  $contactIds  null for every vendor
     * @return array<int, int> contact id => cents, in the vendor's currency, lowest id first
     */
    public function excessReconciliation(Company $company, ?array $contactIds = null): array
    {
        // What a bill is closed for beyond its own balance (it was edited down
        // afterwards) takes no credit, so it isn't counted.
        $open = 'total_cents - amount_paid_cents';

        $closed = ContactCurrency::documents(Bill::query(), $company)
            ->vendor()
            ->where('company_id', $company->id)
            ->whereIn('status', [BillStatus::Posted->value, BillStatus::Partial->value, BillStatus::Paid->value])
            ->whereNotNull('contact_id')
            ->when($contactIds !== null, fn ($query) => $query->whereIntegerInRaw('contact_id', $contactIds ?? []))
            ->groupBy('contact_id')
            ->havingRaw('SUM(reconciled_cents) > 0')
            ->orderBy('contact_id')
            // What the bills show owing before any close, and how much of it is closed.
            ->selectRaw("contact_id, SUM({$open}) as owing_cents, SUM(CASE WHEN reconciled_cents > {$open} THEN {$open} ELSE reconciled_cents END) as closed_cents")
            ->toBase()
            ->get();

        if ($closed->isEmpty()) {
            return [];
        }

        $ledger = ControlAccountBalances::withoutCharges($company, $closed->pluck('contact_id')->map(fn ($id): int => (int) $id)->values()->all());
        $excess = [];

        foreach ($closed as $row) {
            $contactId = (int) $row->contact_id;
            $unit = $this->contactIsForeign($company, $contactId) ? 'foreign' : 'home';
            $credit = max(0, (int) $row->owing_cents - ($ledger[$contactId][ControlAccountRoles::VENDOR][$unit] ?? 0));

            if ((int) $row->closed_cents > $credit) {
                $excess[$contactId] = (int) $row->closed_cents - $credit;
            }
        }

        return $excess;
    }

    /**
     * Re-open bills closed for more than the credit the ledger holds, by exactly
     * that much. Returns the cents released. The mirror of {@see reconcileBill}: that
     * closes a balance the ledger has settled, this opens one whose credit has
     * gone. {@see ContactBalances} calls it after an entry took credit away.
     *
     * The order is fixed: a bill that was itself what changed (moved to this vendor
     * without its credit, or edited up again), then the newest first, by date and
     * then id. {@see reconcileCompany} closes the oldest first, so the newest is the
     * one the credit stopped reaching.
     *
     * @param  JournalEntry|null  $cause  the entry that took the credit away, for the audit trail
     */
    public function releaseExcessReconciliation(Company $company, int $contactId, ?JournalEntry $cause = null): int
    {
        $excess = $this->excessReconciliation($company, [$contactId])[$contactId] ?? 0;

        if ($excess <= 0) {
            return 0;
        }

        $bills = ContactCurrency::documents(Bill::query(), $company)
            ->vendor()
            ->where('company_id', $company->id)
            ->where('contact_id', $contactId)
            ->whereIn('status', [BillStatus::Posted->value, BillStatus::Partial->value, BillStatus::Paid->value])
            ->where('reconciled_cents', '>', 0)
            ->orderByDesc('bill_date')
            ->orderByDesc('id')
            ->get()
            ->sortByDesc(fn (Bill $bill): bool => $cause !== null && (int) $bill->journal_entry_id === (int) $cause->id);

        $released = 0;

        foreach ($bills as $bill) {
            $closed = min((int) $bill->reconciled_cents, (int) $bill->total_cents - (int) $bill->amount_paid_cents);
            $release = min($closed, $excess - $released);

            if ($release > 0) {
                $this->applyReconciliation($bill, $closed - $release - (int) $bill->reconciled_cents, $cause);
                $released += $release;
            }
        }

        return $released;
    }

    /**
     * Apply a reconciliation delta (positive closes the phantom, negative releases an
     * over-reconciliation, because of $cause) and re-derive the bill status from what is settled.
     */
    private function applyReconciliation(Bill $bill, int $amount, ?JournalEntry $cause = null): void
    {
        AuditMute::silence(function () use ($bill, $amount): void {
            $bill->reconciled_cents = max(0, (int) $bill->reconciled_cents + $amount);

            if ($bill->balanceCents() <= 0) {
                $bill->status = BillStatus::Paid;
            } elseif ((int) $bill->amount_paid_cents + (int) $bill->reconciled_cents > 0) {
                $bill->status = BillStatus::Partial;
            } else {
                // Nothing settled — the bill is fully open again.
                $bill->status = BillStatus::Posted;
            }

            $bill->save();
        });

        $this->auditRecorder->record(
            (int) $bill->company_id,
            AuditAction::BillReconciled,
            $bill,
            [
                'bill_no' => $bill->bill_no,
                'reconciled_cents' => $amount,
                'reconciled_total_cents' => (int) $bill->reconciled_cents,
                'released' => $amount < 0,
                'new_status' => $bill->status->value,
            ],
            $cause,
        );
    }

    /**
     * Vendor's GL AP balance (credit − debit) as of the date, computed the same way as
     * the AP Aging report so the two always agree. For a foreign vendor the sum is taken
     * over the foreign memo columns, so it stays in the document currency and matches the
     * foreign open-document balance it is compared against.
     *
     * @param  array<int, int>  $apAccountIds
     */
    private function glApForContact(Company $company, array $apAccountIds, int $contactId, CarbonImmutable $asOf, bool $foreign = false): int
    {
        $expression = $foreign
            ? 'jl.foreign_credit_cents - jl.foreign_debit_cents'
            : 'jl.credit_cents - jl.debit_cents';

        // Match the authoritative AP Aging report: include voided entries. Voiding posts
        // a reversing entry (which stays posted) and flags the original voided_at, so the
        // original + reversal net to zero. Excluding the voided original here while its
        // reversal remains would skew GL AP by the voided amount.
        $balance = (int) DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $company->id)
            ->where('je.is_posted', true)
            ->whereIn('jl.account_id', $apAccountIds)
            ->where('jl.contact_id', $contactId)
            ->where('je.entry_date', '<=', $asOf)
            ->tap(fn (Builder $lines) => ContactCurrency::controlLines($lines, $company, 'jl'))
            ->sum(DB::raw($expression));

        // A payment, or a close, an earlier version made across currencies: counted
        // where the documents count it, so no other document looks settled by it.
        $balance += ContactCurrency::settledAcross($company, ControlAccountRoles::VENDOR, [$contactId], $asOf, closes: true)[$contactId]['cents'] ?? 0;

        // A bill dated ahead is among the documents, so it is counted here too.
        // Closing it would take credit this vendor doesn't hold.
        $ahead = ControlAccountBalances::withoutCharges($company, [$contactId]);

        return max($balance, $ahead[$contactId][ControlAccountRoles::VENDOR][$foreign ? 'foreign' : 'home'] ?? 0);
    }

    /**
     * Whether the contact transacts in a foreign currency, so the reconciler compares
     * like-for-like (foreign document balance vs foreign GL balance).
     */
    private function contactIsForeign(Company $company, int $contactId): bool
    {
        $code = Contact::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($contactId)->value('currency_code');

        return $code !== null && ! $company->isHomeCurrency($code);
    }

    /**
     * @return array<int, int>
     */
    private function apAccountIds(Company $company): array
    {
        return Account::query()
            ->where('company_id', $company->id)
            ->where('subtype', AccountSubtype::AccountsPayable->value)
            ->pluck('id')
            ->all();
    }
}
