<?php

namespace App\Services\Posting;

use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Exceptions\Posting\AlreadyPostedException;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\UnbalancedJournalException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillLine;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Audit\AuditMute;
use App\Services\Currency\ExchangeRateService;
use App\Services\Inventory\DocumentStock;
use App\Services\Inventory\HeldStock;
use App\Services\Inventory\MovementContext;
use App\Services\Inventory\StockReceipt;
use App\Services\Reconciliation\BankReconciliationLockGuard;
use App\Services\Tax\TaxPeriodLockGuard;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Posts a bill (vendor bill OR employee reimbursement) to the GL.
 *   DR  Expense (per-account, grouped)               line_subtotal
 *   DR  Tax Payable (per-agency, recoverable)        line_tax     (input tax credit)
 *   CR    Accounts Payable / Reimbursements Payable  total
 *
 * The control account on the credit side is chosen by bill_type:
 *   - vendor       → Accounts Payable (system account)
 *   - reimbursement → Employee Reimbursements Payable (system account)
 *
 * Non-recoverable tax stays on the expense line (gross-up) — implemented by
 * treating non-recoverable tax as part of the subtotal at compute time.
 * Recoverable tax (the default for GST/HST) is split off and DR'd to the
 * tax payable account, reducing what the company will eventually remit.
 */
class BillPoster
{
    use Concerns\JoinsLineDescriptions;
    use Concerns\PlugsForeignRounding;
    use Concerns\SplitsLineTax;

    public function __construct(
        protected JournalPoster $journalPoster,
        protected EntryNumberGenerator $entryNumbers,
        protected AccountingAuditRecorder $auditRecorder,
        protected TaxPeriodLockGuard $taxLockGuard,
        protected DocumentStock $stock,
        protected ControlAccountResolver $controlAccounts,
        protected ExchangeRateService $exchangeRates,
        protected BankReconciliationLockGuard $reconciliationLockGuard,
        protected BillPaymentPoster $payments,
    ) {}

