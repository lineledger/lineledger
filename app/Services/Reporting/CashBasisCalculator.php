<?php

namespace App\Services\Reporting;

use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\BillPaymentStatus;
use App\Enums\NormalBalance;
use App\Enums\ReceiptStatus;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Invoice;
use App\Support\Reporting\DateBounds;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Cash-basis P&L activity: income and expense are recognized when a document is
 * settled, not when it is issued (the QuickBooks cash-basis model).
 *
 * Composition, per account over a period:
 *
 * 1. Cash-natured GL activity — every posted income/expense journal line
 *    EXCEPT income-type lines on Invoice-sourced entries and expense-type
 *    lines on Bill-sourced entries (and their void reversals). What remains —
 *    cheques, deposits, receipts' FX gain/loss, payroll, manual journal
 *    entries, credit memos, vendor credits, invoices for 0.00 (nothing to
 *    pay, so settled when issued) and invoice-sourced COGS — is already
 *    cash-timed. COGS deliberately stays at sale date: inventory is
 *    the standard exception to cash accounting (QBO does the same).
 *
 * 2. The settled share of the lines step 1 leaves out, read back from the same
 *    journal entries. They hold what the document really posted: home-currency
 *    cents at its locked rate, a whole-document discount, the tax a purchase
 *    can't claim back. Tax collected is a liability under either basis and is
 *    never in them. A document is settled by the payments applied to it, at the
 *    payment's date, and by the balance "Close ledger-settled" closed on it
 *    against a credit memo, vendor credit or write-off, which step 1 already
 *    counted; without that share the credit would be counted twice.
 *
 * Each share is taken from the running total settled before and through the
 * period, so the rounded shares add up to exactly what the document posted, and
 * once every document is settled both bases report the same net income.
 *
 * Known limits: a credit memo or vendor credit is recognized at its own date
 * even before it is used; unapplied receipt/payment amounts are not
 * income/expense (no QBO-style "Unapplied cash payment income" synthetic row);
 * an invoice line coded to an expense account is recognized at the invoice date.
 */
class CashBasisCalculator
{
    public function __construct(protected OpenDocumentHistory $history) {}

    /**
     * Cash-basis activity per account (natural sign, cents) — a drop-in
     * replacement for looping ReportCalculator::periodChange() on the
     * income statement.
     *
     * @return array<int, int> account_id => cents
     */
    public function periodChangesByAccount(
        Company $company,
        CarbonInterface $start,
        CarbonInterface $end,
        ?int $classId = null,
        ?int $locationId = null,
        ?int $fundId = null,
    ): array {
        $map = $this->cashNaturalGlActivity($company, $start, $end, $classId, $locationId, $fundId);

        foreach (['ar', 'ap'] as $kind) {
            $this->addSettledShares($map, $company, $kind, $start, $end, $classId, $locationId, $fundId);
        }

        return $map;
    }

    /**
     * Step 1: posted income/expense journal lines that are already cash-timed.
     * A void reversal carries source_type = null and reverses_entry_id, so the
     * effective source is COALESCE(entry source, reversed entry's source) —
     * otherwise voiding an excluded invoice would leave half the pair behind.
     *
     * @return array<int, int>
     */
    private function cashNaturalGlActivity(
        Company $company,
        CarbonInterface $start,
        CarbonInterface $end,
        ?int $classId,
        ?int $locationId,
        ?int $fundId,
    ): array {
        $rows = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->leftJoin('journal_entries as rev', 'rev.id', '=', 'je.reverses_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->where('je.company_id', $company->id)
            ->where('jl.is_posted', true)
            ->whereBetween('jl.entry_date', DateBounds::between($start, $end))
            ->whereIn('a.type', [AccountType::Income->value, AccountType::Expense->value])
            // The trailing '' keeps the comparison two-valued: a manual entry
            // has no source at all, and NOT (… AND NULL) would drop the row.
            ->where(fn ($q) => $q
                ->whereRaw("NOT (a.type = ? AND COALESCE(je.source_type, rev.source_type, '') = ?)", [
                    AccountType::Income->value, Invoice::class,
                ])
                // An invoice for 0.00 is settled as it is issued and never gets
                // a payment to recognize it by, so its own date stands. Its entry
                // has no receivable. One that does was posted for an amount, and
                // an edit to 0.00 that never reposted is not cash.
                ->orWhere(fn ($q) => $q
                    ->whereExists(fn ($invoice) => $invoice->from('invoices as i')
                        ->whereRaw('i.id = COALESCE(je.source_id, rev.source_id)')
                        ->where('i.total_cents', 0))
                    ->whereNotExists(fn ($owed) => $owed->from('journal_lines as ar')
                        ->join('accounts as ara', 'ara.id', '=', 'ar.account_id')
                        ->whereColumn('ar.journal_entry_id', 'je.id')
                        ->where('ara.subtype', AccountSubtype::AccountsReceivable->value))))
            ->whereRaw("NOT (a.type = ? AND COALESCE(je.source_type, rev.source_type, '') = ?)", [
                AccountType::Expense->value, Bill::class,
            ])
            ->when($classId !== null, fn ($q) => $q->where('jl.class_id', $classId))
            ->when($locationId !== null, fn ($q) => $q->where('jl.location_id', $locationId))
            ->when($fundId !== null, fn ($q) => $q->where('jl.fund_id', $fundId))
            ->groupBy('jl.account_id', 'a.normal_balance')
            ->selectRaw('jl.account_id AS account_id, a.normal_balance AS normal_balance, COALESCE(SUM(jl.debit_cents - jl.credit_cents), 0) AS signed_total')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->account_id] = $this->natural($row);
        }

