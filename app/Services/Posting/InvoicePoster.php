<?php

namespace App\Services\Posting;

use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Posting\AlreadyPostedException;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\UnbalancedJournalException;
use App\Models\Account;
use App\Models\Company;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\ReceiptApplication;
use App\Models\TimeEntry;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Audit\AuditMute;
use App\Services\Currency\ExchangeRateService;
use App\Services\Inventory\DocumentStock;
use App\Services\Inventory\HeldStock;
use App\Services\Inventory\InventoryCostingFactory;
use App\Services\Inventory\MovementContext;
use App\Services\Reconciliation\BankReconciliationLockGuard;
use App\Services\Tax\TaxPeriodLockGuard;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Posts an invoice to the GL.
 *   DR  Accounts Receivable                total
 *   CR    Income (per-account, grouped)    line_subtotal
 *   CR    Tax Payable (per-agency, grouped) line_tax
 *
 * An invoice that comes to 0.00 posts too ({@see Concerns\PostsNothingOwed}).
 */
class InvoicePoster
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
        protected ControlAccountResolver $controlAccounts,
        protected ExchangeRateService $exchangeRates,
        protected ReceiptPoster $receipts,
        protected BankReconciliationLockGuard $reconciliationLockGuard,
        protected InvoicePaymentLineSync $paymentLines,
        protected ContactBalances $contactBalances,
    ) {}

    public function post(Invoice $invoice): JournalEntry
    {
        return DB::transaction(fn () => AuditMute::silence(function () use ($invoice) {
            $invoice->loadMissing('lines.taxCode.agency', 'lines.secondaryTaxCode.agency', 'lines.item', 'company');

            if ($invoice->journal_entry_id) {
                throw AlreadyPostedException::for((int) $invoice->journal_entry_id);
            }

            if ($invoice->company->isLockedFor(CarbonImmutable::parse($invoice->invoice_date))) {
                throw PeriodLockedException::for(
                    CarbonImmutable::parse($invoice->invoice_date),
                    CarbonImmutable::parse($invoice->company->lock_date),
                );
            }

            $this->taxLockGuard->ensureNotFiled(
                (int) $invoice->company_id,
                TaxPeriodLockGuard::codesOn($invoice->lines),
                CarbonImmutable::parse($invoice->invoice_date),
            );

            $invoice->recalculateTotals();

            $this->ensureSomethingSold($invoice);

            $this->preflightStockCheck($invoice);

            $entry = JournalEntry::create([
                'entry_no' => $this->entryNumbers->next($invoice->company),
                'entry_date' => $invoice->invoice_date,
                'memo' => 'Invoice '.$invoice->invoice_no.' — '.$invoice->contact->display_name,
                'source_type' => Invoice::class,
                'source_id' => $invoice->id,
            ]);

            $order = $this->writeArAndRevenueLines($invoice, $entry, 0);

            $order = $this->writeCogsAndIssues($invoice, $entry, $order);
            $this->dropZeroLines($invoice, $entry);

            $entry->refresh();
            $this->journalPoster->post($entry);

            $invoice->forceFill([
                // An invoice for 0.00 owes nothing, so it is paid at once.
                'status' => (int) $invoice->total_cents === 0 ? InvoiceStatus::Paid : InvoiceStatus::Posted,
                'posted_at' => now(),
                'posted_by_user_id' => Auth::id(),
                'journal_entry_id' => $entry->id,
            ])->save();

            // Payment lines (money taken at the time of sale) become customer
            // payments applied to the invoice, ahead of any credit auto-applied.
            $this->paymentLines->sync($invoice);

            if ($invoice->company->auto_apply_customer_credits && ! $invoice->is_opening_balance) {
                $this->autoApplyCustomerCredits($invoice);
            }

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $invoice->company_id,
                AuditAction::InvoicePosted,
                $invoice,
                [
                    'invoice_no' => $invoice->invoice_no,
                    'invoice_date' => optional($invoice->invoice_date)->toDateString(),
                    'total_cents' => (int) $invoice->total_cents,
                    'subtotal_cents' => (int) $invoice->subtotal_cents,
                    'tax_cents' => (int) $invoice->tax_cents,
                    'contact_id' => (int) $invoice->contact_id,
                    'journal_entry_id' => (int) $entry->id,
                    'journal' => AccountingAuditRecorder::snapshotJournalEntry($entry),
                ],
                $entry,
            );

            return $entry;
        }));
    }

    /**
     * Re-post a posted invoice in place after the user edits it.
     *
     * Mutates the existing journal entry: deletes its lines, rebuilds them
     * from the current invoice state, and recomputes balances on every
     * account that was touched (old + new). Payment applications are NOT
     * disturbed — the invoice keeps its amount_paid and the status is
     * recomputed (paid/partial/posted) against the new total, which may not
     * drop below what receipts already applied.
     *
     * Use this when the user wants to edit a posted invoice without the
     * void+recreate ceremony. Caller is responsible for the trade-off of
     * mutating posted ledger data; lock-date is still respected on both
     * the original posting date and the (possibly new) invoice date.
     */
    public function repost(Invoice $invoice): JournalEntry
    {
        return DB::transaction(fn () => AuditMute::silence(function () use ($invoice) {
            $invoice->loadMissing('lines.taxCode.agency', 'lines.secondaryTaxCode.agency', 'lines.item', 'company', 'journalEntry.lines', 'contact');

            if (! $invoice->journal_entry_id) {
                throw new RuntimeException(__('Invoice has not been posted yet — call post() instead.'));
            }

            if ($invoice->status === InvoiceStatus::Void) {
                throw new RuntimeException(__('Cannot repost a voided invoice.'));
            }

            $entry = $invoice->journalEntry;
            $journalBefore = AccountingAuditRecorder::snapshotJournalEntry($entry);
            $lockDate = $invoice->company->lock_date;

            $originalEntryDate = CarbonImmutable::parse($entry->entry_date);
            $newEntryDate = CarbonImmutable::parse($invoice->invoice_date);

            if ($invoice->company->isLockedFor($originalEntryDate)) {
                throw PeriodLockedException::for($originalEntryDate, CarbonImmutable::parse($lockDate));
            }

            if ($invoice->company->isLockedFor($newEntryDate)) {
                throw PeriodLockedException::for($newEntryDate, CarbonImmutable::parse($lockDate));
            }

            // The tax as it was before the edit, then as it is now.
            $this->journalPoster->ensureTaxNotFiled($entry, $invoice->replacedTaxCodeIds());

            $taxCodeIds = TaxPeriodLockGuard::codesOn($invoice->lines)->all();

            $this->taxLockGuard->ensureNotFiled((int) $invoice->company_id, $taxCodeIds, $originalEntryDate);
            $this->taxLockGuard->ensureNotFiled((int) $invoice->company_id, $taxCodeIds, $newEntryDate);

            $invoice->recalculateTotals();

            $this->ensureSomethingSold($invoice);

            $this->receipts->ensureTotalCoversApplications($invoice);

            // The rebuild deletes and rewrites every line, so refuse it if a
            // completed reconciliation has claimed one of them.
            $this->reconciliationLockGuard->ensureLinesNotReconciled((int) $invoice->company_id, $entry->lines);

            // Capture every account id touched by the old lines so we can
            // recompute their balances after we wipe and rebuild.
            $oldAccountIds = $entry->lines->pluck('account_id')->all();

            // Put back the stock the edited lines no longer sell. Lines that
            // still sell the same keep their movement, and the cost it was sold at.
            $held = $this->stock->releaseChanged($invoice->company, $entry, $invoice->lines, $newEntryDate);

            // Now run the pre-flight check against the restored state for the
            // other lines. If it fails, the transaction rolls back and the
            // stock movement reversals are undone too.
            $this->preflightStockCheck($invoice, $held);

            $entry->forceFill([
                'entry_date' => $invoice->invoice_date,
                'memo' => 'Invoice '.$invoice->invoice_no.' — '.$invoice->contact->display_name,
            ])->save();

            $this->journalPoster->clearLines($entry);

            $order = $this->writeArAndRevenueLines($invoice, $entry, 0);

            $order = $this->writeCogsAndIssues($invoice, $entry, $order, $held);
            $this->dropZeroLines($invoice, $entry);

            $entry->refresh();

            if (! $entry->isBalanced()) {
                throw UnbalancedJournalException::from(
                    $entry->totalDebitsCents(),
                    $entry->totalCreditsCents(),
                );
            }

            $this->journalPoster->ensureLineAccountsInCompany($entry);

            // Recompute balances for every touched account (old + new).
            $newAccountIds = $entry->lines->pluck('account_id')->all();
            foreach (array_unique(array_merge($oldAccountIds, $newAccountIds)) as $id) {
                Account::withoutGlobalScopes()->find($id)?->recomputeBalance();
            }

            // Recompute invoice status against the new total. It can't be
            // lower than what receipts already applied (guarded above).
            $this->recomputeStatus($invoice);

            // Bring the payments behind its Payment lines in step with the edit.
            $this->paymentLines->sync($invoice);

            $entry = $entry->fresh();

            $this->auditRecorder->record(
                (int) $invoice->company_id,
                AuditAction::InvoiceReposted,
                $invoice,
                [
                    'invoice_no' => $invoice->invoice_no,
                    'total_cents' => (int) $invoice->total_cents,
                    'journal_before' => $journalBefore,
                    'journal_after' => AccountingAuditRecorder::snapshotJournalEntry($entry),
                ],
                $entry,
            );

            return $entry;
        }));
    }

    /**
     * Void: write reversing JE, mark invoice voided, drop applied receipts.
     */
    public function void(Invoice $invoice, ?CarbonImmutable $voidDate = null): void
    {
        DB::transaction(fn () => AuditMute::silence(function () use ($invoice, $voidDate) {
            $invoice->loadMissing('journalEntry', 'company');

            if (! $invoice->journal_entry_id) {
                throw new RuntimeException(__('Invoice is not posted.'));
            }

            if ($invoice->status === InvoiceStatus::Void) {
                throw new RuntimeException(__('Invoice is already voided.'));
            }

            // The payments taken on the invoice itself go with it (unless one is
            // already on a deposit); payments recorded separately still block.
            $this->paymentLines->void($invoice, $voidDate);
            $invoice->refresh();

            if ($invoice->amount_paid_cents > 0) {
                throw new RuntimeException(__('Cannot void an invoice with applied payments. Unapply receipts first.'));
            }

            $this->stock->undo($invoice->company, $invoice->journalEntry);

            $this->journalPoster->void(
                $invoice->journalEntry,
                $voidDate,
                "Void of invoice {$invoice->invoice_no}",
                $this->stock->correctionLines($invoice->journalEntry),
            );

            $invoice->forceFill([
                'status' => InvoiceStatus::Void,
                'voided_at' => now(),
                'voided_by_user_id' => Auth::id(),
            ])->save();

            // Hours billed on it can be billed again (InvoiceDeletionHandler does
            // the same when it is deleted).
            TimeEntry::withoutGlobalScopes()->where('invoice_id', $invoice->id)->update(['invoice_id' => null]);

            $this->auditRecorder->record(
                (int) $invoice->company_id,
                AuditAction::InvoiceVoided,
                $invoice,
                [
                    'invoice_no' => $invoice->invoice_no,
                    'voided_at' => optional($invoice->voided_at)->format('Y-m-d H:i:s.u'),
                    'journal_entry_id' => (int) $invoice->journal_entry_id,
                ],
                $invoice->journalEntry,
            );
        }));
    }

    /**
     * Write the AR debit and the revenue + tax credits, converting to home cents
     * for foreign invoices and carrying the original foreign amount as a memo.
     *
     * For the home currency the rate is "1", so every conversion is a no-op and
     * this produces byte-identical lines to the pre-multicurrency poster. For a
     * foreign invoice the AR debit is the converted total and the credits are the
     * converted legs; any ±1¢ rounding between the two is plugged onto the
     * largest credit leg so the entry balances exactly in home cents.
     */
    protected function writeArAndRevenueLines(Invoice $invoice, JournalEntry $entry, int $order): int
    {
        $isForeign = $invoice->isForeignCurrency();
        $currency = $isForeign ? mb_strtoupper((string) $invoice->currency_code) : null;
        $rate = $isForeign ? $this->lockRate($invoice) : '1';

        $ar = $this->controlAccounts->resolve($invoice->company, AccountSubtype::AccountsReceivable, $invoice->currency_code);

        $totalForeign = (int) $invoice->total_cents;
        $arHome = Currency::toHomeCents($totalForeign, $rate);

        $entry->lines()->create([
            'account_id' => $ar->id,
            'debit_cents' => $arHome,
            'credit_cents' => 0,
            'memo' => 'AR — '.$invoice->contact->display_name,
            'contact_id' => $invoice->contact_id,
            'line_order' => $order++,
            ...Currency::lineMemo($currency, $rate, $totalForeign, 0),
        ]);

        // A document-level discount posts as its own debit to a "Sales Discounts"
        // contra-revenue account, so gross income stays visible on the P&L. With
        // prices that include tax, what it takes off before tax can be negative
        // (see DocumentDiscount): then it is a credit.
        $discountForeign = (int) $invoice->document_discount_cents;
        $discountHome = Currency::toHomeCents($discountForeign, $rate);

        if ($discountForeign !== 0) {
            $entry->lines()->create([
                'account_id' => $this->salesDiscountsAccount($invoice->company)->id,
                'debit_cents' => max(0, $discountHome),
                'credit_cents' => max(0, -$discountHome),
                'memo' => 'Sales discount',
                'line_order' => $order++,
                ...Currency::lineMemo($currency, $rate, max(0, $discountForeign), max(0, -$discountForeign)),
            ]);
        }

        /** @var list<array{account_id: int, class_id: ?int, location_id: ?int, foreign: int, home: int, memo: ?string}> $legs */
        $legs = [];

        foreach ($this->incomeByAccount($invoice) as $income) {
            $legs[] = ['account_id' => $income['account_id'], 'class_id' => $income['class_id'], 'location_id' => $income['location_id'], 'foreign' => $income['cents'], 'home' => Currency::toHomeCents($income['cents'], $rate), 'memo' => null];
        }

        foreach ($this->taxByAgencyPayableAccount($invoice) as $payableAccountId => $foreignCents) {
            if ($foreignCents === 0) {
                continue;
            }

            // Tax payable is a system/aggregate leg — never dimension-tagged.
            $legs[] = ['account_id' => $payableAccountId, 'class_id' => null, 'location_id' => null, 'foreign' => $foreignCents, 'home' => Currency::toHomeCents($foreignCents, $rate), 'memo' => 'Sales tax'];
        }

        // Credits must balance the AR debit plus the discount.
        $this->applyRoundingPlug($legs, $arHome + $discountHome);

        foreach ($legs as $leg) {
            // A leg that nets negative (a discount or credit line on a
            // contra-revenue account) is a DEBIT to that account, never a
            // negative credit.
            $isDebit = $leg['home'] < 0;

            $entry->lines()->create([
                'account_id' => $leg['account_id'],
                'debit_cents' => $isDebit ? -$leg['home'] : 0,
                'credit_cents' => $isDebit ? 0 : $leg['home'],
                'memo' => $leg['memo'],
                'line_order' => $order++,
                'class_id' => $leg['class_id'],
                'location_id' => $leg['location_id'],
                ...($isDebit
                    ? Currency::lineMemo($currency, $rate, -$leg['foreign'], 0)
                    : Currency::lineMemo($currency, $rate, 0, $leg['foreign'])),
            ]);
        }

        if ($isForeign) {
            $invoice->forceFill(['fx_rate' => $rate, 'home_total_cents' => $arHome])->save();
        }

        return $order;
    }

    /**
     * Lock the invoice's exchange rate: reuse the stored rate if present (so a
     * repost keeps the original rate), else resolve it for the invoice date and
     * persist it on the invoice.
     */
    protected function lockRate(Invoice $invoice): string
    {
        if ($invoice->fx_rate !== null) {
            return (string) $invoice->fx_rate;
        }

        $rate = $this->exchangeRates->rateFor(
            $invoice->company,
            (string) $invoice->currency_code,
            CarbonImmutable::parse($invoice->invoice_date),
        );

        $invoice->forceFill(['fx_rate' => $rate])->save();

        return $rate;
    }

    /**
     * Revenue grouped by the composite (account, class, location) so two lines on
     * the same income account but different dimensions post as separate GL legs.
     * With no dimensions every key collapses to the account, reproducing the
     * pre-dimension grouping byte-for-byte.
     *
     * @return list<array{account_id: int, class_id: ?int, location_id: ?int, cents: int}>
     */
    protected function incomeByAccount(Invoice $invoice): array
    {
        $grouped = [];

        foreach ($invoice->lines as $line) {
            // Subtotal and Payment lines carry no income of their own.
            if (! $line->line_type->postsIncome()) {
                continue;
            }

            $key = $line->account_id.':'.($line->class_id ?? '').':'.($line->location_id ?? '');
            $grouped[$key] ??= [
                'account_id' => (int) $line->account_id,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
                'cents' => 0,
            ];
            $grouped[$key]['cents'] += (int) $line->line_subtotal_cents;
        }

        return array_values($grouped);
    }

    /**
     * @return array<int, int>
     */
    protected function taxByAgencyPayableAccount(Invoice $invoice): array
    {
        $grouped = [];

        // Each line's primary and secondary taxes (e.g. GST + PST) credit their
        // own agency's payable account, shown separately rather than merged.
        foreach ($invoice->lines as $line) {
            $this->addTaxesByPayable($grouped, [
                [$line->taxCode, (int) $line->line_tax_cents],
                [$line->secondaryTaxCode, (int) $line->secondary_tax_cents],
            ]);
        }

        return $grouped;
    }

    protected function recomputeStatus(Invoice $invoice): void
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
     * Consume oldest unapplied customer receipts to pay down this invoice.
     *
     * Creates ReceiptApplication rows and updates the invoice's amount_paid /
     * status. In the home currency the GL is already correct — receipts
     * originally credited AR — so this only retroactively attaches the credit to
     * a specific invoice. A foreign receipt credited AR at its own rate, so its
     * entry is brought in step: AR comes off at the invoice's rate and the
     * difference is a realized exchange gain or loss, as when somebody applies
     * the payment by hand ({@see ReceiptPoster::applyPostedCredit()}). One in a
     * closed period can't change, so its credit stays on account unless the two
     * rates are the same. Only credit in the invoice's currency counts.
     *
     * A payment's credit is what it neither applied nor refunded: credit paid
     * back to the customer is gone and must not pay this invoice too. Refund
     * receipts carry no credit of their own and are skipped. The receipt rows
     * are locked so a refund being recorded at the same moment can't spend the
     * same credit.
     */
    protected function autoApplyCustomerCredits(Invoice $invoice): void
    {
        $balance = (int) $invoice->total_cents - (int) $invoice->amount_paid_cents;
        if ($balance <= 0) {
            return;
        }

        $receipts = CustomerReceipt::query()
            ->where('contact_id', $invoice->contact_id)
            ->where('status', ReceiptStatus::Posted->value)
            ->where('receipt_date', '<=', $invoice->invoice_date)
            ->where('amount_cents', '>', 0)
            ->whereNull('credit_memo_id')
            ->whereNull('refunded_receipt_id')
            ->orderBy('receipt_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->filter(fn (CustomerReceipt $receipt): bool => $this->documentCurrency($receipt) === $this->documentCurrency($invoice));

        if ($receipts->isEmpty()) {
            return;
        }

        $appliedSumByReceipt = ReceiptApplication::query()
            ->whereIn('customer_receipt_id', $receipts->pluck('id'))
            ->groupBy('customer_receipt_id')
            ->selectRaw('customer_receipt_id, SUM(amount_cents) AS applied_cents')
            ->pluck('applied_cents', 'customer_receipt_id');

        $refundedByReceipt = CustomerReceipt::refundedCentsByReceipt($receipts->pluck('id')->all());

        $newlyApplied = 0;

        foreach ($receipts as $receipt) {
            if ($balance <= 0) {
                break;
            }

            $unapplied = (int) $receipt->amount_cents
                - (int) ($appliedSumByReceipt[$receipt->id] ?? 0)
                - ($refundedByReceipt[$receipt->id] ?? 0);
            if ($unapplied <= 0) {
                continue;
            }

            $apply = min($unapplied, $balance);

            if (! $this->receipts->applyPostedCredit($receipt, $invoice, $apply)) {
                continue;
            }

            $balance -= $apply;
            $newlyApplied += $apply;
        }

        if ($newlyApplied === 0) {
            return;
        }

        $invoice->forceFill([
            'amount_paid_cents' => min(
                (int) $invoice->amount_paid_cents + $newlyApplied,
                (int) $invoice->total_cents,
            ),
        ])->save();

        $this->recomputeStatus($invoice);
        $this->contactBalances->creditApplied($invoice);
    }

    private function documentCurrency(Invoice|CustomerReceipt $document): ?string
    {
        return $document->isForeignCurrency() ? mb_strtoupper((string) $document->currency_code) : null;
    }

    /**
     * Before writing any stock movements, verify each tracked-item line can be filled
     * from current on-hand. Throws InsufficientStockException so no JE is created.
     */
    protected function preflightStockCheck(Invoice $invoice, HeldStock $held = new HeldStock): void
    {
        $byItem = [];

        foreach ($invoice->lines as $line) {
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
     * For each tracked-inventory line: record a stock issue (consuming layers / avg
     * cost) and accumulate the cost grouped by (cogs_account, inventory_account)
     * pair. Then write the COGS/Inventory journal lines. Returns the next line_order.
     */
    protected function writeCogsAndIssues(Invoice $invoice, JournalEntry $entry, int $order, HeldStock $held = new HeldStock): int
    {
        $costing = $this->costingFactory->for($invoice->company);
        $byPair = [];

        foreach ($invoice->lines as $line) {
            $item = $line->item;
            if ($item === null || ! $held->covers($line)) {
                continue;
            }
            if ((float) $line->quantity <= 0) {
                continue;
            }

            $accounts = $held->accounts($item, $invoice->company);

            if (! $accounts->cogs || ! $accounts->inventory) {
                throw new RuntimeException(__('Item \':name\' is tracked but missing COGS or Inventory account configuration.', ['name' => $item->name]));
            }

            $ctx = MovementContext::for(
                $invoice->invoice_date,
                Invoice::class,
                $invoice->id,
                $line->id,
                $entry->id,
                "Invoice {$invoice->invoice_no}",
                $accounts,
            );

            $cost = $held->cost($line) ?? $costing->recordIssue($item, (string) $line->quantity, $ctx)['cost_cents'];

            $key = $accounts->cogs.':'.$accounts->inventory.':'.($line->class_id ?? '').':'.($line->location_id ?? '');
            $byPair[$key] ??= ['cogs' => $accounts->cogs, 'inv' => $accounts->inventory, 'class_id' => $line->class_id, 'location_id' => $line->location_id, 'cost' => 0];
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
            ]);
            $entry->lines()->create([
                'account_id' => $pair['inv'],
                'debit_cents' => max(0, -$pair['cost']),
                'credit_cents' => max(0, $pair['cost']),
                'memo' => 'Inventory consumed',
                'line_order' => $order++,
                'class_id' => $pair['class_id'],
                'location_id' => $pair['location_id'],
            ]);
        }

        // What an edit changes the cost of units sold since by.
        foreach ($this->stock->correctionLines($entry) as $line) {
            $entry->lines()->create($line + ['line_order' => $order++]);
        }

        return $order;
    }

    /**
     * The company's "Sales Discounts" contra-revenue account, created on first use
     * if it doesn't exist (an Income-type account that carries a debit balance).
     */
    protected function salesDiscountsAccount(Company $company): Account
    {
        $existing = Account::query()
            ->where('company_id', $company->id)
            ->where('subtype', AccountSubtype::Income->value)
            ->where('name', 'Sales Discounts')
            ->first();

        if ($existing) {
            return $existing;
        }

        return Account::create([
            'company_id' => $company->id,
            'code' => $this->freeAccountCode($company, '4990'),
            'name' => 'Sales Discounts',
            'subtype' => AccountSubtype::Income,
            'type' => AccountSubtype::Income->type(),
            'normal_balance' => AccountSubtype::Income->type()->normalBalance(),
            'is_active' => true,
        ]);
    }

    /**
     * First account code at or after $preferred that this company isn't already using.
     */
    protected function freeAccountCode(Company $company, string $preferred): string
    {
        $code = $preferred;
        $bump = 0;

        while (Account::query()->where('company_id', $company->id)->where('code', $code)->exists()) {
            $code = (string) ((int) $preferred + (++$bump));
        }

        return $code;
    }
}
