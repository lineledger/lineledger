<?php

namespace App\Services\Posting;

use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\ChequeStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Exceptions\Posting\AlreadyPostedException;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\UnbalancedJournalException;
use App\Models\Account;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\ReceiptApplication;
use App\Scopes\CompanyScope;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Audit\AuditMute;
use App\Services\Currency\ExchangeRateService;
use App\Services\Reconciliation\BankReconciliationLockGuard;
use App\Support\Banking\BankLineMemo;
use App\Support\Currency;
use App\Support\Money;
use App\Support\Sales\DocumentLineSequence;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Posts a customer receipt to the GL.
 *   DR  Deposit-to account (Undeposited Funds or Bank)   amount
 *   CR    Accounts Receivable                            amount
 * Applications update invoice.amount_paid_cents and status.
 */
class ReceiptPoster
{
    public function __construct(
        protected JournalPoster $journalPoster,
        protected EntryNumberGenerator $entryNumbers,
        protected AccountingAuditRecorder $auditRecorder,
        protected ControlAccountResolver $controlAccounts,
        protected ExchangeRateService $exchangeRates,
        protected CustomerRefundGuard $refundGuard,
        protected BankReconciliationLockGuard $reconciliationLockGuard,
        protected DepositedReceipts $depositedReceipts,
        protected ReceiptRowLocks $locks,
        protected RefundedCredit $refundedCredit,
        protected DocumentCurrencyGuard $currencies,
    ) {}