        return $map;
    }

    /**
     * Step 2: add the share of each invoice's income ('ar') or bill's expense
     * ('ap') that was settled during the period.
     *
     * @param  array<int, int>  $map
     * @param  'ar'|'ap'  $kind
     */
    private function addSettledShares(
        array &$map,
        Company $company,
        string $kind,
        CarbonInterface $start,
        CarbonInterface $end,
        ?int $classId,
        ?int $locationId,
        ?int $fundId,
    ): void {
        $settled = $this->settledDuring($company, $kind, $start, $end);

        foreach (array_chunk($settled, 500, preserve_keys: true) as $chunk) {
            $totals = DB::table($kind === 'ar' ? 'invoices' : 'bills')
                ->where('company_id', $company->id)
                ->whereIn('id', array_keys($chunk))
                ->pluck('total_cents', 'id');

            $lines = DB::table('journal_lines as jl')
                ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
                ->join('accounts as a', 'a.id', '=', 'jl.account_id')
                ->where('je.company_id', $company->id)
                ->where('jl.is_posted', true)
                ->where('je.source_type', $kind === 'ar' ? Invoice::class : Bill::class)
                ->whereIn('je.source_id', array_keys($chunk))
                ->where('a.type', $kind === 'ar' ? AccountType::Income->value : AccountType::Expense->value)
                ->when($classId !== null, fn ($q) => $q->where('jl.class_id', $classId))
                ->when($locationId !== null, fn ($q) => $q->where('jl.location_id', $locationId))
                ->when($fundId !== null, fn ($q) => $q->where('jl.fund_id', $fundId))
                ->groupBy('je.source_id', 'jl.account_id', 'a.normal_balance')
                ->selectRaw('je.source_id AS document_id, jl.account_id AS account_id, a.normal_balance AS normal_balance, COALESCE(SUM(jl.debit_cents - jl.credit_cents), 0) AS signed_total')
                ->get();

            foreach ($lines as $line) {
                $total = (int) ($totals[$line->document_id] ?? 0);

                if ($total <= 0) {
                    continue;
                }

                [$before, $through] = $chunk[(int) $line->document_id];
                $posted = $this->natural($line);

                $map[(int) $line->account_id] = ($map[(int) $line->account_id] ?? 0)
                    + $this->share($posted, $through, $total)
                    - $this->share($posted, $before, $total);
            }
        }
    }

    /**
     * What had been settled on each document before the period and by its end, in
     * cents of the document's currency, for those where the two differ.
     *
     * @param  'ar'|'ap'  $kind
     * @return array<int, array{0: int, 1: int}>
     */
    private function settledDuring(Company $company, string $kind, CarbonInterface $start, CarbonInterface $end): array
    {
        [$applications, $documentKey, $payments, $paymentKey, $paymentDate, $posted] = $kind === 'ar'
            ? ['receipt_applications', 'invoice_id', 'customer_receipts', 'customer_receipt_id', 'receipt_date', ReceiptStatus::Posted->value]
            : ['bill_payment_applications', 'bill_id', 'bill_payments', 'bill_payment_id', 'payment_date', BillPaymentStatus::Posted->value];

        $settled = DB::table("{$applications} as a")
            ->join("{$payments} as p", 'p.id', '=', "a.{$paymentKey}")
            ->where('p.company_id', $company->id)
            ->where('p.status', $posted)
            ->where("p.{$paymentDate}", '<=', DateBounds::through($end))
            ->groupBy("a.{$documentKey}")
            ->selectRaw(
                "a.{$documentKey} AS document_id, SUM(CASE WHEN p.{$paymentDate} < ? THEN a.amount_cents ELSE 0 END) AS before_cents, SUM(a.amount_cents) AS through_cents",
                [DateBounds::from($start)],
            )
            ->get()
            ->mapWithKeys(fn ($row): array => [(int) $row->document_id => [(int) $row->before_cents, (int) $row->through_cents]])
            ->all();

        $hasCloses = DB::table($kind === 'ar' ? 'invoices' : 'bills')
            ->where('company_id', $company->id)
            ->where('reconciled_cents', '>', 0)
            ->exists();

        if ($hasCloses) {
            $dayBefore = CarbonImmutable::parse($start->toDateString())->subDay();

            foreach ([$this->history->closedByDocument($company, $kind, $dayBefore), $this->history->closedByDocument($company, $kind, $end)] as $index => $closed) {
                foreach ($closed as $documentId => $cents) {
                    $settled[$documentId] ??= [0, 0];
                    $settled[$documentId][$index] += $cents;
                }
            }
        }

        return array_filter($settled, fn (array $cents): bool => $cents[0] !== $cents[1]);
    }

    /**
     * The part of an amount that a settled part of the total stands for, rounded
     * to the cent; all of it once the whole total is settled.
     */
    private function share(int $amount, int $settled, int $total): int
    {
        if ($settled >= $total) {
            return $amount;
        }

        $share = bcdiv(bcmul((string) $amount, (string) max(0, $settled)), (string) $total, 8);

        return (int) bcadd($share, $amount < 0 ? '-0.5' : '0.5', 0);
    }

    /**
     * A summed (debit − credit) row in its account's natural sign.
     */
    private function natural(\stdClass $row): int
    {
        $signed = (int) $row->signed_total;

        return $row->normal_balance === NormalBalance::Debit->value ? $signed : -$signed;
    }
}
