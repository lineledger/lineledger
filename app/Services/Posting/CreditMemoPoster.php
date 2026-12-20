<?php

namespace App\Services\Posting;

use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\ChequeStatus;
use App\Enums\CreditMemoStatus;
use App\Enums\ReceiptStatus;
use App\Exceptions\Posting\AlreadyPostedException;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\UnbalancedJournalException;
use App\Models\Account;
use App\Models\CreditMemo;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\SalesReceipt;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Audit\AuditMute;
use App\Services\Currency\ExchangeRateService;
use App\Services\Reconciliation\BankReconciliationLockGuard;
use App\Services\Tax\TaxPeriodLockGuard;
use App\Support\Currency;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Posts a customer credit memo to the GL — the mirror of an invoice.
 *   DR  Income (per-account, grouped)        line_subtotal
 *   DR  Tax Payable (per-agency, grouped)    line_tax
 *   CR    Accounts Receivable                total
 *
 * A grouped leg that nets negative (a negative-quantity line that re-charges
 * the customer inside the credit) posts as a CREDIT to its account instead.
 */
class CreditMemoPoster
{
    use Concerns\PlugsForeignRounding;
    use Concerns\SplitsLineTax;

    public function __construct(
        protected JournalPoster $journalPoster,
        protected EntryNumberGenerator $entryNumbers,
        protected AccountingAuditRecorder $auditRecorder,
        protected TaxPeriodLockGuard $taxLockGuard,
        protected ControlAccountResolver $controlAccounts,
        protected ExchangeRateService $exchangeRates,
        protected InvoiceReconciler $invoiceReconciler,
        protected BankReconciliationLockGuard $reconciliationLockGuard,
        protected SalesReceiptRefunds $salesReceiptRefunds,
        protected ReceiptRowLocks $locks,
    ) {}

