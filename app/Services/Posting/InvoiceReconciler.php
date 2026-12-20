<?php

namespace App\Services\Posting;

use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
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
 * Closes invoice document balances that the general ledger has *already* settled
 * outside the receipt system — e.g. a write-off or rounding adjustment booked as a
 * journal entry against the AR control account (common after a full-history import).
 *
 * It posts NO journal entry: the GL is already correct, only the invoice document
 * lags. The amount closed is recorded in {@see Invoice::$reconciled_cents}, distinct
 * from amount_paid_cents (which the receipt poster owns).
 *
 * Hard safety rule: a customer's open-invoice balances are never reconciled below
 * their GL AR balance. We only ever close the "phantom" balance — the difference
 * between what the invoice documents show open and what the ledger actually carries —
 * so a customer who genuinely still owes money is never marked paid.
 */
class InvoiceReconciler
{
    public function __construct(protected AccountingAuditRecorder $auditRecorder) {}

    /**
     * Close as much of this invoice's balance as the ledger has already settled for
     * its customer. Returns the cents reconciled (0 if nothing was eligible).
     */
    public function reconcileInvoice(Invoice $invoice): int
    {
        $amount = $this->closableCents($invoice);

        if ($amount <= 0) {
            return 0;
        }

        $this->applyReconciliation($invoice, $amount);

        return $amount;
    }

    /**
     * How much of this invoice's balance the ledger has already settled for its customer.
     * Nothing for one in another currency than theirs: the credit they hold isn't
     * in its currency.
     */
    public function closableCents(Invoice $invoice): int
    {
        $company = $invoice->company;

        if ($invoice->contact_id === null || ! $invoice->status->isOpen() || ! ContactCurrency::documents(Invoice::query()->whereKey($invoice->id), $company)->exists()) {
            return 0;
        }

        return min($invoice->balanceCents(), $this->availableToReconcile($company, (int) $invoice->contact_id, $company->currentDateTime()));
    }

    /**
     * Reconcile every customer's ledger-settled balance across their open invoices,
     * oldest first. One-pass cleanup for a migrated book.
     *
     * @return array{invoices: int, cents: int} cents: the total closed, in home currency
     */
    public function reconcileCompany(Company $company): array
    {
        $asOf = $company->currentDateTime();
        $arAccountIds = $this->arAccountIds($company);

        if ($arAccountIds === []) {
            return ['invoices' => 0, 'cents' => 0];
        }

        $openByContact = ContactCurrency::documents(Invoice::query(), $company)
            ->whereIn('status', [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value])
            ->whereNotNull('contact_id')
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->get()
            ->groupBy('contact_id');

        $invoiceCount = 0;
        $totalCents = 0;

        foreach ($openByContact as $contactId => $invoices) {
            $foreign = $this->contactIsForeign($company, (int) $contactId);
            $openDoc = (int) $invoices->sum(fn (Invoice $i) => $i->balanceCents());
            $gl = $this->glArForContact($company, $arAccountIds, (int) $contactId, $asOf, $foreign);
            $available = max(0, $openDoc - $gl);

            foreach ($invoices as $invoice) {
                if ($available <= 0) {
                    break;
                }

                $amount = min($invoice->balanceCents(), $available);

                if ($amount <= 0) {
                    continue;
                }

                $this->applyReconciliation($invoice, $amount);

                $available -= $amount;
                $totalCents += HomeCurrency::of($company, $invoice, $amount);
                $invoiceCount++;
            }
        }

        return ['invoices' => $invoiceCount, 'cents' => $totalCents];
    }

    /**
     * Customers whose invoices are closed for more than the credit the ledger
     * holds for them, and by how much: the credit memo, payment or entry behind a
     * close has since been made smaller or taken away.
     *
     * The credit a customer holds is what the invoices show owing, less the ledger's
     * balance without the charges no invoice stands for
     * ({@see ControlAccountBalances::withoutCharges()}). A new charge uses up no
     * credit, so it never counts against a close. Where a line can't be told apart
     * from a charge, the invoice stays closed.
     *
     * Every posted entry counts here, dated ahead or not, as every posted invoice does:
     * a payment dated next month has paid its invoice already.
     *
     * @param  list<int>|null  $contactIds  null for every customer
     * @return array<int, int> contact id => cents, in the customer's currency, lowest id first
     */
    public function excessReconciliation(Company $company, ?array $contactIds = null): array
    {
        // What an invoice is closed for beyond its own balance (it was edited down
        // afterwards) takes no credit, so it isn't counted.
        $open = 'total_cents - amount_paid_cents';

        $closed = ContactCurrency::documents(Invoice::query(), $company)
            ->where('company_id', $company->id)
            ->whereIn('status', [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value, InvoiceStatus::Paid->value])
            ->whereNotNull('contact_id')
            ->when($contactIds !== null, fn ($query) => $query->whereIntegerInRaw('contact_id', $contactIds ?? []))
            ->groupBy('contact_id')
            ->havingRaw('SUM(reconciled_cents) > 0')
            ->orderBy('contact_id')
            // What the invoices show owing before any close, and how much of it is closed.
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
            $credit = max(0, (int) $row->owing_cents - ($ledger[$contactId][ControlAccountRoles::CUSTOMER][$unit] ?? 0));

            if ((int) $row->closed_cents > $credit) {
                $excess[$contactId] = (int) $row->closed_cents - $credit;
            }
        }

