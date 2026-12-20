<?php

namespace App\Services\Posting;

use App\Enums\AuditAction;
use App\Enums\SalesReceiptStatus;
use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Posting\AlreadyPostedException;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\UnbalancedJournalException;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\SalesReceipt;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Audit\AuditMute;
use App\Services\Currency\ExchangeRateService;
use App\Services\Inventory\DocumentStock;
use App\Services\Inventory\HeldStock;
use App\Services\Inventory\InventoryCostingFactory;
use App\Services\Inventory\MovementContext;
use App\Services\Reconciliation\BankReconciliationLockGuard;
use App\Services\Tax\TaxPeriodLockGuard;
use App\Support\Banking\BankLineMemo;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Posts a pay-now sales receipt to the GL.
 *   DR  Deposit-to (Undeposited Funds / Bank)   total
 *   CR    Income (per-account, grouped)         line_subtotal
 *   CR    Tax Payable (per-agency, grouped)     line_tax
 *   DR  COGS / CR Inventory                     (tracked items)
 *
 * Unlike an invoice there is no Accounts Receivable leg and no payment lifecycle.
 * The sale and the cash settle at the same moment, so a foreign receipt converts
 * every leg at one locked rate — there is no realized exchange gain/loss.
 *
 * A sale that comes to 0.00 posts too ({@see Concerns\PostsNothingOwed}).
 */
class SalesReceiptPoster
{
    use Concerns\PlugsForeignRounding;
    use Concerns\PostsNothingOwed;
    use Concerns\SplitsLineTax;

    public function __construct(
        protected JournalPoster $journalPoster,
        protected EntryNumberGenerator $entryNumbers,
        protected AccountingAuditRecorder $auditRecorder,
        protected TaxPeriodLockGuard $taxLockGuard,
        protected InventoryCostingFactory $costingFactory,
        protected DocumentStock $stock,
        protected ExchangeRateService $exchangeRates,
        protected BankReconciliationLockGuard $reconciliationLockGuard,
        protected DepositedReceipts $depositedReceipts,
        protected SalesReceiptRefunds $salesReceiptRefunds,
        protected ReceiptRowLocks $locks,
    ) {}

