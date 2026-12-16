<?php

namespace App\Services\Banking\Import;

use App\Actions\Banking\RecordStatementLine;
use App\Enums\AccountSubtype;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\Posting\ReceiptPoster;
use App\Support\Banking\ExactSumSubset;
use Illuminate\Support\Collection;

/**
 * Finds the open invoice(s) money coming into a bank account appears to pay:
 * the customer's invoice whose balance equals the amount, else the set of their
 * open invoices that adds up to it. The counterpart of {@see OpenBillMatcher}.
 *
 * Suggest-only. {@see RecordStatementLine} records the customer payment and
 * checks the choice again through {@see assertApplicable()} and the receipt's
 * own rules ({@see ReceiptPoster::ensureApplicationsPayable()}), because an
 * invoice may have been paid since the offer was made.
 *
 * Only a bank account takes customer payments, as on the Receive payment form,
 * so money into a credit card is never offered an invoice.
 */
final class OpenInvoiceMatcher
{
    /**
     * Open invoices whose balance equals the line's amount, for many lines in
     * one query. A line's customer is taken from $contactIdByLine when given,
     * else its suggested_contact_id; lines with no customer are matched across
     * every customer only when $allowCompanyWide is set.
     *
     * @param  Collection<int, BankStatementLine>  $lines
     * @param  array<int, int|null>  $contactIdByLine
     * @return array<int, Collection<int, Invoice>> keyed by line id; only lines with at least one candidate
     */
    public function forLines(Collection $lines, array $contactIdByLine = [], bool $allowCompanyWide = false): array
    {
        $inflows = $lines->filter(fn (BankStatementLine $line): bool => $line->isInflow())->values();

        if ($inflows->isEmpty()) {
            return [];
        }

        $customerOf = fn (BankStatementLine $line): ?int => array_key_exists($line->id, $contactIdByLine)
            ? $contactIdByLine[$line->id]
            : ($line->suggested_contact_id !== null ? (int) $line->suggested_contact_id : null);

        $contactIds = $inflows->map($customerOf)->filter()->unique()->values();

        if ($contactIds->isEmpty() && ! $allowCompanyWide) {
            return [];
        }

        $companyId = (int) $inflows->first()->company_id;

        $invoices = Invoice::query()
            ->where('company_id', $companyId)
            ->openWithBalance()
            ->when(! $allowCompanyWide, fn ($q) => $q->whereIn('contact_id', $contactIds))
            ->with('contact:id,display_name')
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();

        if ($invoices->isEmpty()) {
            return [];
        }

        $company = Company::query()->findOrFail($companyId);
        $accounts = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('id', $inflows->pluck('account_id')->unique()->all())
            ->get()
            ->keyBy('id');
        $byBalance = $invoices->groupBy(fn (Invoice $invoice): int => $invoice->balanceCents());

        $result = [];

        foreach ($inflows as $line) {
            $contactId = $customerOf($line);
            $account = $accounts->get($line->account_id);

            if ($account === null || ! $this->takesPayments($account) || ($contactId === null && ! $allowCompanyWide)) {
                continue;
            }

            $matches = $byBalance->get((int) $line->amount_cents, collect())
                ->filter(fn (Invoice $invoice): bool => ($contactId === null || (int) $invoice->contact_id === $contactId)
                    && $this->currencyCompatible($company, $account, $invoice))
                ->values();

            if ($matches->isNotEmpty()) {
                $result[$line->id] = $matches;
            }
        }

        return $result;
    }

    /**
     * Every open invoice of the customer's this line could pay, oldest due first.
     *
     * @return Collection<int, Invoice>
     */
    public function openInvoicesFor(BankStatementLine $line, int $contactId): Collection
    {
        /** @var Account $account */
        $account = $line->account()->firstOrFail();

        if (! $line->isInflow() || ! $this->takesPayments($account)) {
            return collect();
        }

        $company = $account->company;

        return Invoice::query()
            ->where('company_id', $line->company_id)
            ->where('contact_id', $contactId)
            ->openWithBalance()
            ->orderBy('due_date')
            ->orderBy('id')
            ->get()
            ->filter(fn (Invoice $invoice): bool => $this->currencyCompatible($company, $account, $invoice))
            ->values();
    }

    /**
     * What to pre-fill for a known customer: their one invoice of exactly this
     * amount, else the set of their invoices that adds up to it. Null when
     * nothing fits or it is ambiguous.
     *
     * @return list<array{invoice_id: int, amount_cents: int}>|null
     */
    public function allocationFor(BankStatementLine $line, int $contactId): ?array
    {
        $invoices = $this->openInvoicesFor($line, $contactId);
        $amount = (int) $line->amount_cents;
        $exact = $invoices->filter(fn (Invoice $invoice): bool => $invoice->balanceCents() === $amount)->values();

        if ($exact->isNotEmpty()) {
            return $exact->count() === 1 ? [$this->inFull($exact->first())] : null;
        }

        $picked = ExactSumSubset::pick(
            $invoices->map(fn (Invoice $invoice): int => $invoice->balanceCents())->values()->all(),
            $amount,
        );

        return $picked === null
            ? null
            : array_map(fn (int $i): array => $this->inFull($invoices[$i]), $picked);
    }

    /**
     * @return array{invoice_id: int, amount_cents: int}
     */
    public function inFull(Invoice $invoice): array
    {
        return ['invoice_id' => (int) $invoice->id, 'amount_cents' => $invoice->balanceCents()];
    }

    /**
     * Re-check, when recording, what the receipt's own rules don't know about:
     * that this line can be a customer payment for these invoices. The receipt
     * then checks customer, status and open balance under row locks.
     *
     * @param  list<array{invoice_id: int, amount_cents: int}>  $allocations
     *
     * @throws PostingValidationException
     */
    public function assertApplicable(BankStatementLine $line, array $allocations): void
    {
        if (! $line->isInflow()) {
            throw new PostingValidationException(__('An invoice can only be paid by money coming in.'));
        }

        /** @var Account $account */
        $account = $line->account()->firstOrFail();

        if (! $this->takesPayments($account)) {
            throw new PostingValidationException(__('A customer payment has to go into a bank account.'));
        }

        if (array_sum(array_column($allocations, 'amount_cents')) > (int) $line->amount_cents) {
            throw new PostingValidationException(__('The amounts applied can’t come to more than the transaction.'));
        }

        $company = $account->company;
        $invoices = Invoice::query()
            ->where('company_id', $line->company_id)
            ->whereKey(array_column($allocations, 'invoice_id'))
            ->get();

        foreach ($invoices as $invoice) {
            if (! $this->currencyCompatible($company, $account, $invoice)) {
                throw new PostingValidationException(__('Invoice :no and the bank account use different currencies. Record the payment with Receive payment instead.', ['no' => $invoice->invoice_no]));
            }
        }
    }

    private function takesPayments(Account $account): bool
    {
        return $account->getAttribute('subtype') === AccountSubtype::Bank;
    }

    private function currencyCompatible(Company $company, Account $account, Invoice $invoice): bool
    {
        $home = mb_strtoupper((string) $company->currency_code);

        return mb_strtoupper((string) ($account->currency_code ?: $home)) === mb_strtoupper((string) ($invoice->currency_code ?: $home));
    }
}