    public function post(CustomerReceipt $receipt): JournalEntry
    {
        // Begins with the row locks because posting a refund writes to the
        // sales receipt it gives back, which comes before it (ReceiptRowLocks).
        return $this->locks->transaction($receipt, fn () => AuditMute::silence(function () use ($receipt) {
            $receipt->loadMissing('applications.invoice', 'company');

            if ($receipt->journal_entry_id) {
                throw AlreadyPostedException::for((int) $receipt->journal_entry_id);
            }

            if ($receipt->company->isLockedFor(CarbonImmutable::parse($receipt->receipt_date))) {
                throw PeriodLockedException::for(
                    CarbonImmutable::parse($receipt->receipt_date),
                    CarbonImmutable::parse($receipt->company->lock_date),
                );
            }

            $this->assertAmountValid($receipt);
            $this->refundGuard->assertWithinSource($receipt);
            $this->ensureApplicationsPayable((int) $receipt->company_id, (int) $receipt->contact_id, $receipt->currency_code, $receipt->applications, $receipt);

            $ar = $this->controlAccounts->resolve($receipt->company, AccountSubtype::AccountsReceivable, $receipt->currency_code);

            $entry = JournalEntry::create([
                'entry_no' => $this->entryNumbers->next($receipt->company),
                'entry_date' => $receipt->receipt_date,
                'memo' => 'Receipt '.$receipt->receipt_no.' — '.$receipt->contact->display_name,
                'source_type' => CustomerReceipt::class,
                'source_id' => $receipt->id,
            ]);

            $this->buildReceiptLines($entry, $receipt, $ar);

            $entry->refresh();
            $this->journalPoster->post($entry);

            $receipt->forceFill([
                'status' => ReceiptStatus::Posted,
                'posted_at' => now(),
                'posted_by_user_id' => Auth::id(),
                'journal_entry_id' => $entry->id,
            ])->save();

            $this->applyToInvoices($receipt);

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $receipt->company_id,
                AuditAction::CustomerReceiptPosted,
                $receipt,
                [
                    'receipt_no' => $receipt->receipt_no,
                    'receipt_date' => optional($receipt->receipt_date)->toDateString(),
                    'amount_cents' => (int) $receipt->amount_cents,
                    'contact_id' => (int) $receipt->contact_id,
                    'deposit_to_account_id' => (int) $receipt->deposit_to_account_id,
                    'journal_entry_id' => (int) $entry->id,
                    'journal' => AccountingAuditRecorder::snapshotJournalEntry($entry),
                ],
                $entry,
            );

            return $entry;
        }));
    }

    /**
     * Re-post a posted receipt in place after the user edits it.
     *
     * Steps in a single transaction:
     *   1. Mutate the existing journal entry — delete its lines, rebuild from the
     *      edited deposit account/amount.
     *   2. Recompute every invoice the receipt applies to NOW and every invoice
     *      it applied to BEFORE the edit (SaveReceipt remembers those on the
     *      instance it returns) from the canonical ledger of live applications,
     *      so a receipt moved from one invoice to another leaves the old invoice
     *      unpaid again instead of stuck at "paid".
     *   3. Safety net: recompute any other invoice of the contact(s) involved
     *      whose cached paid amount disagrees with its live applications, so
     *      historic drift heals the next time the receipt is touched.
     *   4. Recompute affected account balances.
     *
     * Lock-date is enforced on both the original posting date and the (possibly
     * new) receipt date — neither side can fall in a closed period. All of it
     * works from the receipt's locked row, so a void that got there first is seen.
     */
    public function repost(CustomerReceipt $receipt): JournalEntry
    {
        return $this->locks->transaction($receipt, fn () => AuditMute::silence(function () use ($receipt) {
            $receipt->loadMissing('applications.invoice', 'company', 'journalEntry.lines', 'contact');

            if (! $receipt->journal_entry_id) {
                throw new RuntimeException(__('Receipt has not been posted yet — call post() instead.'));
            }

            if ($receipt->status === ReceiptStatus::Void) {
                throw new RuntimeException(__('Cannot repost a voided receipt.'));
            }

            InvoicePaymentLineSync::ensureChangedThroughInvoice($receipt);

            $entry = $receipt->journalEntry;
            $journalBefore = AccountingAuditRecorder::snapshotJournalEntry($entry);
            $lockDate = $receipt->company->lock_date;

            $originalEntryDate = CarbonImmutable::parse($entry->entry_date);
            $newEntryDate = CarbonImmutable::parse($receipt->receipt_date);

            if ($receipt->company->isLockedFor($originalEntryDate)) {
                throw PeriodLockedException::for($originalEntryDate, CarbonImmutable::parse($lockDate));
            }

            if ($receipt->company->isLockedFor($newEntryDate)) {
                throw PeriodLockedException::for($newEntryDate, CarbonImmutable::parse($lockDate));
            }

            $this->assertAmountValid($receipt);

            if ($receipt->isRefund()) {
                $this->refundGuard->assertWithinSource($receipt);
            } else {
                $this->ensureAmountCoversRefunds($receipt);
            }

            // Every invoice whose paid amount this edit can change: the ones
            // the receipt applies to now, plus the ones it applied to before
            // SaveReceipt rewrote the rows (it remembers them on the instance).
            // Each is recomputed from scratch below, which unwinds the old
            // application and applies the new one in one step.
            $touchedInvoiceIds = array_values(array_unique(array_map('intval', array_merge(
                $receipt->applications->pluck('invoice_id')->all(),
                $receipt->previousApplicationInvoiceIds(),
            ))));

            // The rebuild deletes and rewrites every line, so refuse it if a
            // completed reconciliation has claimed one of them.
            $this->reconciliationLockGuard->ensureLinesNotReconciled((int) $receipt->company_id, $entry->lines);

            // Capture old JE account ids for balance recompute
            $oldAccountIds = $entry->lines->pluck('account_id')->all();

            // 2. Mutate the journal entry
            $ar = $this->controlAccounts->resolve($receipt->company, AccountSubtype::AccountsReceivable, $receipt->currency_code);

            $entry->forceFill([
                'entry_date' => $receipt->receipt_date,
                'memo' => 'Receipt '.$receipt->receipt_no.' — '.$receipt->contact->display_name,
            ])->save();

            $this->journalPoster->clearLines($entry);

            $this->buildReceiptLines($entry, $receipt, $ar);

            $entry->refresh();

            if (! $entry->isBalanced()) {
                throw UnbalancedJournalException::from(
                    $entry->totalDebitsCents(),
                    $entry->totalCreditsCents(),
                );
            }

            $this->journalPoster->ensureLineAccountsInCompany($entry);

            // 3. Recompute each touched invoice's amount_paid from the
            // CURRENT set of all live applications (across all receipts).
            // This naturally unwinds whatever the old application was and
            // applies the new one in one step.
            $newAccountIds = $entry->lines->pluck('account_id')->all();
            foreach (array_unique(array_merge($oldAccountIds, $newAccountIds)) as $id) {
                Account::withoutGlobalScopes()->find($id)?->recomputeBalance();
            }

            foreach ($touchedInvoiceIds as $invoiceId) {
                $invoice = Invoice::withoutGlobalScopes()->find($invoiceId);
                if (! $invoice) {
                    continue;
                }
                $this->recomputeInvoicePaidFromAllReceipts($invoice);
            }

            // Safety net for anything the explicit list missed (a caller that
            // rewrote applications without going through SaveReceipt, or drift
            // left behind before previous applications were tracked).
            $contactIds = [(int) $receipt->contact_id, $receipt->previousContactId()];
            $this->recomputeDriftedInvoicesForContacts((int) $receipt->company_id, $contactIds);

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $receipt->company_id,
                AuditAction::CustomerReceiptReposted,
                $receipt,
                [
                    'receipt_no' => $receipt->receipt_no,
                    'amount_cents' => (int) $receipt->amount_cents,
                    'journal_before' => $journalBefore,
                    'journal_after' => AccountingAuditRecorder::snapshotJournalEntry($entry),
                ],
                $entry,
            );

            return $entry;
        }), rerun: true);
    }

    /**
     * Refuse a payment edit that would leave less unapplied credit than has
     * already been refunded from it — lowering its amount, or applying the
     * refunded credit to an invoice. The refund would then pay out credit the
     * payment no longer holds, leaving the customer's AR in debit with nothing
     * on the documents to explain it. Used by SaveReceipt before anything is
     * posted, and by repost() for callers that skip the Action.
     */
    public function ensureAmountCoversRefunds(CustomerReceipt $receipt): void
    {
        if ($receipt->isRefund()) {
            return;
        }

        $refunded = $receipt->refundedCents();

        if ($refunded <= 0) {
            return;
        }

        if ((int) $receipt->amount_cents - $receipt->appliedCents() < $refunded) {
            throw new PostingValidationException(__(
                ':amount of this payment has been refunded to the customer, so it must keep at least that much unapplied. Remove the refund first if the payment needs to change.',
                ['amount' => Money::fromCents($refunded)->toDecimalString()],
            ));
        }
    }

    /**
     * Refuse applications this receipt can't make. Each must name a posted
     * invoice of the receipt's own organization and customer, never another
     * organization's or another customer's, for a positive amount no larger
     * than the invoice still has open for this receipt ({@see openBalancesFor()});
     * an invoice named twice is held to the two amounts together. Nor can it be
     * in another currency than the receipt ({@see DocumentCurrencyGuard}), except
     * for what this receipt already pays of one since an earlier release. Used by
     * SaveReceipt before anything is written, and by post() for a draft saved
     * earlier, whose invoice may have been paid since.
     *
     * @param  ?string  $currencyCode  the receipt's; null for the home currency
     * @param  iterable<array<string, mixed>|ReceiptApplication>  $applications
     *
     * @throws PostingValidationException
     */
    public function ensureApplicationsPayable(int $companyId, int $contactId, ?string $currencyCode, iterable $applications, ?CustomerReceipt $receipt = null): void
    {
        $amounts = [];

        foreach ($applications as $application) {
            $cents = (int) ($application['amount_cents'] ?? 0);

            if ($cents <= 0) {
                throw new PostingValidationException(__('Apply a positive amount to each invoice.'));
            }

            $invoiceId = (int) ($application['invoice_id'] ?? 0);
            $amounts[$invoiceId] = ($amounts[$invoiceId] ?? 0) + $cents;
        }

        if ($amounts === []) {
            return;
        }

        // Row locks first: a receipt posting against one of these invoices at
        // the same moment waits for this one, and the paid amounts read below
        // are the latest committed ones.
        $invoices = Invoice::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $companyId)
            ->whereKey(array_keys($amounts))
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $open = $this->openBalancesFor($invoices, $receipt);

        foreach ($amounts as $invoiceId => $cents) {
            $invoice = $invoices->get($invoiceId);

            if (! $invoice instanceof Invoice) {
                throw new PostingValidationException(__('That invoice could not be found.'));
            }

            $no = ['no' => $invoice->invoice_no];

            if ((int) $invoice->contact_id !== $contactId) {
                throw new PostingValidationException(__('Invoice :no belongs to a different customer.', $no));
            }

            if (! in_array($invoice->status, [InvoiceStatus::Posted, InvoiceStatus::Partial, InvoiceStatus::Paid], true)) {
                throw new PostingValidationException(__('Invoice :no is not open for payment.', $no));
            }

            $otherCurrency = $this->currencies->refusal($invoice->company, $invoice, $currencyCode);

            if ($otherCurrency !== null) {
                $already = $receipt?->exists ? $this->liveAppliedCentsByInvoice([$invoiceId], (int) $receipt->id)[$invoiceId] ?? 0 : 0;

                if ($cents > $already) {
                    throw new PostingValidationException($otherCurrency);
                }
            }

            $available = $open[$invoiceId] ?? 0;

            if ($available <= 0) {
                throw new PostingValidationException(__('Invoice :no has nothing left to pay.', $no));
            }

            if ($cents > $available) {
                throw new PostingValidationException(__("Cannot apply more than invoice :no's open balance of :amount.", [
                    ...$no,
                    'amount' => Money::fromCents($available)->toDecimalString(),
                ]));
            }
        }
    }

    /**
     * What each invoice still has open for $receipt to apply, keyed by invoice
     * id: its total, less any balance reconciled away, less what OTHER posted
     * receipts already pay. That last figure is read two ways and the larger
     * wins: from the ledger of live applications (what repost() and
     * integrity:check recompute the invoice from), and from the cached paid
     * amount, which a receipt posted a moment earlier has already raised once
     * the invoice's row lock is ours. So neither a drifted cache nor a racing
     * receipt opens room that isn't there. The receipt's own live application
     * counts as open: it is what an edit may re-apply.
     *
     * @param  iterable<Invoice>  $invoices
     * @return array<int, int>
     */
    public function openBalancesFor(iterable $invoices, ?CustomerReceipt $receipt = null): array
    {
        $invoices = collect($invoices)->keyBy('id');
        $ids = $invoices->keys()->map(fn ($id) => (int) $id)->all();

        $live = $this->liveAppliedCentsByInvoice($ids);
        $own = $receipt?->exists ? $this->liveAppliedCentsByInvoice($ids, (int) $receipt->id) : [];

        $open = [];

        foreach ($invoices as $id => $invoice) {
            $ownCents = $own[$id] ?? 0;
            $paidByOthers = max(($live[$id] ?? 0) - $ownCents, (int) $invoice->amount_paid_cents - $ownCents);

            $open[(int) $id] = max(0, (int) $invoice->total_cents - (int) $invoice->reconciled_cents - $paidByOthers);
        }

        return $open;
    }

    /**
     * Live applications per invoice, uncapped, in one grouped query — or only
     * those of one receipt. Keyed by invoice id; an invoice with none is absent.
     *
     * @param  list<int>  $invoiceIds
     * @return array<int, int>
     */
    public function liveAppliedCentsByInvoice(array $invoiceIds, ?int $receiptId = null): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        return $this->liveApplications()
            ->whereIn('ra.invoice_id', $invoiceIds)
            ->when($receiptId !== null, fn (Builder $query) => $query->where('ra.customer_receipt_id', $receiptId))
            ->groupBy('ra.invoice_id')
            ->selectRaw('ra.invoice_id, SUM(ra.amount_cents) as applied_cents')
            ->pluck('applied_cents', 'invoice_id')
            ->map(fn ($cents) => (int) $cents)
            ->all();
    }

    /**
     * Sum applications across all posted, non-void receipts targeting this
     * invoice. Updates amount_paid_cents and status. This is the safe
     * canonical recompute — no matter what mutations happen on receipts,
     * the invoice ends up consistent with the ledger of applications.
     * Public so integrity:check --fix can repair a drifted cache.
     */
    public function recomputeInvoicePaidFromAllReceipts(Invoice $invoice): void
    {
        // A voided invoice stays void, and a draft a draft, whatever happens to
        // the payments once applied to it.
        if (in_array($invoice->status, [InvoiceStatus::Draft, InvoiceStatus::Void], true)) {
            return;
        }

        $invoice->forceFill([
            'amount_paid_cents' => $this->expectedPaidCents($invoice),
        ])->save();

        $this->refreshInvoiceStatus($invoice);
    }

    /**
     * What amount_paid_cents SHOULD be: live applications from posted receipts,
     * capped at the total. A plain query so it reads the same in a request, a
     * queued job and a console command regardless of the bound company.
     */
    public function expectedPaidCents(Invoice $invoice): int
    {
        return min($this->liveAppliedCents($invoice), (int) $invoice->total_cents);
    }

    /**
     * Live applications from posted, non-deleted receipts — uncapped, so it can
     * exceed the invoice total when the data is already over-applied.
     */
    public function liveAppliedCents(Invoice $invoice): int
    {
        return (int) $this->liveApplications()
            ->where('ra.invoice_id', $invoice->id)
            ->sum('ra.amount_cents');
    }

    /**
     * The numbers of the receipts those applications come from, without the
     * ones the invoice's own Payment lines recorded.
     *
     * @return list<string>
     */
    public function separateReceiptNumbers(Invoice $invoice): array
    {
        return $this->liveApplications()
            ->where('ra.invoice_id', $invoice->id)
            ->where(fn (Builder $query) => $query->whereNull('r.paid_on_invoice_id')->orWhere('r.paid_on_invoice_id', '!=', $invoice->id))
            ->orderBy('r.id')
            ->pluck('r.receipt_no')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Receipt applications that count against an invoice: those of posted,
     * non-deleted receipts. The one definition every paid-amount figure uses.
     */
    private function liveApplications(): Builder
    {
        return DB::table('receipt_applications as ra')
            ->join('customer_receipts as r', 'r.id', '=', 'ra.customer_receipt_id')
            ->where('r.status', ReceiptStatus::Posted->value)
            ->whereNull('r.deleted_at');
    }

    /**
     * Refuse an invoice total below what its receipts already apply. The excess
     * has nowhere to go: the paid cache caps at the total, and integrity:check
     * keeps flagging the over-application until someone edits the receipts. So
     * it's stopped here, by SaveInvoice before anything is written and by
     * InvoicePoster::repost() for callers that skip the Action.
     */
    public function ensureTotalCoversApplications(Invoice $invoice): void
    {
        // The invoice's own Payment lines count at what they say now, not at the
        // payments they posted last time: InvoicePaymentLineSync brings those in
        // step once the edit is saved.
        $applied = (int) $this->liveApplications()
            ->where('ra.invoice_id', $invoice->id)
            ->where(fn (Builder $query) => $query->whereNull('r.paid_on_invoice_id')->orWhere('r.paid_on_invoice_id', '!=', $invoice->id))
            ->sum('ra.amount_cents')
            + DocumentLineSequence::paymentTotal($invoice->lines()->get());

        // A total below zero with nothing applied is not about receipts:
        // InvoicePoster::repost() says what is wrong with it.
        if ($applied > 0 && (int) $invoice->total_cents < $applied) {
            throw new PostingValidationException(__(
                'Receipts have already applied :amount to this invoice, so its total can\'t go below that. Reduce the amount applied on the receipt first, or issue a credit memo to give the difference back.',
                ['amount' => Money::fromCents($applied)->toDecimalString()],
            ));
        }

        // Nor to nothing at all while a credit memo or a write-off has closed
        // part of it: the invoice would be left owing the customer that much.
        if ((int) $invoice->total_cents === 0 && (int) $invoice->reconciled_cents > 0) {
            throw new PostingValidationException(__(
                'A credit or a journal entry has already settled :amount of this invoice, so its total can\'t go down to 0.00.',
                ['amount' => Money::fromCents((int) $invoice->reconciled_cents)->toDecimalString()],
            ));
        }
    }

    /**
     * Recompute every posted/partial/paid invoice of the given contacts whose
     * cached paid amount disagrees with its live applications. One grouped
     * query finds the drift, so this stays cheap however long the contact's
     * history is; only the drifted rows are touched. Returns how many.
     *
     * @param  array<int, int|null>  $contactIds
     */
    public function recomputeDriftedInvoicesForContacts(int $companyId, array $contactIds): int
    {
        $contactIds = array_values(array_unique(array_filter(array_map('intval', $contactIds))));
        if ($contactIds === []) {
            return 0;
        }

        $fixed = 0;
        foreach ($this->driftedInvoiceRows($companyId, $contactIds) as $row) {
            $invoice = Invoice::withoutGlobalScopes()->find((int) $row->id);
            if ($invoice) {
                $this->recomputeInvoicePaidFromAllReceipts($invoice);
                $fixed++;
            }
        }

        return $fixed;
    }

    /**
     * Posted/partial/paid invoices whose cached amount_paid_cents differs from
     * what their live applications (posted, non-deleted receipts) say, capped
     * at the total. One grouped query; each row carries id, invoice_no,
     * total_cents, amount_paid_cents and live_cents (the uncapped sum).
     *
     * @param  list<int>|null  $contactIds  null = every contact in the company
     * @return Collection<int, \stdClass>
     */
    public function driftedInvoiceRows(int $companyId, ?array $contactIds = null): Collection
    {
        return $this->invoicePaidCacheQuery($companyId, $contactIds)
            ->whereRaw('i.amount_paid_cents <> CASE WHEN COALESCE(x.live_cents, 0) > i.total_cents THEN i.total_cents ELSE COALESCE(x.live_cents, 0) END')
            ->get();
    }

    /**
     * Invoices whose live applications exceed their total — more money applied
     * than was billed. The cache repair caps at the total, so this can only be
     * resolved by editing the receipts; it is reported, never "fixed".
     *
     * @return Collection<int, \stdClass>
     */
    public function overAppliedInvoiceRows(int $companyId): Collection
    {
        return $this->invoicePaidCacheQuery($companyId)
            ->whereRaw('COALESCE(x.live_cents, 0) > i.total_cents')
            ->get();
    }

    /**
     * Payments that have paid back more than they left unapplied: applied plus
     * refunded exceeds the payment's amount. The refund guards refuse this on
     * every write, so a row here means data written around them; it is
     * reported, never "fixed" — only removing a refund or an application can
     * resolve it.
     *
     * @return Collection<int, \stdClass>
     */
    public function overRefundedReceiptRows(int $companyId): Collection
    {
        $applied = DB::table('receipt_applications')
            ->groupBy('customer_receipt_id')
            ->selectRaw('customer_receipt_id, SUM(amount_cents) as applied_cents');

        $byCard = DB::table('customer_receipts')
            ->where('company_id', $companyId)
            ->whereNotNull('refunded_receipt_id')
            ->where('status', '!=', ReceiptStatus::Void->value)
            ->whereNull('deleted_at')
            ->groupBy('refunded_receipt_id')
            ->selectRaw('refunded_receipt_id, SUM(-amount_cents) as refunded_cents');

        $byCheque = DB::table('cheques')
            ->where('company_id', $companyId)
            ->whereNotNull('refunded_receipt_id')
            ->where('status', '!=', ChequeStatus::Void->value)
            ->whereNull('deleted_at')
            ->groupBy('refunded_receipt_id')
            ->selectRaw('refunded_receipt_id, SUM(amount_cents) as refunded_cents');

        return DB::table('customer_receipts as r')
            ->leftJoinSub($applied, 'a', 'a.customer_receipt_id', '=', 'r.id')
            ->leftJoinSub($byCard, 'rc', 'rc.refunded_receipt_id', '=', 'r.id')
            ->leftJoinSub($byCheque, 'rq', 'rq.refunded_receipt_id', '=', 'r.id')
            ->where('r.company_id', $companyId)
            ->whereNull('r.deleted_at')
            ->where('r.status', '!=', ReceiptStatus::Void->value)
            ->where(fn ($q) => $q->whereNotNull('rc.refunded_cents')->orWhereNotNull('rq.refunded_cents'))
            ->whereRaw('COALESCE(a.applied_cents, 0) + COALESCE(rc.refunded_cents, 0) + COALESCE(rq.refunded_cents, 0) > r.amount_cents')
            ->orderBy('r.id')
            ->select(['r.id', 'r.receipt_no', 'r.amount_cents'])
            ->selectRaw('COALESCE(a.applied_cents, 0) as applied_cents, COALESCE(rc.refunded_cents, 0) + COALESCE(rq.refunded_cents, 0) as refunded_cents')
            ->get();
    }

    /**
     * @param  list<int>|null  $contactIds
     */
    private function invoicePaidCacheQuery(int $companyId, ?array $contactIds = null): Builder
    {
        $live = $this->liveApplications()
            ->groupBy('ra.invoice_id')
            ->selectRaw('ra.invoice_id, SUM(ra.amount_cents) as live_cents');

        $query = DB::table('invoices as i')
            ->leftJoinSub($live, 'x', 'x.invoice_id', '=', 'i.id')
            ->where('i.company_id', $companyId)
            ->whereNull('i.deleted_at')
            ->whereIn('i.status', [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value, InvoiceStatus::Paid->value])
            ->orderBy('i.id')
            ->select(['i.id', 'i.invoice_no', 'i.total_cents', 'i.amount_paid_cents'])
            ->selectRaw('COALESCE(x.live_cents, 0) as live_cents');

        if ($contactIds !== null) {
            $query->whereIn('i.contact_id', $contactIds);
        }

        return $query;
    }

    public function void(CustomerReceipt $receipt, ?CarbonImmutable $voidDate = null): void
    {
        // Begins by locking the receipt's row, as a new refund of this payment and
        // a deposit taking it do, so one of those and this void can't both go
        // through. Everything below works from the locked row.
        $this->locks->transaction($receipt, fn () => AuditMute::silence(function () use ($receipt, $voidDate) {
            $receipt->loadMissing('journalEntry', 'applications.invoice');

            if (! $receipt->journal_entry_id) {
                throw new RuntimeException(__('Receipt is not posted.'));
            }

            if ($receipt->status === ReceiptStatus::Void) {
                throw new RuntimeException(__('Receipt is already voided.'));
            }

            InvoicePaymentLineSync::ensureChangedThroughInvoice($receipt);

            // A refund pays back this payment's unapplied credit. Voiding the
            // payment would leave that refund standing against a credit that no
            // longer exists, so the refunds come off first. Draft refund cheques
            // count too: posting one later would hit the same problem.
            if (! $receipt->isRefund() && $receipt->hasLiveRefunds()) {
                throw new PostingValidationException(__('This payment has been refunded. Remove its refunds first, then void the payment.'));
            }

            if ($receipt->isRefund() && ($deposit = $this->refundGuard->depositHolding($receipt)) !== null) {
                throw new PostingValidationException(__('This refund is on deposit :no. Remove it from the deposit first, then void the refund.', [
                    'no' => $deposit->deposit_no,
                ]));
            }

            // The same holds for a payment: the deposit that holds it has moved
            // its money to the bank, and would keep a line for a payment that
            // no longer exists.
            $this->depositedReceipts->ensureNotHeld($receipt);

            $this->journalPoster->void($receipt->journalEntry, $voidDate, "Void of receipt {$receipt->receipt_no}");

            // Void first, then recompute each applied invoice from the ledger of
            // live applications — the same canonical formula repost() and
            // integrity:check use — instead of subtracting from a cache that
            // may itself be stale.
            $receipt->forceFill([
                'status' => ReceiptStatus::Void,
                'voided_at' => now(),
                'voided_by_user_id' => Auth::id(),
            ])->save();

            foreach ($receipt->applications as $app) {
                if ($app->invoice) {
                    $this->recomputeInvoicePaidFromAllReceipts($app->invoice);
                }
            }

            $this->auditRecorder->record(
                (int) $receipt->company_id,
                AuditAction::CustomerReceiptVoided,
                $receipt,
                [
                    'receipt_no' => $receipt->receipt_no,
                    'voided_at' => optional($receipt->voided_at)->format('Y-m-d H:i:s.u'),
                    'journal_entry_id' => (int) $receipt->journal_entry_id,
                ],
                $receipt->journalEntry,
            );
        }), rerun: true);
    }

    protected function applyToInvoices(CustomerReceipt $receipt): void
    {
        foreach ($receipt->applications as $app) {
            // Re-fetch the invoice under a row lock instead of incrementing the
            // in-memory relation. Two receipts posting against the same invoice
            // concurrently would otherwise read the same amount_paid_cents and
            // one write would clobber the other (lost update). lockForUpdate
            // serializes them so each adds to the latest committed value. (It is
            // a no-op on SQLite, which runs serially in tests anyway.)
            $invoice = Invoice::withoutGlobalScopes()
                ->where('company_id', $receipt->company_id)
                ->whereKey($app->invoice_id)
                ->lockForUpdate()
                ->first();

            if ($invoice === null) {
                continue;
            }

            $newPaid = (int) $invoice->amount_paid_cents + (int) $app->amount_cents;

            $invoice->forceFill([
                'amount_paid_cents' => min($newPaid, (int) $invoice->total_cents),
            ])->save();

            $this->refreshInvoiceStatus($invoice);
        }
    }

    protected function refreshInvoiceStatus(Invoice $invoice): void
    {
        // With nothing settled only a total of 0.00 leaves no balance: paid too.
        if ($invoice->balanceCents() <= 0) {
            $invoice->status = InvoiceStatus::Paid;
        } elseif ($invoice->settledCents() > 0) {
            $invoice->status = InvoiceStatus::Partial;
        } else {
            $invoice->status = InvoiceStatus::Posted;
        }

        $invoice->save();
    }

    /**
     * Validate the receipt amount and applications.
     *
     * Ordinary receipts must be positive. A refund receipt — one linked to a
     * credit memo or to the payment whose unapplied credit it pays back,
     * recording money returned to the customer via the debit machine — must be
     * negative and apply to no invoices; its negative AR credit posts a
     * balanced entry that debits AR and credits Undeposited Funds, clearing the
     * customer's credit.
     */
    protected function assertAmountValid(CustomerReceipt $receipt): void
    {
        $amount = (int) $receipt->amount_cents;

        if ($amount === 0) {
            throw PostingValidationException::zeroTotal(__('Receipt amount cannot be zero.'));
        }

        if ($receipt->isRefund()) {
            if ($amount > 0) {
                throw new RuntimeException(__('Refund receipt amount must be negative.'));
            }

            if ($receipt->applications->isNotEmpty()) {
                throw new RuntimeException(__('A refund receipt cannot be applied to invoices.'));
            }

            return;
        }

        if ($amount < 0) {
            throw new RuntimeException(__('Receipt amount must be positive.'));
        }

        $totalApplied = (int) $receipt->applications->sum('amount_cents');

        if ($totalApplied > $amount) {
            throw new RuntimeException(__('Applied amount exceeds receipt total.'));
        }
    }

    /**
     * Build the journal entry for a receipt. A positive (ordinary) receipt debits
     * the deposit-to account and credits AR; a negative (refund) receipt flips
     * both sides, keeping the entry balanced with positive magnitudes.
     *
     * For a foreign receipt the deposit lands in home cents at the receipt's rate,
     * while AR is cleared at each settled invoice's original rate (so the foreign
     * AR control nets to zero). The home-cents difference between cash received
     * and AR cleared is the realized exchange gain/loss.
     */
    protected function buildReceiptLines(JournalEntry $entry, CustomerReceipt $receipt, Account $arAccount): void
    {
        if (! $receipt->isForeignCurrency()) {
            $this->buildHomeReceiptLines($entry, $receipt, $arAccount->id);

            return;
        }

        $this->buildForeignReceiptLines($entry, $receipt, $arAccount);
    }

    protected function buildHomeReceiptLines(JournalEntry $entry, CustomerReceipt $receipt, int $arAccountId): void
    {
        $amount = (int) $receipt->amount_cents;

        $entry->lines()->create([
            'account_id' => $receipt->deposit_to_account_id,
            'debit_cents' => max($amount, 0),
            'credit_cents' => max(-$amount, 0),
            'memo' => BankLineMemo::forSource($receipt),
            'line_order' => 0,
        ]);

        $entry->lines()->create([
            'account_id' => $arAccountId,
            'debit_cents' => max(-$amount, 0),
            'credit_cents' => max($amount, 0),
            'memo' => 'AR — '.$receipt->contact->display_name,
            'contact_id' => $receipt->contact_id,
            'line_order' => 1,
        ]);
    }

    /**
     * Deposit debits the home value received at the receipt rate (with the
     * foreign memo when the deposit account is in the receipt's currency); AR is
     * credited per application at each invoice's locked rate (plus the unapplied
     * remainder at the receipt rate), the last payment of an invoice clearing
     * what is left of it to the cent. A refund of a credit memo debits AR at the
     * credit memo's locked rate instead, since that is what the credit was
     * booked at ({@see RefundedCredit}). The home-cents residual balances to
     * Exchange Gain/Loss.
     */
    protected function buildForeignReceiptLines(JournalEntry $entry, CustomerReceipt $receipt, Account $arAccount): void
    {
        $amount = (int) $receipt->amount_cents;
        $currency = mb_strtoupper((string) $receipt->currency_code);
        $ratePay = $this->lockReceiptRate($receipt);

        $depositHome = Currency::toHomeCents($amount, $ratePay);

        // Deposited into an account in the receipt's own currency (a USD payment
        // into USD chequing), the deposit leg carries the foreign amount too, so
        // that account's foreign balance rises by what reached it and its
        // statement reconciles against it. Into a home account it is a plain
        // home-cents leg.
        $depositCurrency = Account::withoutGlobalScopes()->whereKey($receipt->deposit_to_account_id)->value('currency_code');
        $depositMemo = $depositCurrency !== null && mb_strtoupper((string) $depositCurrency) === $currency
            ? Currency::lineMemo($currency, $ratePay, max($amount, 0), max(-$amount, 0))
            : [];

        $entry->lines()->create([
            'account_id' => $receipt->deposit_to_account_id,
            'debit_cents' => max($depositHome, 0),
            'credit_cents' => max(-$depositHome, 0),
            'memo' => BankLineMemo::forSource($receipt),
            'line_order' => 0,
            ...$depositMemo,
        ]);

        $this->buildForeignReceivableLines($entry, $receipt, $arAccount, $ratePay, $depositHome);
    }

    /**
     * The rest of a foreign receipt's entry, after the line for the money: the
     * receivable each application clears, the remainder left on account, and
     * the realized gain or loss that balances them against $depositHome, what
     * the money was worth. Each application remembers the home cents it cleared
     * ({@see SettledHomeCents}).
     */
    private function buildForeignReceivableLines(JournalEntry $entry, CustomerReceipt $receipt, Account $arAccount, string $ratePay, int $depositHome): void
    {
        $amount = (int) $receipt->amount_cents;
        $currency = mb_strtoupper((string) $receipt->currency_code);
        $settled = $this->settledByOthers($receipt);

        $order = 1;
        $arNetCreditHome = 0; // home cents credited to AR (negative = net debit)
        $appliedForeign = 0;

        foreach ($receipt->applications as $application) {
            $foreign = (int) $application->amount_cents;
            $invoiceRate = (string) ($application->invoice?->fx_rate ?? $ratePay);
            $home = $settled->clear((int) $application->invoice_id, $invoiceRate, $foreign);
            $appliedForeign += $foreign;
            $arNetCreditHome += $home;

            $application->forceFill(['home_amount_cents' => $home])->save();

            $entry->lines()->create([
                'account_id' => $arAccount->id,
                'debit_cents' => max(-$home, 0),
                'credit_cents' => max($home, 0),
                'memo' => 'AR — '.$receipt->contact->display_name,
                'contact_id' => $receipt->contact_id,
                'line_order' => $order++,
                ...Currency::lineMemo($currency, $invoiceRate, 0, $foreign),
            ]);
        }

        // Unapplied remainder: on-account credit at the receipt rate, or the whole
        // of a refund at the rate of the credit memo it pays back. Signed so
        // refunds (negative) debit AR.
        $remainderForeign = $amount - $appliedForeign;

        if ($remainderForeign !== 0) {
            $memo = $this->refundedCredit->foreignMemo($receipt);
            $arRate = $memo !== null ? (string) $memo->fx_rate : $ratePay;
            $home = $memo !== null
                ? -$this->refundedCredit->homeCents($memo, $receipt, (int) $arAccount->id, [-$remainderForeign])[0]
                : Currency::toHomeCents($remainderForeign, $ratePay);
            $arNetCreditHome += $home;

            $entry->lines()->create([
                'account_id' => $arAccount->id,
                'debit_cents' => max(-$home, 0),
                'credit_cents' => max($home, 0),
                'memo' => 'AR — '.$receipt->contact->display_name,
                'contact_id' => $receipt->contact_id,
                'line_order' => $order++,
                ...Currency::lineMemo($currency, $arRate, max(-$remainderForeign, 0), max($remainderForeign, 0)),
            ]);
        }

        // Realized FX residual: the amount needed to balance the entry in home
        // cents goes to Exchange Gain/Loss (debit = loss, credit = gain).
        $residual = $arNetCreditHome - $depositHome;

        if ($residual !== 0) {
            $entry->lines()->create([
                'account_id' => $this->exchangeGainLossAccountId($receipt),
                'debit_cents' => max($residual, 0),
                'credit_cents' => max(-$residual, 0),
                'memo' => 'Realized exchange '.($residual < 0 ? 'gain' : 'loss'),
                'line_order' => $order++,
            ]);
        }
    }

    /**
     * What the other posted receipts have cleared on the invoices this one pays.
     */
    private function settledByOthers(CustomerReceipt $receipt): SettledHomeCents
    {
        return new SettledHomeCents($this->liveApplications()
            ->whereIn('ra.invoice_id', $receipt->applications->pluck('invoice_id')->all())
            ->where('ra.customer_receipt_id', '!=', $receipt->id)
            ->get(['ra.invoice_id as document_id', 'ra.amount_cents', 'ra.home_amount_cents']));
    }

    /**
     * Apply some of the credit a posted receipt left on account to an invoice,
     * without anybody editing the receipt. Runs inside the caller's
     * transaction, with the receipt's row locked; the caller brings the
     * invoice's paid amount up to date.
     *
     * A home-currency receipt's entry says the same either way. A foreign one
     * credited the receivable at its own rate, so its entry changes with the
     * application. One whose entry can't change (it is dated in a closed
     * period, say) is applied only at the invoice's own rate, which leaves no
     * exchange difference to book.
     *
     * @return bool false when the credit has to stay on account
     */
    public function applyPostedCredit(CustomerReceipt $receipt, Invoice $invoice, int $cents): bool
    {
        $foreign = $receipt->isForeignCurrency();
        $resplit = $foreign && $this->canResplitReceivable($receipt);

        if ($foreign && ! $resplit && Currency::normalizeRate($receipt->fx_rate) !== Currency::normalizeRate($invoice->fx_rate)) {
            return false;
        }

        ReceiptApplication::create([
            'customer_receipt_id' => $receipt->id,
            'invoice_id' => $invoice->id,
            'amount_cents' => $cents,
        ]);

        if ($resplit) {
            $this->resplitReceivable($receipt);
        }

        return true;
    }

    /**
     * Whether a posted foreign receipt's entry is the one this poster writes
     * and is in an open period.
     */
    private function canResplitReceivable(CustomerReceipt $receipt): bool
    {
        $entry = $receipt->journalEntry;

        if ($entry === null || $receipt->company->isLockedFor(CarbonImmutable::parse($entry->entry_date))) {
            return false;
        }

        $settlement = [
            (int) $this->controlAccounts->resolve($receipt->company, AccountSubtype::AccountsReceivable, $receipt->currency_code)->id,
            $this->exchangeGainLossAccountId($receipt),
        ];
        [$money, $rest] = $entry->lines->partition(fn (JournalLine $line): bool => (int) $line->account_id === (int) $receipt->deposit_to_account_id);

        return $money->count() === 1
            && $rest->every(fn (JournalLine $line): bool => in_array((int) $line->account_id, $settlement, true));
    }

    /**
     * Bring a posted foreign receipt's entry in step with an application added
     * to it: the receivable comes off at the invoice's rate and the difference
     * is realized, as if the receipt had been saved with the application. The
     * line for the money doesn't change, so a receipt whose bank line is
     * reconciled can still be applied.
     */
    private function resplitReceivable(CustomerReceipt $receipt): void
    {
        $receipt->load('applications.invoice', 'journalEntry.lines');

        $entry = $receipt->journalEntry;
        $journalBefore = AccountingAuditRecorder::snapshotJournalEntry($entry);
        $accountIds = $entry->lines->pluck('account_id')->all();
        $money = $entry->lines->where('account_id', $receipt->deposit_to_account_id)->sole();

        $entry->lines()->whereKeyNot($money->getKey())->delete();

        $this->buildForeignReceivableLines(
            $entry,
            $receipt,
            $this->controlAccounts->resolve($receipt->company, AccountSubtype::AccountsReceivable, $receipt->currency_code),
            $this->lockReceiptRate($receipt),
            (int) $money->debit_cents - (int) $money->credit_cents,
        );

        $entry->refresh();

        if (! $entry->isBalanced()) {
            throw UnbalancedJournalException::from($entry->totalDebitsCents(), $entry->totalCreditsCents());
        }

        $this->journalPoster->ensureLineAccountsInCompany($entry);
        $this->journalPoster->recomputeAccounts([...$accountIds, ...$entry->lines->pluck('account_id')->all()]);

        // What the receipt leaves on account has changed, for anyone holding it open.
        $receipt->bumpRowVersion();

        $this->auditRecorder->record(
            (int) $receipt->company_id,
            AuditAction::CustomerReceiptReposted,
            $receipt,
            [
                'receipt_no' => $receipt->receipt_no,
                'amount_cents' => (int) $receipt->amount_cents,
                'journal_before' => $journalBefore,
                'journal_after' => AccountingAuditRecorder::snapshotJournalEntry($entry),
            ],
            $entry,
        );
    }

    /**
     * The receipt's exchange rate, with its home value kept beside it. A rate
     * already on the receipt wins: the one the user typed, or the one locked
     * at an earlier post, so a repost converts at the same rate until someone
     * changes it. Otherwise the rate on file for the receipt date is locked
     * now. Either way home_amount_cents is brought back to the amount at that
     * rate, which an edit to the amount alone would otherwise leave stale.
     */
    protected function lockReceiptRate(CustomerReceipt $receipt): string
    {
        $stored = $receipt->fx_rate !== null;

        $rate = $stored
            ? (string) $receipt->fx_rate
            : $this->exchangeRates->rateFor(
                $receipt->company,
                (string) $receipt->currency_code,
                CarbonImmutable::parse($receipt->receipt_date),
            );

        $home = Currency::toHomeCents((int) $receipt->amount_cents, $rate);

        if (! $stored) {
            $receipt->forceFill(['fx_rate' => $rate, 'home_amount_cents' => $home])->save();
        } elseif ($receipt->home_amount_cents !== $home) {
            $receipt->forceFill(['home_amount_cents' => $home])->save();
        }

        return $rate;
    }

    protected function exchangeGainLossAccountId(CustomerReceipt $receipt): int
    {
        $accountId = $receipt->company->exchange_gain_loss_account_id;

        if ($accountId === null) {
            throw new RuntimeException(__('Organization :company has no Exchange Gain/Loss account; enable a foreign currency first.', ['company' => $receipt->company_id]));
        }

        return (int) $accountId;
    }
}