    public function post(CreditMemo $memo): JournalEntry
    {
        return $this->locks->transaction($memo, fn () => AuditMute::silence(function () use ($memo) {
            $memo->loadMissing('lines.taxCode.agency', 'lines.secondaryTaxCode.agency', 'company');

            if ($memo->journal_entry_id) {
                throw AlreadyPostedException::for((int) $memo->journal_entry_id);
            }

            if ($memo->company->isLockedFor(CarbonImmutable::parse($memo->credit_memo_date))) {
                throw PeriodLockedException::for(
                    CarbonImmutable::parse($memo->credit_memo_date),
                    CarbonImmutable::parse($memo->company->lock_date),
                );
            }

            $this->taxLockGuard->ensureNotFiled(
                (int) $memo->company_id,
                TaxPeriodLockGuard::codesOn($memo->lines),
                CarbonImmutable::parse($memo->credit_memo_date),
            );

            $memo->recalculateTotals();

            if ($memo->lines->isEmpty() || $memo->total_cents <= 0) {
                throw PostingValidationException::zeroTotal('Credit memo has no lines or zero total; cannot post.');
            }

            $entry = JournalEntry::create([
                'entry_no' => $this->entryNumbers->next($memo->company),
                'entry_date' => $memo->credit_memo_date,
                'memo' => 'Credit memo '.$memo->credit_memo_no.' — '.$memo->contact->display_name,
                'source_type' => CreditMemo::class,
                'source_id' => $memo->id,
            ]);

            $this->writeRevenueAndArLines($memo, $entry, 0);

            $entry->refresh();
            $this->journalPoster->post($entry);

            $memo->forceFill([
                'status' => CreditMemoStatus::Posted,
                'posted_at' => now(),
                'posted_by_user_id' => Auth::id(),
                'journal_entry_id' => $entry->id,
            ])->save();

            $memo->contact->recomputeArBalance();

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $memo->company_id,
                AuditAction::CreditMemoPosted,
                $memo,
                [
                    'credit_memo_no' => $memo->credit_memo_no,
                    'credit_memo_date' => optional($memo->credit_memo_date)->toDateString(),
                    'total_cents' => (int) $memo->total_cents,
                    'subtotal_cents' => (int) $memo->subtotal_cents,
                    'tax_cents' => (int) $memo->tax_cents,
                    'contact_id' => (int) $memo->contact_id,
                    'journal_entry_id' => (int) $entry->id,
                    'journal' => AccountingAuditRecorder::snapshotJournalEntry($entry),
                ],
                $entry,
            );

            return $entry;
        }));
    }

    /**
     * Re-post a posted credit memo in place after the user edits it. Works from
     * its locked row, so a void that got there first is seen.
     */
    public function repost(CreditMemo $memo): JournalEntry
    {
        return $this->locks->transaction($memo, fn () => AuditMute::silence(function () use ($memo) {
            $memo->loadMissing('lines.taxCode.agency', 'lines.secondaryTaxCode.agency', 'company', 'journalEntry.lines', 'contact');

            if (! $memo->journal_entry_id) {
                throw new RuntimeException('Credit memo has not been posted yet — call post() instead.');
            }

            if ($memo->status === CreditMemoStatus::Void) {
                throw new RuntimeException('Cannot repost a voided credit memo.');
            }

            $entry = $memo->journalEntry;
            $journalBefore = AccountingAuditRecorder::snapshotJournalEntry($entry);
            $lockDate = $memo->company->lock_date;

            $originalEntryDate = CarbonImmutable::parse($entry->entry_date);
            $newEntryDate = CarbonImmutable::parse($memo->credit_memo_date);

            if ($memo->company->isLockedFor($originalEntryDate)) {
                throw PeriodLockedException::for($originalEntryDate, CarbonImmutable::parse($lockDate));
            }

            if ($memo->company->isLockedFor($newEntryDate)) {
                throw PeriodLockedException::for($newEntryDate, CarbonImmutable::parse($lockDate));
            }

            // The tax as it was before the edit, then as it is now.
            $this->journalPoster->ensureTaxNotFiled($entry, $memo->replacedTaxCodeIds());

            $taxCodeIds = TaxPeriodLockGuard::codesOn($memo->lines)->all();

            $this->taxLockGuard->ensureNotFiled((int) $memo->company_id, $taxCodeIds, $originalEntryDate);
            $this->taxLockGuard->ensureNotFiled((int) $memo->company_id, $taxCodeIds, $newEntryDate);

            $memo->recalculateTotals();

            if ($memo->lines->isEmpty() || $memo->total_cents <= 0) {
                throw PostingValidationException::zeroTotal('Credit memo has no lines or zero total; cannot repost.');
            }

            $this->ensureTotalCoversRefunds($memo);
            $this->salesReceiptRefunds->ensureWithinReceipt($memo);

            // The rebuild deletes and rewrites every line, so refuse it if a
            // completed reconciliation has claimed one of them.
            $this->reconciliationLockGuard->ensureLinesNotReconciled((int) $memo->company_id, $entry->lines);

            $oldAccountIds = $entry->lines->pluck('account_id')->all();

            $entry->forceFill([
                'entry_date' => $memo->credit_memo_date,
                'memo' => 'Credit memo '.$memo->credit_memo_no.' — '.$memo->contact->display_name,
            ])->save();

            $entry->lines()->delete();

            $this->writeRevenueAndArLines($memo, $entry, 0);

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

            $memo->contact->recomputeArBalance();

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $memo->company_id,
                AuditAction::CreditMemoReposted,
                $memo,
                [
                    'credit_memo_no' => $memo->credit_memo_no,
                    'total_cents' => (int) $memo->total_cents,
                    'journal_before' => $journalBefore,
                    'journal_after' => AccountingAuditRecorder::snapshotJournalEntry($entry),
                ],
                $entry,
            );

            return $entry;
        }));
    }

    /**
     * Refuse a credit memo total below what has already been refunded from it.
     * The refund would pay out more credit than the memo grants, leaving the
     * customer's AR in debit with nothing on the documents to explain it. Used
     * by SaveCreditMemo before anything is written, and by repost() for callers
     * that skip the Action.
     */
    public function ensureTotalCoversRefunds(CreditMemo $memo): void
    {
        $refunded = $memo->refundedCents();

        if ((int) $memo->total_cents < $refunded) {
            throw new PostingValidationException(__(
                ':amount of this credit memo has already been refunded, so its total can\'t go below that. Remove the refund first if the credit needs to be smaller.',
                ['amount' => Money::fromCents($refunded)->toDecimalString()],
            ));
        }
    }

    /**
     * Void: write reversing JE, mark credit memo voided. Begins by locking the
     * sales receipt it refunds, if any, then its own row, which a new refund of
     * it locks too; the sale's void takes them in the same order.
     */
    public function void(CreditMemo $memo, ?CarbonImmutable $voidDate = null): void
    {
        $this->locks->transaction($memo, fn () => AuditMute::silence(function () use ($memo, $voidDate) {
            $memo->loadMissing('journalEntry');

            if (! $memo->journal_entry_id) {
                throw new RuntimeException('Credit memo is not posted.');
            }

            if ($memo->status === CreditMemoStatus::Void) {
                throw new RuntimeException('Credit memo is already voided.');
            }

            // A refund pays out the credit this memo created. Voiding the memo
            // alone would leave that refund posted against a credit that no
            // longer exists, so the refunds have to come off first. Draft refund
            // cheques count too: posting one later would hit the same problem.
            $hasRefunds = $memo->refundCheques()->where('status', '!=', ChequeStatus::Void->value)->exists()
                || $memo->refundReceipts()->where('status', '!=', ReceiptStatus::Void->value)->exists();

            if ($hasRefunds) {
                throw new PostingValidationException(__('This credit memo has been refunded. Remove its refunds first, then void the credit memo.'));
            }

            $this->journalPoster->void($memo->journalEntry, $voidDate, "Void of credit memo {$memo->credit_memo_no}");

            $memo->forceFill([
                'status' => CreditMemoStatus::Void,
                'voided_at' => now(),
                'voided_by_user_id' => Auth::id(),
            ])->save();

            // Voiding restores the customer's GL AR. If this credit had been applied to
            // an invoice via "Close settled balance", release that reconciliation so the
            // invoice re-opens instead of showing a stale, lower balance.
            if ($memo->contact_id !== null) {
                $this->invoiceReconciler->releaseExcessReconciliation($memo->company, (int) $memo->contact_id);
            }

            $memo->contact->recomputeArBalance();

            $this->auditRecorder->record(
                (int) $memo->company_id,
                AuditAction::CreditMemoVoided,
                $memo,
                [
                    'credit_memo_no' => $memo->credit_memo_no,
                    'voided_at' => optional($memo->voided_at)->format('Y-m-d H:i:s.u'),
                    'journal_entry_id' => (int) $memo->journal_entry_id,
                ],
                $memo->journalEntry,
            );
        }));
    }

    /**
     * Write the revenue + tax debits and the AR credit (the mirror of an invoice),
     * converting to home cents for a foreign credit memo and carrying the foreign
     * amount as a memo. Rounding between the converted legs and the converted total
     * is plugged onto the largest leg so the entry balances in home cents. A leg
     * that nets negative is written as a credit, so the signed legs still sum to
     * the AR credit.
     */
    protected function writeRevenueAndArLines(CreditMemo $memo, JournalEntry $entry, int $order): int
    {
        $isForeign = $memo->isForeignCurrency();
        $currency = $isForeign ? mb_strtoupper((string) $memo->currency_code) : null;
        $rate = $isForeign ? $this->lockRate($memo) : '1';

        $ar = $this->controlAccounts->resolve($memo->company, AccountSubtype::AccountsReceivable, $memo->currency_code);

        $totalForeign = (int) $memo->total_cents;
        $arHome = Currency::toHomeCents($totalForeign, $rate);

        /** @var list<array{account_id: int, class_id: ?int, location_id: ?int, fund_id: ?int, foreign: int, home: int, memo: ?string}> $legs */
        $legs = [];

        foreach ($this->incomeByAccount($memo) as $income) {
            $legs[] = ['account_id' => $income['account_id'], 'class_id' => $income['class_id'], 'location_id' => $income['location_id'], 'fund_id' => $income['fund_id'], 'foreign' => $income['cents'], 'home' => Currency::toHomeCents($income['cents'], $rate), 'memo' => null];
        }

        foreach ($this->taxByAgencyPayableAccount($memo) as $payableAccountId => $foreignCents) {
            if ($foreignCents === 0) {
                continue;
            }

            // Tax payable is a system/aggregate leg — never dimension-tagged.
            $legs[] = ['account_id' => $payableAccountId, 'class_id' => null, 'location_id' => null, 'fund_id' => null, 'foreign' => $foreignCents, 'home' => Currency::toHomeCents($foreignCents, $rate), 'memo' => 'Sales tax reversal'];
        }

        $this->applyRoundingPlug($legs, $arHome);

        foreach ($legs as $leg) {
            // A leg that nets negative (a negative-quantity line re-charging the
            // customer, or a negative price) is a CREDIT to that account, never
            // a negative debit — the mirror of InvoicePoster's negative legs.
            $isCredit = $leg['home'] < 0;

            $entry->lines()->create([
                'account_id' => $leg['account_id'],
                'debit_cents' => $isCredit ? 0 : $leg['home'],
                'credit_cents' => $isCredit ? -$leg['home'] : 0,
                'memo' => $leg['memo'],
                'line_order' => $order++,
                'class_id' => $leg['class_id'],
                'location_id' => $leg['location_id'],
                'fund_id' => $leg['fund_id'],
                ...($isCredit
                    ? Currency::lineMemo($currency, $rate, 0, -$leg['foreign'])
                    : Currency::lineMemo($currency, $rate, $leg['foreign'], 0)),
            ]);
        }

        $entry->lines()->create([
            'account_id' => $ar->id,
            'debit_cents' => 0,
            'credit_cents' => $arHome,
            'memo' => 'AR — '.$memo->contact->display_name,
            'contact_id' => $memo->contact_id,
            'line_order' => $order++,
            ...Currency::lineMemo($currency, $rate, 0, $totalForeign),
        ]);

        if ($isForeign) {
            $memo->forceFill(['fx_rate' => $rate, 'home_total_cents' => $arHome])->save();
        }

        return $order;
    }

    /**
     * Lock the credit memo's exchange rate (reused on repost), persisting it.
     */
    protected function lockRate(CreditMemo $memo): string
    {
        if ($memo->fx_rate !== null) {
            return (string) $memo->fx_rate;
        }

        $rate = $this->exchangeRates->rateFor(
            $memo->company,
            (string) $memo->currency_code,
            CarbonImmutable::parse($memo->credit_memo_date),
        );

        $memo->forceFill(['fx_rate' => $rate])->save();

        return $rate;
    }

    /**
     * Revenue grouped by the composite (account, class, location, fund); collapses to the
     * account when no dimensions are set, preserving pre-dimension grouping.
     *
     * The refund of a sales receipt only takes out of a fund what the sale put in:
     * a receipt posted before 1.6.0 has the fund on its lines and not in its entry.
     *
     * @return list<array{account_id: int, class_id: ?int, location_id: ?int, fund_id: ?int, cents: int}>
     */
    protected function incomeByAccount(CreditMemo $memo): array
    {
        $grouped = [];
        $fundsOfSale = $this->fundsInEntryOfSale($memo);

        foreach ($memo->lines as $line) {
            // Subtotal and Payment lines carry no income of their own.
            if (! $line->line_type->postsIncome()) {
                continue;
            }

            $fundId = $fundsOfSale === null || in_array((int) $line->fund_id, $fundsOfSale, true) ? $line->fund_id : null;
            $key = $line->account_id.':'.($line->class_id ?? '').':'.($line->location_id ?? '').':'.($fundId ?? '');
            $grouped[$key] ??= [
                'account_id' => (int) $line->account_id,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
                'fund_id' => $fundId,
                'cents' => 0,
            ];
            $grouped[$key]['cents'] += (int) $line->line_subtotal_cents;
        }

        return array_values($grouped);
    }

    /**
     * The funds the entry of the sales receipt this credit memo refunds posts to;
     * null when the credit memo isn't such a refund.
     *
     * @return list<int>|null
     */
    private function fundsInEntryOfSale(CreditMemo $memo): ?array
    {
        if ($memo->sales_receipt_id === null) {
            return null;
        }

        return JournalLine::query()
            ->whereNotNull('fund_id')
            ->where('journal_entry_id', SalesReceipt::query()->withoutGlobalScopes()
                ->where('company_id', $memo->company_id)
                ->whereKey($memo->sales_receipt_id)
                ->value('journal_entry_id'))
            ->distinct()
            ->pluck('fund_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * @return array<int, int>
     */
    protected function taxByAgencyPayableAccount(CreditMemo $memo): array
    {
        $grouped = [];

        foreach ($memo->lines as $line) {
            $this->addTaxesByPayable($grouped, [
                [$line->taxCode, (int) $line->line_tax_cents],
                [$line->secondaryTaxCode, (int) $line->secondary_tax_cents],
            ]);
        }

        return $grouped;
    }
}
