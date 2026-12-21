<?php

namespace App\Services\Sales;

use App\Enums\AccountSubtype;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a customer still has to pay: their open invoices, less the credit on
 * their account (credit memos, payments not applied to an invoice, other credits
 * in the ledger). Credit stays off the invoices until somebody applies it, so an
 * invoice's own balance can be more than its customer owes. Anything that asks
 * a customer for money asks for this instead: the portal, its card payment and
 * the payment reminders.
 *
 * The credit is the gap between the open invoices and the customer's balance in
 * Accounts Receivable, as on the aging reports and statements. Each currency
 * stands alone, in its own cents: credit in one never pays an invoice in another.
 *
 * Filters company_id itself: the reminder run and the portal ask without
 * relying on which organization is bound.
 */
class CustomerAmountDue
{
    /**
     * What one customer owes, per currency of their open invoices, the home
     * currency first. Empty when no invoice is open.
     *
     * @return array<string, array{open: int, credit: int, due: int}>
     */
    public function totals(Company $company, Contact $customer): array
    {
        $totals = [];

        foreach ($this->openInvoices($company, [(int) $customer->id]) as $invoice) {
            $code = $company->currencyCodeFor($invoice->currency_code);
            $totals[$code] ??= ['open' => 0, 'credit' => 0, 'due' => 0];
            $totals[$code]['open'] += $invoice->balanceCents();
        }

        $ledger = $this->ledgerBalances($company, [(int) $customer->id])[$customer->id] ?? [];

        foreach ($totals as $code => $total) {
            $due = $this->due($total['open'], $ledger[$code] ?? null);
            $totals[$code] = ['open' => $total['open'], 'credit' => $total['open'] - $due, 'due' => $due];
        }

        $home = $company->currencyCodeFor(null);

        return isset($totals[$home]) ? [$home => $totals[$home]] + $totals : $totals;
    }

    /**
     * What is left to pay on each open invoice of these customers once their
     * credit has gone to the oldest ones first. The amounts of one customer add
     * up to what they owe in that currency, so 0 means credit covers the invoice.
     *
     * @param  list<int>  $contactIds
     * @return array<int, int> invoice id => cents, in the invoice's currency
     */
    public function byInvoice(Company $company, array $contactIds): array
    {
        $ledger = $this->ledgerBalances($company, $contactIds);
        $left = [];

        $accounts = $this->openInvoices($company, $contactIds)
            ->groupBy(fn (Invoice $invoice): string => $invoice->contact_id.'|'.$company->currencyCodeFor($invoice->currency_code));

        foreach ($accounts as $key => $invoices) {
            [$contactId, $code] = explode('|', (string) $key);
            $open = (int) $invoices->sum(fn (Invoice $invoice): int => $invoice->balanceCents());
            $credit = $open - $this->due($open, $ledger[(int) $contactId][$code] ?? null);

            foreach ($invoices as $invoice) {
                $covered = min($credit, $invoice->balanceCents());
                $credit -= $covered;
                $left[$invoice->id] = $invoice->balanceCents() - $covered;
            }
        }

        return $left;
    }

    /**
     * @param  list<int>  $contactIds
     * @return Collection<int, Invoice> oldest due first
     */
    public function openInvoices(Company $company, array $contactIds): Collection
    {
        return Invoice::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereIn('contact_id', $contactIds)
            ->openWithBalance()
            ->orderBy('due_date')
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Never more than the invoices ask for, nor than the ledger says is owed. A
     * customer with no receivables in the ledger at all (an import that named
     * nobody) owes what the invoices say, as on the aging reports.
     */
    private function due(int $open, ?int $ledger): int
    {
        return $ledger === null ? $open : max(0, min($open, $ledger));
    }

    /**
     * Each customer's balance in Accounts Receivable, per currency: home cents on
     * the home-currency accounts, foreign cents on a foreign currency's own one.
     *
     * @param  list<int>  $contactIds
     * @return array<int, array<string, int>>
     */
    private function ledgerBalances(Company $company, array $contactIds): array
    {
        $rows = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->where('je.company_id', $company->id)
            ->where('je.is_posted', true)
            ->where('a.subtype', AccountSubtype::AccountsReceivable->value)
            ->whereIn('jl.contact_id', $contactIds)
            ->groupBy('jl.contact_id', 'a.currency_code')
            ->select('jl.contact_id', 'a.currency_code')
            ->selectRaw('SUM(jl.debit_cents - jl.credit_cents) as home_cents')
            ->selectRaw('SUM(COALESCE(jl.foreign_debit_cents, 0) - COALESCE(jl.foreign_credit_cents, 0)) as foreign_cents')
            ->get();

        $balances = [];

        foreach ($rows as $row) {
            $code = $company->currencyCodeFor($row->currency_code);
            $cents = (int) ($company->isHomeCurrency($row->currency_code) ? $row->home_cents : $row->foreign_cents);
            $balances[(int) $row->contact_id][$code] = ($balances[(int) $row->contact_id][$code] ?? 0) + $cents;
        }

        return $balances;
    }
}