        return $excess;
    }

    /**
     * Re-open invoices closed for more than the credit the ledger holds, by exactly
     * that much. Returns the cents released. The mirror of {@see reconcileInvoice}: that
     * closes a balance the ledger has settled, this opens one whose credit has
     * gone. {@see ContactBalances} calls it after an entry took credit away.
     *
     * The order is fixed: an invoice that was itself what changed (moved to this customer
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

        $invoices = ContactCurrency::documents(Invoice::query(), $company)
            ->where('company_id', $company->id)
            ->where('contact_id', $contactId)
            ->whereIn('status', [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value, InvoiceStatus::Paid->value])
            ->where('reconciled_cents', '>', 0)
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->get()
            ->sortByDesc(fn (Invoice $invoice): bool => $cause !== null && (int) $invoice->journal_entry_id === (int) $cause->id);

        $released = 0;

        foreach ($invoices as $invoice) {
            $closed = min((int) $invoice->reconciled_cents, (int) $invoice->total_cents - (int) $invoice->amount_paid_cents);
            $release = min($closed, $excess - $released);

            if ($release > 0) {
                $this->applyReconciliation($invoice, $closed - $release - (int) $invoice->reconciled_cents, $cause);
                $released += $release;
            }
        }

        return $released;
    }

    /**
     * The portion of a customer's open-invoice document balance that the ledger has
     * already settled — i.e. open-document AR minus GL AR, floored at zero.
     */
    public function availableToReconcile(Company $company, int $contactId, CarbonImmutable $asOf): int
    {
        $arAccountIds = $this->arAccountIds($company);

        if ($arAccountIds === []) {
            return 0;
        }

        $openDoc = (int) ContactCurrency::documents(Invoice::query(), $company)
            ->where('contact_id', $contactId)
            ->whereIn('status', [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value])
            ->get()
            ->sum(fn (Invoice $i) => $i->balanceCents());

        $gl = $this->glArForContact($company, $arAccountIds, $contactId, $asOf, $this->contactIsForeign($company, $contactId));

        return max(0, $openDoc - $gl);
    }

    /**
     * Apply a reconciliation delta (positive closes the phantom, negative releases an
     * over-reconciliation, because of $cause) and re-derive the invoice status from what is settled.
     */
    private function applyReconciliation(Invoice $invoice, int $amount, ?JournalEntry $cause = null): void
    {
        AuditMute::silence(function () use ($invoice, $amount): void {
            $invoice->reconciled_cents = max(0, (int) $invoice->reconciled_cents + $amount);

            if ($invoice->balanceCents() <= 0) {
                $invoice->status = InvoiceStatus::Paid;
            } elseif ($invoice->settledCents() > 0) {
                $invoice->status = InvoiceStatus::Partial;
            } else {
                // Nothing settled — the invoice is fully open again.
                $invoice->status = InvoiceStatus::Posted;
            }

            $invoice->save();
        });

        $this->auditRecorder->record(
            (int) $invoice->company_id,
            AuditAction::InvoiceReconciled,
            $invoice,
            [
                'invoice_no' => $invoice->invoice_no,
                'reconciled_cents' => $amount,
                'reconciled_total_cents' => (int) $invoice->reconciled_cents,
                'released' => $amount < 0,
                'new_status' => $invoice->status->value,
            ],
            $cause,
        );
    }

    /**
     * Customer's GL AR balance (debit − credit) as of the date, computed the same way
     * as the AR Aging report so the two always agree. For a foreign customer the sum
     * is taken over the foreign memo columns, so it stays in the document currency and
     * matches the foreign open-document balance it is compared against.
     *
     * @param  array<int, int>  $arAccountIds
     */
    private function glArForContact(Company $company, array $arAccountIds, int $contactId, CarbonImmutable $asOf, bool $foreign = false): int
    {
        $expression = $foreign
            ? 'jl.foreign_debit_cents - jl.foreign_credit_cents'
            : 'jl.debit_cents - jl.credit_cents';

        // Match the authoritative AR Aging report: include voided entries. Voiding posts
        // a reversing entry (which stays posted) and flags the original voided_at, so the
        // original + reversal net to zero. Excluding the voided original here while its
        // reversal remains would skew GL AR by the voided amount.
        $balance = (int) DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $company->id)
            ->where('je.is_posted', true)
            ->whereIn('jl.account_id', $arAccountIds)
            ->where('jl.contact_id', $contactId)
            ->where('je.entry_date', '<=', $asOf)
            ->tap(fn (Builder $lines) => ContactCurrency::controlLines($lines, $company, 'jl'))
            ->sum(DB::raw($expression));

        // A payment, or a close, an earlier version made across currencies: counted
        // where the documents count it, so no other document looks settled by it.
        $balance += ContactCurrency::settledAcross($company, ControlAccountRoles::CUSTOMER, [$contactId], $asOf, closes: true)[$contactId]['cents'] ?? 0;

        // An invoice dated ahead is among the documents, so it is counted here too.
        // Closing it would take credit this customer doesn't hold.
        $ahead = ControlAccountBalances::withoutCharges($company, [$contactId]);

        return max($balance, $ahead[$contactId][ControlAccountRoles::CUSTOMER][$foreign ? 'foreign' : 'home'] ?? 0);
    }

    /**
     * Whether the contact transacts in a foreign currency, so the reconciler
     * compares like-for-like (foreign document balance vs foreign GL balance).
     */
    private function contactIsForeign(Company $company, int $contactId): bool
    {
        $code = Contact::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($contactId)->value('currency_code');

        return $code !== null && ! $company->isHomeCurrency($code);
    }

    /**
     * @return array<int, int>
     */
    private function arAccountIds(Company $company): array
    {
        return Account::query()
            ->where('company_id', $company->id)
            ->where('subtype', AccountSubtype::AccountsReceivable->value)
            ->pluck('id')
            ->all();
    }
}