    public function post(SalesReceipt $receipt): JournalEntry
    {
        return DB::transaction(fn () => AuditMute::silence(function () use ($receipt) {
            $receipt->loadMissing('lines.taxCode.agency', 'lines.secondaryTaxCode.agency', 'lines.item', 'company', 'contact');

            if ($receipt->journal_entry_id) {
                throw AlreadyPostedException::for((int) $receipt->journal_entry_id);
            }

            if ($receipt->company->isLockedFor(CarbonImmutable::parse($receipt->receipt_date))) {
                throw PeriodLockedException::for(
                    CarbonImmutable::parse($receipt->receipt_date),
                    CarbonImmutable::parse($receipt->company->lock_date),
                );
            }

            $this->taxLockGuard->ensureNotFiled(
                (int) $receipt->company_id,
                TaxPeriodLockGuard::codesOn($receipt->lines),
                CarbonImmutable::parse($receipt->receipt_date),
            );

            $receipt->recalculateTotals();

            $this->ensureSomethingSold($receipt);

            $this->preflightStockCheck($receipt);

            $entry = JournalEntry::create([
                'entry_no' => $this->entryNumbers->next($receipt->company),
                'entry_date' => $receipt->receipt_date,
                'memo' => $this->entryMemo($receipt),
                'source_type' => SalesReceipt::class,
                'source_id' => $receipt->id,
            ]);

            $order = $this->writeCashAndRevenueLines($receipt, $entry, 0);
            $this->writeCogsAndIssues($receipt, $entry, $order);
            $this->dropZeroLines($receipt, $entry);

            $entry->refresh();
            $this->journalPoster->post($entry);

            $receipt->forceFill([
                'status' => SalesReceiptStatus::Posted,
                'posted_at' => now(),
                'posted_by_user_id' => Auth::id(),
                'journal_entry_id' => $entry->id,
            ])->save();

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $receipt->company_id,
                AuditAction::SalesReceiptPosted,
                $receipt,
                [
                    'sales_receipt_no' => $receipt->sales_receipt_no,
                    'receipt_date' => optional($receipt->receipt_date)->toDateString(),
                    'total_cents' => (int) $receipt->total_cents,
                    'subtotal_cents' => (int) $receipt->subtotal_cents,
                    'tax_cents' => (int) $receipt->tax_cents,
                    'contact_id' => $receipt->contact_id !== null ? (int) $receipt->contact_id : null,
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
     * Re-post a posted sales receipt in place after the user edits it. Mutates the
     * existing journal entry: reverses the original stock movements, deletes the
     * lines, rebuilds them, and recomputes balances on every touched account.
     * Works from the receipt's locked row, so a void that got there first is seen.
     * Lock-date is enforced on both the original and the (possibly new) date.
     */
    public function repost(SalesReceipt $receipt): JournalEntry
    {
        return $this->locks->transaction($receipt, fn () => AuditMute::silence(function () use ($receipt) {
            $receipt->loadMissing('lines.taxCode.agency', 'lines.secondaryTaxCode.agency', 'lines.item', 'company', 'journalEntry.lines', 'contact');

            if (! $receipt->journal_entry_id) {
                throw new RuntimeException(__('Sales receipt has not been posted yet — call post() instead.'));
            }

            if ($receipt->status === SalesReceiptStatus::Void) {
                throw new RuntimeException(__('Cannot repost a voided sales receipt.'));
            }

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

            // The tax as it was before the edit, then as it is now.
            $this->journalPoster->ensureTaxNotFiled($entry, $receipt->replacedTaxCodeIds());

            $taxCodeIds = TaxPeriodLockGuard::codesOn($receipt->lines)->all();

            $this->taxLockGuard->ensureNotFiled((int) $receipt->company_id, $taxCodeIds, $originalEntryDate);
            $this->taxLockGuard->ensureNotFiled((int) $receipt->company_id, $taxCodeIds, $newEntryDate);

            $receipt->recalculateTotals();

            $this->ensureSomethingSold($receipt);

            // SaveSalesReceipt refuses this before anything is written; here
            // for a caller that reposts without going through the Action.
            $this->salesReceiptRefunds->ensureTotalCoversRefunds($receipt);
            $this->salesReceiptRefunds->ensureNotDatedAfterRefunds($receipt);

            // The rebuild deletes and rewrites every line, so refuse it if a
            // completed reconciliation has claimed one of them.
            $this->reconciliationLockGuard->ensureLinesNotReconciled((int) $receipt->company_id, $entry->lines);

            $oldAccountIds = $entry->lines->pluck('account_id')->all();

            // Put back the stock the edited lines no longer sell. Lines that
            // still sell the same keep their movement, and the cost it was sold at.
            $held = $this->stock->releaseChanged($receipt->company, $entry, $receipt->lines, $newEntryDate);
            $this->preflightStockCheck($receipt, $held);

            $entry->forceFill([
                'entry_date' => $receipt->receipt_date,
                'memo' => $this->entryMemo($receipt),
            ])->save();

            $this->journalPoster->clearLines($entry);

            $order = $this->writeCashAndRevenueLines($receipt, $entry, 0);
            $this->writeCogsAndIssues($receipt, $entry, $order, $held);
            $this->dropZeroLines($receipt, $entry);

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

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $receipt->company_id,
                AuditAction::SalesReceiptReposted,
                $receipt,
                [
                    'sales_receipt_no' => $receipt->sales_receipt_no,
                    'total_cents' => (int) $receipt->total_cents,
                    'journal_before' => $journalBefore,
                    'journal_after' => AccountingAuditRecorder::snapshotJournalEntry($entry),
                ],
                $entry,
            );

            return $entry;
        }), rerun: true);
    }

    /**
     * Void: write a reversing JE and mark the receipt voided. Releases any stock
     * issued back into inventory. Works from the receipt's locked row, the one a
     * deposit locks before it takes the receipt.
     */
    public function void(SalesReceipt $receipt, ?CarbonImmutable $voidDate = null): void
    {
        $this->locks->transaction($receipt, fn () => AuditMute::silence(function () use ($receipt, $voidDate) {
            $receipt->loadMissing('journalEntry', 'company');

            if (! $receipt->journal_entry_id) {
                throw new RuntimeException(__('Sales receipt is not posted.'));
            }

            if ($receipt->status === SalesReceiptStatus::Void) {
                throw new RuntimeException(__('Sales receipt is already voided.'));
            }

            // A deposit that holds the receipt has already moved its money from
            // Undeposited Funds to the bank. Voiding it now would leave the bank
            // holding money for a sale that no longer exists.
            $this->depositedReceipts->ensureNotHeld($receipt);

            // A refund that stands pays back part of this sale. Voiding the
            // sale now would reverse all of it and leave the refund paying
            // back money the books no longer say came in.
            $this->salesReceiptRefunds->ensureNotRefunded($receipt);

            $this->stock->undo($receipt->company, $receipt->journalEntry);

            $this->journalPoster->void(
                $receipt->journalEntry,
                $voidDate,
                "Void of sales receipt {$receipt->sales_receipt_no}",
                $this->stock->correctionLines($receipt->journalEntry),
            );

            $receipt->forceFill([
                'status' => SalesReceiptStatus::Void,
                'voided_at' => now(),
                'voided_by_user_id' => Auth::id(),
            ])->save();

            $this->auditRecorder->record(
                (int) $receipt->company_id,
                AuditAction::SalesReceiptVoided,
                $receipt,
                [
                    'sales_receipt_no' => $receipt->sales_receipt_no,
                    'voided_at' => optional($receipt->voided_at)->format('Y-m-d H:i:s.u'),
                    'journal_entry_id' => (int) $receipt->journal_entry_id,
                ],
                $receipt->journalEntry,
            );
        }), rerun: true);
    }

    protected function entryMemo(SalesReceipt $receipt): string
    {
        $memo = 'Sales receipt '.$receipt->sales_receipt_no;

        if ($receipt->contact) {
            $memo .= ' — '.$receipt->contact->display_name;
        }

        return $memo;
    }

    /**
     * Write the cash debit (to the deposit-to account) and the revenue + tax
     * credits, converting to home cents for foreign receipts at one locked rate.
     * Any ±1¢ rounding is plugged onto the largest credit leg so the entry
     * balances exactly in home cents.
     */
    protected function writeCashAndRevenueLines(SalesReceipt $receipt, JournalEntry $entry, int $order): int
    {
        $isForeign = $receipt->isForeignCurrency();
        $currency = $isForeign ? mb_strtoupper((string) $receipt->currency_code) : null;
        $rate = $isForeign ? $this->lockRate($receipt) : '1';

        $totalForeign = (int) $receipt->total_cents;
        $cashHome = Currency::toHomeCents($totalForeign, $rate);

        $entry->lines()->create([
            'account_id' => $receipt->deposit_to_account_id,
            'debit_cents' => $cashHome,
            'credit_cents' => 0,
            'memo' => BankLineMemo::forSource($receipt),
            'line_order' => $order++,
            ...Currency::lineMemo($currency, $rate, $totalForeign, 0),
        ]);

        /** @var list<array{account_id: int, class_id: ?int, location_id: ?int, fund_id: ?int, foreign: int, home: int, memo: ?string}> $legs */
        $legs = [];

        foreach ($this->incomeByAccount($receipt) as $income) {
            $legs[] = ['account_id' => $income['account_id'], 'class_id' => $income['class_id'], 'location_id' => $income['location_id'], 'fund_id' => $income['fund_id'], 'foreign' => $income['cents'], 'home' => Currency::toHomeCents($income['cents'], $rate), 'memo' => null];
        }

        foreach ($this->taxByAgencyPayableAccount($receipt) as $payableAccountId => $foreignCents) {
            if ($foreignCents === 0) {
                continue;
            }

            $legs[] = ['account_id' => $payableAccountId, 'class_id' => null, 'location_id' => null, 'fund_id' => null, 'foreign' => $foreignCents, 'home' => Currency::toHomeCents($foreignCents, $rate), 'memo' => 'Sales tax'];
        }

        $this->applyRoundingPlug($legs, $cashHome);

        foreach ($legs as $leg) {
            // A leg that nets negative (a Discount line on its contra-revenue
            // account, or its reduced tax) is a DEBIT, never a negative credit.
            $isDebit = $leg['home'] < 0;

            $entry->lines()->create([
                'account_id' => $leg['account_id'],
                'debit_cents' => $isDebit ? -$leg['home'] : 0,
                'credit_cents' => $isDebit ? 0 : $leg['home'],
                'memo' => $leg['memo'],
                'line_order' => $order++,
                'class_id' => $leg['class_id'],
                'location_id' => $leg['location_id'],
                'fund_id' => $leg['fund_id'],
                ...($isDebit
                    ? Currency::lineMemo($currency, $rate, -$leg['foreign'], 0)
                    : Currency::lineMemo($currency, $rate, 0, $leg['foreign'])),
            ]);
        }

        if ($isForeign) {
            $receipt->forceFill(['fx_rate' => $rate, 'home_total_cents' => $cashHome])->save();
        }

        return $order;
    }

    /**
     * Lock the receipt's exchange rate: reuse the stored rate if present (so a
     * repost keeps the original rate), else resolve it for the receipt date.
     */
    protected function lockRate(SalesReceipt $receipt): string
    {
        if ($receipt->fx_rate !== null) {
            return (string) $receipt->fx_rate;
        }

        $rate = $this->exchangeRates->rateFor(
            $receipt->company,
            (string) $receipt->currency_code,
            CarbonImmutable::parse($receipt->receipt_date),
        );

        $receipt->forceFill(['fx_rate' => $rate])->save();

        return $rate;
    }

    /**
     * Revenue grouped by the composite (account, class, location, fund).
     *
     * @return list<array{account_id: int, class_id: ?int, location_id: ?int, fund_id: ?int, cents: int}>
     */
    protected function incomeByAccount(SalesReceipt $receipt): array
    {
        $grouped = [];

        foreach ($receipt->lines as $line) {
            // Subtotal and Payment lines carry no income of their own.
            if (! $line->line_type->postsIncome()) {
                continue;
            }

            $key = $line->account_id.':'.($line->class_id ?? '').':'.($line->location_id ?? '').':'.($line->fund_id ?? '');
            $grouped[$key] ??= [
                'account_id' => (int) $line->account_id,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
                'fund_id' => $line->fund_id,
                'cents' => 0,
            ];
            $grouped[$key]['cents'] += (int) $line->line_subtotal_cents;
        }

        return array_values($grouped);
    }

    /**
     * @return array<int, int>
     */
    protected function taxByAgencyPayableAccount(SalesReceipt $receipt): array
    {
        $grouped = [];

        foreach ($receipt->lines as $line) {
            $this->addTaxesByPayable($grouped, [
                [$line->taxCode, (int) $line->line_tax_cents],
                [$line->secondaryTaxCode, (int) $line->secondary_tax_cents],
            ]);
        }

        return $grouped;
    }

    /**
     * Before writing any stock movements, verify each tracked-item line can be
     * filled from current on-hand. Throws so no JE is created.
     */
    protected function preflightStockCheck(SalesReceipt $receipt, HeldStock $held = new HeldStock): void
    {
        $byItem = [];

        foreach ($receipt->lines as $line) {
            $item = $line->item;
            if ($item === null || ! $held->covers($line) || $held->keeps($line)) {
                continue;
            }
            $byItem[$item->id] ??= ['item' => $item, 'qty' => 0.0];
            $byItem[$item->id]['qty'] += (float) $line->quantity;
        }

        foreach ($byItem as $row) {
            $available = (float) $row['item']->fresh()->qty_on_hand_cached;
            if ($row['qty'] - $available > 0.00001) {
                throw InsufficientStockException::for(
                    $row['item'],
                    (string) $row['qty'],
                    (string) $row['item']->qty_on_hand_cached,
                );
            }
        }
    }

    /**
     * For each tracked-inventory line record a stock issue and accumulate cost
     * grouped by (cogs_account, inventory_account, class, location, fund), then write
     * the COGS/Inventory journal lines. Returns the next line_order.
     */
    protected function writeCogsAndIssues(SalesReceipt $receipt, JournalEntry $entry, int $order, HeldStock $held = new HeldStock): int
    {
        $costing = $this->costingFactory->for($receipt->company);
        $byPair = [];

        foreach ($receipt->lines as $line) {
            $item = $line->item;
            if ($item === null || ! $held->covers($line)) {
                continue;
            }
            if ((float) $line->quantity <= 0) {
                continue;
            }

            $accounts = $held->accounts($item, $receipt->company);

            if (! $accounts->cogs || ! $accounts->inventory) {
                throw new RuntimeException(__('Item \':name\' is tracked but missing COGS or Inventory account configuration.', ['name' => $item->name]));
            }

            $ctx = MovementContext::for(
                $receipt->receipt_date,
                SalesReceipt::class,
                $receipt->id,
                $line->id,
                $entry->id,
                "Sales receipt {$receipt->sales_receipt_no}",
                $accounts,
            );

            $cost = $held->cost($line) ?? $costing->recordIssue($item, (string) $line->quantity, $ctx)['cost_cents'];

            $key = $accounts->cogs.':'.$accounts->inventory.':'.($line->class_id ?? '').':'.($line->location_id ?? '').':'.($line->fund_id ?? '');
            $byPair[$key] ??= ['cogs' => $accounts->cogs, 'inv' => $accounts->inventory, 'class_id' => $line->class_id, 'location_id' => $line->location_id, 'fund_id' => $line->fund_id, 'cost' => 0];
            $byPair[$key]['cost'] += $cost;
        }

        foreach ($byPair as $pair) {
            if ($pair['cost'] === 0) {
                continue;
            }

            $entry->lines()->create([
                'account_id' => $pair['cogs'],
                'debit_cents' => max(0, $pair['cost']),
                'credit_cents' => max(0, -$pair['cost']),
                'memo' => 'COGS',
                'line_order' => $order++,
                'class_id' => $pair['class_id'],
                'location_id' => $pair['location_id'],
                'fund_id' => $pair['fund_id'],
            ]);
            $entry->lines()->create([
                'account_id' => $pair['inv'],
                'debit_cents' => max(0, -$pair['cost']),
                'credit_cents' => max(0, $pair['cost']),
                'memo' => 'Inventory consumed',
                'line_order' => $order++,
                'class_id' => $pair['class_id'],
                'location_id' => $pair['location_id'],
                'fund_id' => $pair['fund_id'],
            ]);
        }

        // What an edit changes the cost of units sold since by.
        foreach ($this->stock->correctionLines($entry) as $line) {
            $entry->lines()->create($line + ['line_order' => $order++]);
        }

        return $order;
    }
}