    public function post(Bill $bill): JournalEntry
    {
        return DB::transaction(fn () => AuditMute::silence(function () use ($bill) {
            $bill->loadMissing('lines.taxCode.agency', 'lines.secondaryTaxCode.agency', 'lines.item', 'contact', 'company');

            if ($bill->journal_entry_id) {
                throw AlreadyPostedException::for((int) $bill->journal_entry_id);
            }

            if ($bill->company->isLockedFor(CarbonImmutable::parse($bill->bill_date))) {
                throw PeriodLockedException::for(
                    CarbonImmutable::parse($bill->bill_date),
                    CarbonImmutable::parse($bill->company->lock_date),
                );
            }

            $this->taxLockGuard->ensureNotFiled(
                (int) $bill->company_id,
                TaxPeriodLockGuard::codesOn($bill->lines),
                CarbonImmutable::parse($bill->bill_date),
            );

            $bill->recalculateTotals();

            if ($bill->lines->isEmpty() || $bill->total_cents <= 0) {
                throw PostingValidationException::zeroTotal(__('Bill has no lines or zero total; cannot post.'));
            }

            $entry = JournalEntry::create([
                'entry_no' => $this->entryNumbers->next($bill->company),
                'entry_date' => $bill->bill_date,
                'memo' => $bill->bill_type->label().' '.$bill->bill_no.' — '.$bill->contact->display_name,
                'source_type' => Bill::class,
                'source_id' => $bill->id,
            ]);

            $lineCosts = $this->writeExpenseAndControlLines($bill, $entry);

            $this->stock->receive($bill->company, $entry, $this->stockReceipts($bill, $entry, $lineCosts));
            $this->writeCostCorrections($entry);

            $entry->refresh();
            $this->journalPoster->post($entry);

            $bill->forceFill([
                'status' => BillStatus::Posted,
                'posted_at' => now(),
                'posted_by_user_id' => Auth::id(),
                'journal_entry_id' => $entry->id,
            ])->save();

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $bill->company_id,
                AuditAction::BillPosted,
                $bill,
                [
                    'bill_no' => $bill->bill_no,
                    'bill_date' => optional($bill->bill_date)->toDateString(),
                    'bill_type' => $bill->bill_type->value,
                    'total_cents' => (int) $bill->total_cents,
                    'contact_id' => (int) $bill->contact_id,
                    'journal_entry_id' => (int) $entry->id,
                    'journal' => AccountingAuditRecorder::snapshotJournalEntry($entry),
                ],
                $entry,
            );

            return $entry;
        }));
    }

    /**
     * Re-post a posted bill in place after the user edits it.
     * GL is updated atomically; bill payments are not disturbed and status
     * recomputes (paid/partial/posted) against the new total, which may not drop
     * below what they already applied.
     */
    public function repost(Bill $bill): JournalEntry
    {
        return DB::transaction(fn () => AuditMute::silence(function () use ($bill) {
            $bill->loadMissing('lines.taxCode.agency', 'lines.secondaryTaxCode.agency', 'lines.item', 'contact', 'company', 'journalEntry.lines');

            if (! $bill->journal_entry_id) {
                throw new RuntimeException(__('Bill has not been posted yet — call post() instead.'));
            }

            if ($bill->status === BillStatus::Void) {
                throw new RuntimeException(__('Cannot repost a voided bill.'));
            }

            $entry = $bill->journalEntry;
            $journalBefore = AccountingAuditRecorder::snapshotJournalEntry($entry);
            $lockDate = $bill->company->lock_date;

            $originalEntryDate = CarbonImmutable::parse($entry->entry_date);
            $newEntryDate = CarbonImmutable::parse($bill->bill_date);

            if ($bill->company->isLockedFor($originalEntryDate)) {
                throw PeriodLockedException::for($originalEntryDate, CarbonImmutable::parse($lockDate));
            }

            if ($bill->company->isLockedFor($newEntryDate)) {
                throw PeriodLockedException::for($newEntryDate, CarbonImmutable::parse($lockDate));
            }

            // The tax as it was before the edit, then as it is now.
            $this->journalPoster->ensureTaxNotFiled($entry, $bill->replacedTaxCodeIds());

            $taxCodeIds = TaxPeriodLockGuard::codesOn($bill->lines)->all();

            $this->taxLockGuard->ensureNotFiled((int) $bill->company_id, $taxCodeIds, $originalEntryDate);
            $this->taxLockGuard->ensureNotFiled((int) $bill->company_id, $taxCodeIds, $newEntryDate);

            $bill->recalculateTotals();

            if ($bill->lines->isEmpty() || $bill->total_cents <= 0) {
                throw new RuntimeException(__('Bill has no lines or zero total; cannot repost.'));
            }

            $this->payments->ensureTotalCoversApplications($bill);

            // The rebuild deletes and rewrites every line, so refuse it if a
            // completed reconciliation has claimed one of them.
            $this->reconciliationLockGuard->ensureLinesNotReconciled((int) $bill->company_id, $entry->lines);

            $oldAccountIds = $entry->lines->pluck('account_id')->all();

            // What the bill brought into stock, to compare with what it brings now.
            $held = $this->stock->held($bill->company, $entry, $this->charges($bill), $bill->isForeignCurrency());
            $oldLines = $entry->lines;

            $entry->forceFill([
                'entry_date' => $bill->bill_date,
                'memo' => $bill->bill_type->label().' '.$bill->bill_no.' — '.$bill->contact->display_name,
            ])->save();

            $this->journalPoster->clearLines($entry);

            $lineCosts = $this->writeExpenseAndControlLines($bill, $entry, $held);
            $receipts = $this->stockReceipts($bill, $entry, $lineCosts, $held);
            $roundingCents = $this->conversionRoundingCents($bill, $entry);

            $this->stock->receive(
                $bill->company,
                $entry,
                $receipts,
                $held,
                $this->accountsChargedTheSame($oldLines, $receipts, $entry, $roundingCents),
                $roundingCents,
            );
            $this->writeCostCorrections($entry);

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

            $this->recomputeStatus($bill);

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $bill->company_id,
                AuditAction::BillReposted,
                $bill,
                [
                    'bill_no' => $bill->bill_no,
                    'total_cents' => (int) $bill->total_cents,
                    'journal_before' => $journalBefore,
                    'journal_after' => AccountingAuditRecorder::snapshotJournalEntry($entry),
                ],
                $entry,
            );

            return $entry;
        }));
    }

    protected function recomputeStatus(Bill $bill): void
    {
        $settled = $bill->settledCents();

        if ($bill->balanceCents() <= 0 && $settled > 0) {
            $bill->status = BillStatus::Paid;
        } elseif ($settled > 0) {
            $bill->status = BillStatus::Partial;
        } else {
            $bill->status = BillStatus::Posted;
        }

        $bill->save();
    }

    public function void(Bill $bill, ?CarbonImmutable $voidDate = null): void
    {
        DB::transaction(fn () => AuditMute::silence(function () use ($bill, $voidDate) {
            $bill->loadMissing('journalEntry', 'contact', 'company');

            if (! $bill->journal_entry_id) {
                throw new RuntimeException(__('Bill is not posted.'));
            }

            if ($bill->status === BillStatus::Void) {
                throw new RuntimeException(__('Bill is already voided.'));
            }

            if ((int) $bill->amount_paid_cents > 0) {
                throw new RuntimeException(__('Cannot void a bill with applied payments. Void those first.'));
            }

            $this->stock->undo($bill->company, $bill->journalEntry);

            $this->journalPoster->void(
                $bill->journalEntry,
                $voidDate,
                "Void of {$bill->bill_type->label()} {$bill->bill_no}",
                $this->stock->correctionLines($bill->journalEntry),
            );

            $bill->forceFill([
                'status' => BillStatus::Void,
                'voided_at' => now(),
                'voided_by_user_id' => Auth::id(),
            ])->save();

            $this->auditRecorder->record(
                (int) $bill->company_id,
                AuditAction::BillVoided,
                $bill,
                [
                    'bill_no' => $bill->bill_no,
                    'voided_at' => optional($bill->voided_at)->format('Y-m-d H:i:s.u'),
                    'journal_entry_id' => (int) $bill->journal_entry_id,
                ],
                $bill->journalEntry,
            );
        }));
    }

    /**
     * Write the expense + recoverable-tax debits and the control credit (the
     * mirror of an invoice on the AP side), converting to home cents for a foreign
     * bill and carrying the foreign amount as a memo. Rounding between the
     * converted legs and the converted total is plugged onto the largest debit leg.
     *
     * @return array<int, int> bill line id => what its expense or inventory account was charged, in home cents
     */
    protected function writeExpenseAndControlLines(Bill $bill, JournalEntry $entry, HeldStock $held = new HeldStock): array
    {
        $order = 0;
        $isForeign = $bill->isForeignCurrency();
        $currency = $isForeign ? mb_strtoupper((string) $bill->currency_code) : null;
        $rate = $isForeign ? $this->lockRate($bill) : '1';

        $control = $this->controlAccount($bill);

        $totalForeign = (int) $bill->total_cents;
        $controlHome = Currency::toHomeCents($totalForeign, $rate);

        /** @var list<array{account_id: int, class_id: ?int, location_id: ?int, foreign: int, home: int, memo: ?string}> $legs */
        $legs = [];

        $expenses = $this->expenseByAccount($bill, $held);

        foreach ($expenses as $expense) {
            $legs[] = ['account_id' => $expense['account_id'], 'class_id' => $expense['class_id'], 'location_id' => $expense['location_id'], 'foreign' => $expense['cents'], 'home' => Currency::toHomeCents($expense['cents'], $rate), 'memo' => $this->descriptionMemo($expense['descriptions'])];
        }

        foreach ($this->recoverableTaxByPayableAccount($bill) as $payableAccountId => $foreignCents) {
            if ($foreignCents === 0) {
                continue;
            }

            // Input tax credit is a system/aggregate leg — never dimension-tagged.
            $legs[] = ['account_id' => $payableAccountId, 'class_id' => null, 'location_id' => null, 'foreign' => $foreignCents, 'home' => Currency::toHomeCents($foreignCents, $rate), 'memo' => 'Input tax credit'];
        }

        $this->applyRoundingPlug($legs, $controlHome);

        // The expense legs come first, in the same order.
        $lineCosts = [];
        foreach ($expenses as $i => $expense) {
            $lineCosts += $this->shareAmongLines($legs[$i]['home'], $expense['lines']);
        }

        foreach ($legs as $leg) {
            $entry->lines()->create([
                'account_id' => $leg['account_id'],
                'debit_cents' => $leg['home'],
                'credit_cents' => 0,
                'memo' => $leg['memo'],
                'line_order' => $order++,
                'class_id' => $leg['class_id'],
                'location_id' => $leg['location_id'],
                ...Currency::lineMemo($currency, $rate, $leg['foreign'], 0),
            ]);
        }

        $entry->lines()->create([
            'account_id' => $control->id,
            'debit_cents' => 0,
            'credit_cents' => $controlHome,
            'memo' => $bill->bill_type->label().' — '.$bill->contact->display_name,
            'contact_id' => $bill->contact_id,
            'line_order' => $order++,
            ...Currency::lineMemo($currency, $rate, 0, $totalForeign),
        ]);

        if ($isForeign) {
            $bill->forceFill(['fx_rate' => $rate, 'home_total_cents' => $controlHome])->save();
        }

        return $lineCosts;
    }

    /**
     * Split what a journal line was charged among the bill lines in it, so
     * that their shares add up to it exactly. Only a foreign bill needs it,
     * where the lines are converted together.
     *
     * @param  array<int, int>  $centsByLine
     * @return array<int, int>
     */
    protected function shareAmongLines(int $homeCents, array $centsByLine): array
    {
        $total = array_sum($centsByLine);

        if ($total === $homeCents || $total === 0) {
            return $centsByLine;
        }

        $shares = array_map(static fn (int $cents): int => (int) round($cents * ($homeCents / $total)), $centsByLine);

        // What rounding leaves over goes a cent at a time to the largest lines.
        $over = $homeCents - array_sum($shares);
        $largestFirst = $centsByLine;
        uasort($largestFirst, static fn (int $a, int $b): int => abs($b) <=> abs($a));

        foreach (array_keys($largestFirst) as $lineId) {
            if ($over === 0) {
                break;
            }

            $shares[$lineId] += $over <=> 0;
            $over -= $over <=> 0;
        }

        return $shares;
    }

    /**
     * Lock the bill's exchange rate (reused on repost), persisting it.
     */
    protected function lockRate(Bill $bill): string
    {
        if ($bill->fx_rate !== null) {
            return (string) $bill->fx_rate;
        }

        $rate = $this->exchangeRates->rateFor(
            $bill->company,
            (string) $bill->currency_code,
            CarbonImmutable::parse($bill->bill_date),
        );

        $bill->forceFill(['fx_rate' => $rate])->save();

        return $rate;
    }

    /**
     * Expense grouped by the composite (effective debit account, class, location)
     * so dimension-tagged lines post as separate GL legs. With no dimensions the
     * key collapses to the account, reproducing the pre-dimension grouping exactly.
     * Each leg carries the descriptions of the lines folded into it for its memo,
     * and what each line adds to it.
     *
     * @return list<array{account_id: int, class_id: ?int, location_id: ?int, cents: int, descriptions: list<?string>, lines: array<int, int>}>
     */
    protected function expenseByAccount(Bill $bill, HeldStock $held = new HeldStock): array
    {
        $grouped = [];

        foreach ($bill->lines as $line) {
            $cents = $this->lineCost($line);
            $accountId = $this->effectiveDebitAccountId($line, $held);

            $key = $accountId.':'.($line->class_id ?? '').':'.($line->location_id ?? '');
            $grouped[$key] ??= [
                'account_id' => $accountId,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
                'cents' => 0,
                'descriptions' => [],
                'lines' => [],
            ];
            $grouped[$key]['cents'] += $cents;
            $grouped[$key]['lines'][(int) $line->id] = $cents;
            $grouped[$key]['descriptions'][] = $this->lineDescription($line);
        }

        return array_values($grouped);
    }

    /**
     * What a line costs, in the bill's currency. Non-recoverable tax is added
     * to the expense (gross-up). Each of the line's taxes is grossed up only if
     * it is itself non-recoverable.
     */
    protected function lineCost(BillLine $line): int
    {
        return (int) $line->line_subtotal_cents + $this->nonRecoverableTax([
            [$line->taxCode, (int) $line->line_tax_cents],
            [$line->secondaryTaxCode, (int) $line->secondary_tax_cents],
        ]);
    }

    /**
     * For tracked-inventory items, the bill line debits the inventory asset
     * account instead of whatever expense account the user chose. The chosen
     * line.account_id is still stored for reference but bypassed at posting.
     */
    protected function effectiveDebitAccountId(BillLine $line, HeldStock $held = new HeldStock): int
    {
        $item = $line->item;

        if ($item !== null && $held->covers($line)) {
            $assetId = $held->accounts($item, $line->bill->company)->inventory;

            if (! $assetId) {
                throw new RuntimeException(
                    __('Item \':name\' is tracked but has no inventory asset account configured.', ['name' => $item->name])
                );
            }

            return (int) $assetId;
        }

        return (int) $line->account_id;
    }

    /**
     * What the bill brings into stock: each tracked-inventory line, at exactly
     * what the inventory account is charged for it, which is its subtotal plus
     * the tax that can't be claimed back, in the home currency.
     *
     * @param  array<int, int>  $lineCosts  from {@see writeExpenseAndControlLines()}
     * @return list<StockReceipt>
     */
    protected function stockReceipts(Bill $bill, JournalEntry $entry, array $lineCosts, HeldStock $held = new HeldStock): array
    {
        $receipts = [];
        $rate = $bill->isForeignCurrency() ? (string) $bill->fx_rate : '1';

        foreach ($bill->lines as $line) {
            if ($line->item === null || ! $held->covers($line) || (float) $line->quantity <= 0) {
                continue;
            }

            $receipts[] = new StockReceipt($line->item, (string) $line->quantity, $lineCosts[(int) $line->id], MovementContext::for(
                $bill->bill_date,
                Bill::class,
                $bill->id,
                $line->id,
                $entry->id,
                "Bill {$bill->bill_no}",
                $held->accounts($line->item, $bill->company),
            ), (int) round(Currency::toHomeCents($this->lineCost($line), $rate) / (float) $line->quantity));
        }

        return $receipts;
    }

    /**
     * Everything the bill posts, in its own currency: each line to the account
     * typed on it, the tax that can be claimed back, and the payable.
     *
     * @return list<array{line: BillLine|null, account_id: int, part: string, cents: int}>
     */
    protected function charges(Bill $bill): array
    {
        $charges = [['line' => null, 'account_id' => (int) $this->controlAccount($bill)->id, 'part' => DocumentStock::WHOLE_DOCUMENT, 'cents' => -(int) $bill->total_cents]];

        foreach ($this->recoverableTaxByPayableAccount($bill) as $accountId => $cents) {
            $charges[] = ['line' => null, 'account_id' => $accountId, 'part' => DocumentStock::WHOLE_DOCUMENT, 'cents' => $cents];
        }

        foreach ($bill->lines as $line) {
            $charges[] = ['line' => $line, 'account_id' => (int) $line->account_id, 'part' => DocumentStock::part($line), 'cents' => $this->lineCost($line)];
        }

        return $charges;
    }

    /**
     * The inventory accounts an edit charges what they were charged before:
     * their old lines, less the corrections for units already sold.
     *
     * @param  Collection<int, JournalLine>  $oldLines
     * @param  list<StockReceipt>  $receipts
     * @return list<int>
     */
    protected function accountsChargedTheSame(Collection $oldLines, array $receipts, JournalEntry $entry, int $roundingCents): array
    {
        $newLines = $entry->lines()->get();
        $corrections = collect($this->stock->correctionLines($entry));

        $charged = static fn (Collection $lines, int $accountId): int => (int) $lines->where('account_id', $accountId)->sum('debit_cents')
            - (int) $lines->where('account_id', $accountId)->sum('credit_cents');

        return collect($receipts)
            ->map(static fn (StockReceipt $receipt): int => (int) $receipt->context->accounts?->inventory)
            ->unique()
            ->filter(static fn (int $accountId): bool => abs($charged($oldLines, $accountId) - $charged($corrections, $accountId) - $charged($newLines, $accountId)) <= $roundingCents)
            ->values()
            ->all();
    }

    /**
     * How far a line's cost can move between two saves of a foreign bill
     * though nothing about the line changed: the whole bill is converted, and
     * what rounding leaves over goes to its largest lines.
     */
    protected function conversionRoundingCents(Bill $bill, JournalEntry $entry): int
    {
        return $bill->isForeignCurrency() ? 2 + $entry->lines()->count() : 0;
    }

    /**
     * Book what units sold before this edit turned out to cost.
     */
    protected function writeCostCorrections(JournalEntry $entry): void
    {
        $order = $entry->lines()->count();

        foreach ($this->stock->correctionLines($entry) as $line) {
            $entry->lines()->create($line + ['line_order' => $order++]);
        }
    }

    /**
     * @return array<int, int>
     */
    protected function recoverableTaxByPayableAccount(Bill $bill): array
    {
        $grouped = [];

        foreach ($bill->lines as $line) {
            $this->addTaxesByPayable($grouped, [
                [$line->taxCode, (int) $line->line_tax_cents],
                [$line->secondaryTaxCode, (int) $line->secondary_tax_cents],
            ], recoverableOnly: true);
        }

        return $grouped;
    }

    protected function controlAccount(Bill $bill): Account
    {
        // Vendor bills credit Accounts Payable — the per-currency foreign AP
        // control for a foreign bill, the home AP otherwise. Reimbursements always
        // settle in the home currency against Employee Reimbursements Payable.
        if ($bill->bill_type === BillType::Vendor) {
            return $this->controlAccounts->resolve($bill->company, AccountSubtype::AccountsPayable, $bill->currency_code);
        }

        $account = Account::withoutGlobalScopes()
            ->where('company_id', $bill->company_id)
            ->employeeReimbursementsPayable()
            ->first();

        if (! $account) {
            throw new RuntimeException(__('Missing system control account for bill type [:type].', ['type' => $bill->bill_type->value]));
        }

        return $account;
    }
}
