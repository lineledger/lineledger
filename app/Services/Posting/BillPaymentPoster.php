<?php

namespace App\Services\Posting;

use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\BillPaymentStatus;
use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Exceptions\Posting\AlreadyPostedException;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\UnbalancedJournalException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\BillPaymentApplication;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Scopes\CompanyScope;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Audit\AuditMute;
use App\Services\Currency\ExchangeRateService;
use App\Services\Reconciliation\BankReconciliationLockGuard;
use App\Support\Banking\BankLineMemo;
use App\Support\Currency;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Posts a bill payment to the GL.
 *   DR  Accounts Payable / Reimbursements Payable    amount
 *   CR    Bank account (paid_from_account_id)         amount
 * Applications update bill.amount_paid_cents and status (posted → partial → paid).
 */
class BillPaymentPoster
{
    public function __construct(
        protected JournalPoster $journalPoster,
        protected EntryNumberGenerator $entryNumbers,
        protected AccountingAuditRecorder $auditRecorder,
        protected ControlAccountResolver $controlAccounts,
        protected ExchangeRateService $exchangeRates,
        protected BankReconciliationLockGuard $reconciliationLockGuard,
        protected DocumentCurrencyGuard $currencies,
    ) {}

    public function post(BillPayment $payment): JournalEntry
    {
        return DB::transaction(fn () => AuditMute::silence(function () use ($payment) {
            $payment->loadMissing('applications.bill', 'contact', 'company');

            if ($payment->journal_entry_id) {
                throw AlreadyPostedException::for((int) $payment->journal_entry_id);
            }

            if ($payment->company->isLockedFor(CarbonImmutable::parse($payment->payment_date))) {
                throw PeriodLockedException::for(
                    CarbonImmutable::parse($payment->payment_date),
                    CarbonImmutable::parse($payment->company->lock_date),
                );
            }

            if ((int) $payment->amount_cents <= 0) {
                throw new RuntimeException(__('Payment amount must be positive.'));
            }

            $totalApplied = (int) $payment->applications->sum('amount_cents');

            if ($totalApplied > (int) $payment->amount_cents) {
                throw new RuntimeException(__('Applied amount exceeds payment total.'));
            }

            $this->ensureApplicationsPayable((int) $payment->company_id, (int) $payment->contact_id, $payment->getAttribute('currency_code'), $payment->getAttribute('payment_type'), $payment->applications, $payment);

            $control = $this->controlAccount($payment);

            $entry = JournalEntry::create([
                'entry_no' => $this->entryNumbers->next($payment->company),
                'entry_date' => $payment->payment_date,
                'memo' => 'Payment '.$payment->payment_no.' — '.$payment->contact->display_name,
                'source_type' => BillPayment::class,
                'source_id' => $payment->id,
            ]);

            $this->buildPaymentLines($entry, $payment, $control);

            $entry->refresh();
            $this->journalPoster->post($entry);

            $payment->forceFill([
                'status' => BillPaymentStatus::Posted,
                'posted_at' => now(),
                'posted_by_user_id' => Auth::id(),
                'journal_entry_id' => $entry->id,
            ])->save();

            $this->applyToBills($payment);

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $payment->company_id,
                AuditAction::BillPaymentPosted,
                $payment,
                [
                    'payment_no' => $payment->payment_no,
                    'payment_date' => optional($payment->payment_date)->toDateString(),
                    'amount_cents' => (int) $payment->amount_cents,
                    'contact_id' => (int) $payment->contact_id,
                    'paid_from_account_id' => (int) $payment->paid_from_account_id,
                    'journal_entry_id' => (int) $entry->id,
                    'journal' => AccountingAuditRecorder::snapshotJournalEntry($entry),
                ],
                $entry,
            );

            return $entry;
        }));
    }

    /**
     * Re-post a posted bill payment in place after the user edits it.
     * GL is updated atomically; bill amount_paid/status is recomputed from
     * all live applications across receipts so it stays in sync no matter
     * what changes in this payment's applications.
     */
    public function repost(BillPayment $payment): JournalEntry
    {
        return DB::transaction(fn () => AuditMute::silence(function () use ($payment) {
            $payment->loadMissing('applications.bill', 'contact', 'company', 'journalEntry.lines');

            if (! $payment->journal_entry_id) {
                throw new RuntimeException(__('Payment has not been posted yet — call post() instead.'));
            }

            if ($payment->status === BillPaymentStatus::Void) {
                throw new RuntimeException(__('Cannot repost a voided payment.'));
            }

            $entry = $payment->journalEntry;
            $journalBefore = AccountingAuditRecorder::snapshotJournalEntry($entry);
            $lockDate = $payment->company->lock_date;

            $originalEntryDate = CarbonImmutable::parse($entry->entry_date);
            $newEntryDate = CarbonImmutable::parse($payment->payment_date);

            if ($payment->company->isLockedFor($originalEntryDate)) {
                throw PeriodLockedException::for($originalEntryDate, CarbonImmutable::parse($lockDate));
            }

            if ($payment->company->isLockedFor($newEntryDate)) {
                throw PeriodLockedException::for($newEntryDate, CarbonImmutable::parse($lockDate));
            }

            if ((int) $payment->amount_cents <= 0) {
                throw new RuntimeException(__('Payment amount must be positive.'));
            }

            $totalApplied = (int) $payment->applications->sum('amount_cents');

            if ($totalApplied > (int) $payment->amount_cents) {
                throw new RuntimeException(__('Applied amount exceeds payment total.'));
            }

            // Every bill whose paid amount this edit can change: the ones the
            // payment applies to now, plus the ones it applied to before
            // SaveBillPayment rewrote the rows (remembered on the instance).
            $touchedBillIds = array_values(array_unique(array_map('intval', array_merge(
                $payment->applications->pluck('bill_id')->all(),
                $payment->previousApplicationBillIds(),
            ))));

            // The rebuild deletes and rewrites every line, so refuse it if a
            // completed reconciliation has claimed one of them.
            $this->reconciliationLockGuard->ensureLinesNotReconciled((int) $payment->company_id, $entry->lines);

            $oldAccountIds = $entry->lines->pluck('account_id')->all();

            $control = $this->controlAccount($payment);

            $entry->forceFill([
                'entry_date' => $payment->payment_date,
                'memo' => 'Payment '.$payment->payment_no.' — '.$payment->contact->display_name,
            ])->save();

            $this->journalPoster->clearLines($entry);

            $this->buildPaymentLines($entry, $payment, $control);

            $entry->refresh();

            if (! $entry->isBalanced()) {
                throw UnbalancedJournalException::from(
                    $entry->totalDebitsCents(),
                    $entry->totalCreditsCents(),
                );
            }

            $this->journalPoster->ensureLineAccountsInCompany($entry);

            $newAccountIds = $entry->lines->pluck('account_id')->all();
            foreach (array_unique(array_merge($oldAccountIds, $newAccountIds)) as $id) {
                Account::withoutGlobalScopes()->find($id)?->recomputeBalance();
            }

            // Recompute each touched bill's amount_paid from the canonical
            // ledger of live applications across ALL posted payments.
            foreach ($touchedBillIds as $billId) {
                $bill = Bill::withoutGlobalScopes()->find($billId);
                if (! $bill) {
                    continue;
                }
                $this->recomputeBillPaidFromAllPayments($bill);
            }

            // Safety net for anything the explicit list missed.
            $this->recomputeDriftedBillsForContacts((int) $payment->company_id, [(int) $payment->contact_id, $payment->previousContactId()]);

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $payment->company_id,
                AuditAction::BillPaymentReposted,
                $payment,
                [
                    'payment_no' => $payment->payment_no,
                    'amount_cents' => (int) $payment->amount_cents,
                    'journal_before' => $journalBefore,
                    'journal_after' => AccountingAuditRecorder::snapshotJournalEntry($entry),
                ],
                $entry,
            );

            return $entry;
        }));
    }

    /**
     * Refuse applications this payment can't make. Each must name a posted bill
     * of the payment's own organization and payee, never another
     * organization's or another payee's, of the kind the payment pays (a vendor
     * bill, or an employee's reimbursement), for a positive amount no larger
     * than the bill still has open for this payment ({@see openBalancesFor()});
     * a bill named twice is held to the two amounts together. Nor can it be in
     * another currency than the payment ({@see DocumentCurrencyGuard}), except for
     * what this payment already pays of one since an earlier release. Used by
     * SaveBillPayment before anything is written, and by post() for a draft
     * saved earlier, whose bill may have been paid since.
     *
     * @param  ?string  $currencyCode  the payment's; null for the home currency
     * @param  iterable<array<string, mixed>|BillPaymentApplication>  $applications
     *
     * @throws PostingValidationException
     */
    public function ensureApplicationsPayable(int $companyId, int $contactId, ?string $currencyCode, BillType $type, iterable $applications, ?BillPayment $payment = null): void
    {
        $amounts = [];

        foreach ($applications as $application) {
            $cents = (int) ($application['amount_cents'] ?? 0);

            if ($cents <= 0) {
                throw new PostingValidationException(__('Apply a positive amount to each bill.'));
            }

            $billId = (int) ($application['bill_id'] ?? 0);
            $amounts[$billId] = ($amounts[$billId] ?? 0) + $cents;
        }

        if ($amounts === []) {
            return;
        }

        // Row locks first: a payment posting against one of these bills at the
        // same moment waits for this one, and the paid amounts read below are
        // the latest committed ones.
        $bills = Bill::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $companyId)
            ->whereKey(array_keys($amounts))
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $open = $this->openBalancesFor($bills, $payment);

        foreach ($amounts as $billId => $cents) {
            $bill = $bills->get($billId);

            if (! $bill instanceof Bill) {
                throw new PostingValidationException(__('That bill could not be found.'));
            }

            $no = ['no' => $bill->bill_no];

            if ((int) $bill->contact_id !== $contactId) {
                throw new PostingValidationException(__('Bill :no belongs to a different payee.', $no));
            }

            if ($bill->getAttribute('bill_type') !== $type) {
                throw new PostingValidationException(__('Bill :no can\'t be paid by this type of payment.', $no));
            }

            if (! in_array($bill->getAttribute('status'), [BillStatus::Posted, BillStatus::Partial, BillStatus::Paid], true)) {
                throw new PostingValidationException(__('Bill :no is not open for payment.', $no));
            }

            $otherCurrency = $this->currencies->refusal($bill->company, $bill, $currencyCode);

            if ($otherCurrency !== null) {
                $already = $payment?->exists ? $this->liveAppliedCentsByBill([$billId], (int) $payment->id)[$billId] ?? 0 : 0;

                if ($cents > $already) {
                    throw new PostingValidationException($otherCurrency);
                }
            }

            $available = $open[$billId] ?? 0;

            if ($available <= 0) {
                throw new PostingValidationException(__('Bill :no has nothing left to pay.', $no));
            }

            if ($cents > $available) {
                throw new PostingValidationException(__("Cannot apply more than bill :no's open balance of :amount.", [
                    ...$no,
                    'amount' => Money::fromCents($available)->toDecimalString(),
                ]));
            }
        }
    }

    /**
     * What each bill still has open for $payment to apply, keyed by bill id:
     * its total, less any balance reconciled away, less what OTHER posted
     * payments already pay — the larger of the ledger's figure and the cached
     * paid amount's, as {@see ReceiptPoster::openBalancesFor()} explains. The
     * payment's own live application counts as open: it is what an edit may
     * re-apply.
     *
     * @param  iterable<Bill>  $bills
     * @return array<int, int>
     */
    public function openBalancesFor(iterable $bills, ?BillPayment $payment = null): array
    {
        $bills = collect($bills)->keyBy('id');
        $ids = $bills->keys()->map(fn ($id) => (int) $id)->all();

        $live = $this->liveAppliedCentsByBill($ids);
        $own = $payment?->exists ? $this->liveAppliedCentsByBill($ids, (int) $payment->id) : [];

        $open = [];

        foreach ($bills as $id => $bill) {
            $ownCents = $own[$id] ?? 0;
            $paidByOthers = max(($live[$id] ?? 0) - $ownCents, (int) $bill->amount_paid_cents - $ownCents);

            $open[(int) $id] = max(0, (int) $bill->total_cents - (int) $bill->reconciled_cents - $paidByOthers);
        }

        return $open;
    }

    /**
     * Live applications per bill, uncapped, in one grouped query — or only
     * those of one payment. Keyed by bill id; a bill with none is absent.
     *
     * @param  list<int>  $billIds
     * @return array<int, int>
     */
    public function liveAppliedCentsByBill(array $billIds, ?int $paymentId = null): array
    {
        if ($billIds === []) {
            return [];
        }

        return $this->liveApplications()
            ->whereIn('a.bill_id', $billIds)
            ->when($paymentId !== null, fn (Builder $query) => $query->where('a.bill_payment_id', $paymentId))
            ->groupBy('a.bill_id')
            ->selectRaw('a.bill_id, SUM(a.amount_cents) as applied_cents')
            ->pluck('applied_cents', 'bill_id')
            ->map(fn ($cents) => (int) $cents)
            ->all();
    }

    /**
     * Public so integrity:check --fix can repair a drifted cache.
     */
    public function recomputeBillPaidFromAllPayments(Bill $bill): void
    {
        // A voided bill stays void, and a draft a draft, whatever happens to the
        // payments once applied to it.
        if (in_array($bill->getAttribute('status'), [BillStatus::Draft, BillStatus::Void], true)) {
            return;
        }

        $bill->forceFill([
            'amount_paid_cents' => $this->expectedPaidCents($bill),
        ])->save();

        $this->refreshBillStatus($bill);
    }

    /**
     * What amount_paid_cents SHOULD be: live applications from posted
     * payments, capped at the total. A plain query so it reads the same
     * regardless of the bound company.
     */
    public function expectedPaidCents(Bill $bill): int
    {
        $paid = (int) $this->liveApplications()
            ->where('a.bill_id', $bill->id)
            ->sum('a.amount_cents');

        return min($paid, (int) $bill->total_cents);
    }

    /**
     * The numbers of the payments those applications come from.
     *
     * @return list<string>
     */
    public function paymentNumbers(Bill $bill): array
    {
        return $this->liveApplications()
            ->where('a.bill_id', $bill->id)
            ->orderBy('p.id')
            ->pluck('p.payment_no')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Bill-payment applications that count against a bill: those of posted,
     * non-deleted payments. The one definition every paid-amount figure uses.
     */
    private function liveApplications(): Builder
    {
        return DB::table('bill_payment_applications as a')
            ->join('bill_payments as p', 'p.id', '=', 'a.bill_payment_id')
            ->where('p.status', BillPaymentStatus::Posted->value)
            ->whereNull('p.deleted_at');
    }

    /**
     * Refuse a bill total below what its payments already apply, as
     * {@see ReceiptPoster::ensureTotalCoversApplications()} does for an invoice:
     * by SaveBill before anything is written, and by BillPoster::repost() for
     * callers that skip the Action. A bill an older version let below its
     * payments can still be edited, as long as it goes no lower than it is
     * posted at.
     */
    public function ensureTotalCoversApplications(Bill $bill): void
    {
        $total = (int) $bill->total_cents;
        $applied = (int) $this->liveApplications()->where('a.bill_id', $bill->id)->sum('a.amount_cents');

        // A total of zero or less with nothing applied is not about payments:
        // BillPoster::repost() says what is wrong with it.
        if ($applied <= 0 || $total >= $applied) {
            return;
        }

        $posted = $this->postedTotalCents($bill);

        if ($posted > 0 && $total >= $posted) {
            return;
        }

        throw new PostingValidationException(__(
            'Payments have already applied :amount to this bill, so its total can\'t go below that. Reduce the amount applied on the payment first, or enter a vendor credit for the difference.',
            ['amount' => Money::fromCents($applied)->toDecimalString()],
        ));
    }

    /**
     * The total a bill's journal entry still carries, in the bill's currency: what
     * it credits to the account the bill is owed on. 0 when it has no such line.
     * The contact doesn't tell that line apart: an imported entry has the vendor
     * on every line.
     */
    private function postedTotalCents(Bill $bill): int
    {
        return (int) JournalLine::query()
            ->where('journal_entry_id', $bill->journal_entry_id)
            ->whereHas('account', fn ($account) => $bill->getAttribute('bill_type') === BillType::Reimbursement
                ? $account->employeeReimbursementsPayable()
                : $account->where('subtype', AccountSubtype::AccountsPayable->value))
            ->sum($bill->isForeignCurrency() ? 'foreign_credit_cents' : 'credit_cents');
    }

    /**
     * Recompute every posted/partial/paid bill of the given vendors whose
     * cached paid amount disagrees with its live applications. One grouped
     * query finds the drift; only the drifted rows are touched. Returns how many.
     *
     * @param  array<int, int|null>  $contactIds
     */
    public function recomputeDriftedBillsForContacts(int $companyId, array $contactIds): int
    {
        $contactIds = array_values(array_unique(array_filter(array_map('intval', $contactIds))));
        if ($contactIds === []) {
            return 0;
        }

        $fixed = 0;
        foreach ($this->driftedBillRows($companyId, $contactIds) as $row) {
            $bill = Bill::withoutGlobalScopes()->find((int) $row->id);
            if ($bill) {
                $this->recomputeBillPaidFromAllPayments($bill);
                $fixed++;
            }
        }

        return $fixed;
    }

    /**
     * Posted/partial/paid bills whose cached amount_paid_cents differs from what
     * their live applications (posted, non-deleted payments) say, capped at the
     * total. Rows carry id, bill_no, total_cents, amount_paid_cents, live_cents.
     *
     * @param  list<int>|null  $contactIds  null = every vendor in the company
     * @return Collection<int, \stdClass>
     */
    public function driftedBillRows(int $companyId, ?array $contactIds = null): Collection
    {
        return $this->billPaidCacheQuery($companyId, $contactIds)
            ->whereRaw('b.amount_paid_cents <> CASE WHEN COALESCE(x.live_cents, 0) > b.total_cents THEN b.total_cents ELSE COALESCE(x.live_cents, 0) END')
            ->get();
    }

    /**
     * Bills whose live applications exceed their total. Reported, never "fixed".
     *
     * @return Collection<int, \stdClass>
     */
    public function overAppliedBillRows(int $companyId): Collection
    {
        return $this->billPaidCacheQuery($companyId)
            ->whereRaw('COALESCE(x.live_cents, 0) > b.total_cents')
            ->get();
    }

    /**
     * @param  list<int>|null  $contactIds
     */
    private function billPaidCacheQuery(int $companyId, ?array $contactIds = null): Builder
    {
        $live = $this->liveApplications()
            ->groupBy('a.bill_id')
            ->selectRaw('a.bill_id, SUM(a.amount_cents) as live_cents');

        $query = DB::table('bills as b')
            ->leftJoinSub($live, 'x', 'x.bill_id', '=', 'b.id')
            ->where('b.company_id', $companyId)
            ->whereNull('b.deleted_at')
            ->whereIn('b.status', [BillStatus::Posted->value, BillStatus::Partial->value, BillStatus::Paid->value])
            ->orderBy('b.id')
            ->select(['b.id', 'b.bill_no', 'b.total_cents', 'b.amount_paid_cents'])
            ->selectRaw('COALESCE(x.live_cents, 0) as live_cents');

        if ($contactIds !== null) {
            $query->whereIn('b.contact_id', $contactIds);
        }

        return $query;
    }

    public function void(BillPayment $payment, ?CarbonImmutable $voidDate = null): void
    {
        DB::transaction(fn () => AuditMute::silence(function () use ($payment, $voidDate) {
            $payment->loadMissing('journalEntry', 'applications.bill');

            if (! $payment->journal_entry_id) {
                throw new RuntimeException(__('Payment is not posted.'));
            }

            if ($payment->status === BillPaymentStatus::Void) {
                throw new RuntimeException(__('Payment is already voided.'));
            }

            $this->journalPoster->void($payment->journalEntry, $voidDate, "Void of payment {$payment->payment_no}");

            // Void first, then recompute each applied bill from the ledger of
            // live applications — the same canonical formula repost() and
            // integrity:check use.
            $payment->forceFill([
                'status' => BillPaymentStatus::Void,
                'voided_at' => now(),
                'voided_by_user_id' => Auth::id(),
            ])->save();

            foreach ($payment->applications as $app) {
                if ($app->bill) {
                    $this->recomputeBillPaidFromAllPayments($app->bill);
                }
            }

            $this->auditRecorder->record(
                (int) $payment->company_id,
                AuditAction::BillPaymentVoided,
                $payment,
                [
                    'payment_no' => $payment->payment_no,
                    'voided_at' => optional($payment->voided_at)->format('Y-m-d H:i:s.u'),
                    'journal_entry_id' => (int) $payment->journal_entry_id,
                ],
                $payment->journalEntry,
            );
        }));
    }

    /**
     * Build the payment's journal lines: debit the AP control, credit the bank.
     * For a foreign payment the AP is cleared at each bill's locked rate, the last
     * payment of a bill clearing what is left of it to the cent, while the
     * bank is credited the home value at the payment rate (with the foreign memo
     * when the bank is in the payment's currency); the home-cents residual is the
     * realized exchange gain/loss.
     */
    protected function buildPaymentLines(JournalEntry $entry, BillPayment $payment, Account $control): void
    {
        if (! $payment->isForeignCurrency()) {
            $entry->lines()->create([
                'account_id' => $control->id,
                'debit_cents' => $payment->amount_cents,
                'credit_cents' => 0,
                'memo' => $payment->payment_type->label().' — '.$payment->contact->display_name,
                'contact_id' => $payment->contact_id,
                'line_order' => 0,
            ]);

            $entry->lines()->create([
                'account_id' => $payment->paid_from_account_id,
                'debit_cents' => 0,
                'credit_cents' => $payment->amount_cents,
                'memo' => BankLineMemo::forSource($payment),
                'line_order' => 1,
            ]);

            return;
        }

        $amount = (int) $payment->amount_cents;
        $currency = mb_strtoupper((string) $payment->currency_code);
        $ratePay = $this->lockPaymentRate($payment);

        $bankHome = Currency::toHomeCents($amount, $ratePay);
        $order = 0;
        $apNetDebitHome = 0;
        $appliedForeign = 0;
        $settled = $this->settledByOthers($payment);

        foreach ($payment->applications as $application) {
            $foreign = (int) $application->amount_cents;
            $billRate = (string) ($application->bill?->fx_rate ?? $ratePay);
            $home = $settled->clear((int) $application->bill_id, $billRate, $foreign);
            $appliedForeign += $foreign;
            $apNetDebitHome += $home;

            $application->forceFill(['home_amount_cents' => $home])->save();

            $entry->lines()->create([
                'account_id' => $control->id,
                'debit_cents' => max($home, 0),
                'credit_cents' => max(-$home, 0),
                'memo' => $payment->payment_type->label().' — '.$payment->contact->display_name,
                'contact_id' => $payment->contact_id,
                'line_order' => $order++,
                ...Currency::lineMemo($currency, $billRate, $foreign, 0),
            ]);
        }

        $remainderForeign = $amount - $appliedForeign;

        if ($remainderForeign !== 0) {
            $home = Currency::toHomeCents($remainderForeign, $ratePay);
            $apNetDebitHome += $home;

            $entry->lines()->create([
                'account_id' => $control->id,
                'debit_cents' => max($home, 0),
                'credit_cents' => max(-$home, 0),
                'memo' => $payment->payment_type->label().' — '.$payment->contact->display_name,
                'contact_id' => $payment->contact_id,
                'line_order' => $order++,
                ...Currency::lineMemo($currency, $ratePay, max($remainderForeign, 0), max(-$remainderForeign, 0)),
            ]);
        }

        // Paid from an account in the payment's own currency (a USD bill from USD
        // chequing), the bank leg carries the foreign amount too, so that
        // account's foreign balance drops by what left it. From a home account
        // it is a plain home-cents leg.
        $paidFromCurrency = Account::withoutGlobalScopes()->whereKey($payment->paid_from_account_id)->value('currency_code');
        $bankMemo = $paidFromCurrency !== null && mb_strtoupper((string) $paidFromCurrency) === $currency
            ? Currency::lineMemo($currency, $ratePay, 0, $amount)
            : [];

        $entry->lines()->create([
            'account_id' => $payment->paid_from_account_id,
            'debit_cents' => 0,
            'credit_cents' => $bankHome,
            'memo' => BankLineMemo::forSource($payment),
            'line_order' => $order++,
            ...$bankMemo,
        ]);

        // Realized FX residual balances the entry in home cents.
        $residual = $bankHome - $apNetDebitHome;

        if ($residual !== 0) {
            $entry->lines()->create([
                'account_id' => $this->exchangeGainLossAccountId($payment),
                'debit_cents' => max($residual, 0),
                'credit_cents' => max(-$residual, 0),
                'memo' => 'Realized exchange '.($residual > 0 ? 'loss' : 'gain'),
                'line_order' => $order++,
            ]);
        }
    }

    /**
     * What the other posted payments have cleared on the bills this one pays.
     */
    private function settledByOthers(BillPayment $payment): SettledHomeCents
    {
        return new SettledHomeCents($this->liveApplications()
            ->whereIn('a.bill_id', $payment->applications->pluck('bill_id')->all())
            ->where('a.bill_payment_id', '!=', $payment->id)
            ->get(['a.bill_id as document_id', 'a.amount_cents', 'a.home_amount_cents']));
    }

    /**
     * The payment's exchange rate, with its home value kept beside it. A rate
     * already on the payment wins: the one the user typed, or the one locked
     * at an earlier post, so a repost converts at the same rate until someone
     * changes it. Otherwise the rate on file for the payment date is locked
     * now. Either way home_amount_cents is brought back to the amount at that
     * rate, which an edit to the amount alone would otherwise leave stale.
     */
    protected function lockPaymentRate(BillPayment $payment): string
    {
        $stored = $payment->fx_rate !== null;

        $rate = $stored
            ? (string) $payment->fx_rate
            : $this->exchangeRates->rateFor(
                $payment->company,
                (string) $payment->currency_code,
                CarbonImmutable::parse($payment->payment_date),
            );

        $home = Currency::toHomeCents((int) $payment->amount_cents, $rate);

        if (! $stored) {
            $payment->forceFill(['fx_rate' => $rate, 'home_amount_cents' => $home])->save();
        } elseif ($payment->home_amount_cents !== $home) {
            $payment->forceFill(['home_amount_cents' => $home])->save();
        }

        return $rate;
    }

    protected function exchangeGainLossAccountId(BillPayment $payment): int
    {
        $accountId = $payment->company->exchange_gain_loss_account_id;

        if ($accountId === null) {
            throw new RuntimeException(__('Organization :company has no Exchange Gain/Loss account; enable a foreign currency first.', ['company' => $payment->company_id]));
        }

        return (int) $accountId;
    }

    protected function applyToBills(BillPayment $payment): void
    {
        foreach ($payment->applications as $app) {
            // Re-fetch the bill under a row lock instead of incrementing the
            // in-memory relation. Two payments posting against the same bill
            // concurrently would otherwise read the same amount_paid_cents and
            // one write would clobber the other (lost update). lockForUpdate
            // serializes them so each adds to the latest committed value. (It is
            // a no-op on SQLite, which runs serially in tests anyway.)
            $bill = Bill::withoutGlobalScopes()
                ->where('company_id', $payment->company_id)
                ->whereKey($app->bill_id)
                ->lockForUpdate()
                ->first();

            if ($bill === null) {
                continue;
            }

            $newPaid = (int) $bill->amount_paid_cents + (int) $app->amount_cents;

            $bill->forceFill([
                'amount_paid_cents' => min($newPaid, (int) $bill->total_cents),
            ])->save();

            $this->refreshBillStatus($bill);
        }
    }

    protected function refreshBillStatus(Bill $bill): void
    {
        if ($bill->balanceCents() <= 0) {
            $bill->status = BillStatus::Paid;
        } elseif ($bill->settledCents() > 0) {
            $bill->status = BillStatus::Partial;
        } else {
            $bill->status = BillStatus::Posted;
        }

        $bill->save();
    }

    protected function controlAccount(BillPayment $payment): Account
    {
        if ($payment->payment_type === BillType::Vendor) {
            return $this->controlAccounts->resolve($payment->company, AccountSubtype::AccountsPayable, $payment->currency_code);
        }

        $account = Account::withoutGlobalScopes()
            ->where('company_id', $payment->company_id)
            ->employeeReimbursementsPayable()
            ->first();

        if (! $account) {
            throw new RuntimeException(__('Missing system control account for payment type [:type].', ['type' => $payment->payment_type->value]));
        }

        return $account;
    }
}
