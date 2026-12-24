<?php

namespace App\Support\Accounting;

use App\Enums\BillPaymentStatus;
use App\Enums\ReceiptStatus;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\BillPaymentApplication;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\ReceiptApplication;
use App\Services\Reporting\OpenDocumentHistory;
use App\Support\Currency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A document's amounts in the organization's home currency.
 *
 * A foreign-currency document keeps its own currency in every `*_cents` column,
 * while the general ledger, and so every report, is in home-currency cents. Any
 * figure that adds documents up, ranks them, or is set beside a ledger balance
 * goes through here first, or 1,000 US dollars counts as 1,000 Canadian.
 *
 * Amounts convert at the rate locked on the document, rounded as the posters
 * round ({@see Currency::toHomeCents()}). A home-currency document, and a
 * foreign draft that has no rate yet, come back unchanged.
 */
final class HomeCurrency
{
    /**
     * An amount in $currencyCode (null: the home currency) at $rate, home units
     * per 1 unit of it.
     */
    public static function cents(Company $company, int $cents, ?string $currencyCode, mixed $rate): int
    {
        return $rate === null || $company->isHomeCurrency($currencyCode)
            ? $cents
            : Currency::toHomeCents($cents, (string) $rate);
    }

    /**
     * "Amounts in CAD", for a report that adds up documents, which may be in
     * other currencies. Null for an organization that has only its own.
     */
    public static function note(Company $company): ?string
    {
        return $company->isMulticurrencyEnabled()
            ? __('Amounts in :currency', ['currency' => $company->currency_code])
            : null;
    }

    /**
     * One of a document's own amounts, at the document's rate.
     */
    public static function of(Company $company, Model $document, int $cents): int
    {
        return self::cents($company, $cents, self::currencyOf($document), $document->getAttribute('fx_rate'));
    }

    /**
     * What each of these invoices, or each of these bills, still owes in home
     * cents, keyed by its id: the share of the receivable or payable the ledger
     * still holds for it.
     *
     * Every posted payment counts here, whatever its date, as it does on the
     * document itself. A report as of a date asks
     * {@see OpenDocumentHistory::open()} instead.
     *
     * @param  iterable<Invoice>|iterable<Bill>  $documents
     * @return array<int, int>
     */
    public static function openBalances(Company $company, iterable $documents): array
    {
        $balances = [];
        $partPaid = [];

        foreach ($documents as $document) {
            $balances[(int) $document->id] = self::of($company, $document, $document->balanceCents());

            if ($document->settledCents() !== 0 && $document->balanceCents() !== 0 && self::converts($company, $document)) {
                $partPaid[(int) $document->id] = $document;
            }
        }

        $payments = $partPaid === [] ? [] : self::postedPayments(
            reset($partPaid) instanceof Invoice, array_keys($partPaid),
        );

        foreach ($partPaid as $id => $document) {
            $balances[$id] = self::balanceAfter(
                $company, $document, (int) $document->amount_paid_cents, (int) $document->reconciled_cents, $payments[$id] ?? [],
            );
        }

        return $balances;
    }

    /**
     * Whether a document's amounts need converting: it is in another currency,
     * at a rate.
     */
    public static function converts(Company $company, Model $document): bool
    {
        return $document->getAttribute('fx_rate') !== null && ! $company->isHomeCurrency(self::currencyOf($document));
    }

    /**
     * What an invoice or bill still owes in home cents, once $paidCents of it is
     * paid and $closedCents closed without a payment.
     *
     * The ledger converts the document's total and then each payment on its own,
     * so converting the open balance in one go can differ by a cent per payment.
     * This takes the same steps as the posters, so a part-paid foreign document
     * ties to the control account.
     *
     * @param  list<\stdClass>  $payments  the rows of the application table that make up $paidCents
     */
    public static function balanceAfter(Company $company, Invoice|Bill $document, int $paidCents, int $closedCents, array $payments): int
    {
        $total = (int) $document->total_cents;
        $owing = $total - $paidCents - $closedCents;

        // The paid amount is a cache of these payments; where the two
        // disagree, converting the balance is the better answer.
        if ($owing === 0 || array_sum(array_column($payments, 'amount_cents')) !== $paidCents) {
            return self::of($company, $document, $owing);
        }

        $balance = self::of($company, $document, $total) - self::of($company, $document, $closedCents);

        foreach ($payments as $payment) {
            // What the payment's entry cleared, where the payment keeps it.
            $balance -= (int) ($payment->home_amount_cents ?? self::of($company, $document, (int) $payment->amount_cents));
        }

        return $balance;
    }

    /**
     * The total of a payment form's apply table in home cents. The table shows
     * what each invoice or bill owes in its own currency, with what the payment
     * being edited already applies to it added back. That comes back as the home
     * cents the payment's entry cleared, which can differ by a cent from
     * converting the applied amount by itself.
     *
     * @param  iterable<Invoice>|iterable<Bill>  $documents
     * @param  array<int, int>  $shown  document id => the cents shown as owing
     * @param  CustomerReceipt|BillPayment|null  $editing  the payment being edited
     */
    public static function applyTableTotal(Company $company, iterable $documents, array $shown, CustomerReceipt|BillPayment|null $editing = null): int
    {
        $total = 0;
        $balances = self::openBalances($company, $documents);
        $applications = $editing?->applications->groupBy($editing instanceof CustomerReceipt ? 'invoice_id' : 'bill_id');

        foreach ($documents as $document) {
            $addedBack = $shown[$document->id] - $document->balanceCents();
            $total += $balances[$document->id];

            if ($addedBack === 0) {
                continue;
            }

            $applied = $applications?->get($document->id);
            $total += $applied !== null && (int) $applied->sum('amount_cents') === $addedBack
                ? (int) $applied->sum(fn (ReceiptApplication|BillPaymentApplication $application): int => $application->home_amount_cents ?? self::of($company, $document, (int) $application->amount_cents))
                : self::of($company, $document, $addedBack);
        }

        return $total;
    }

    /**
     * The posted payments applied to each invoice, or to each bill. Plain
     * queries, so they read the same in a job or an insight, where no
     * organization is bound.
     *
     * @param  list<int>  $ids
     * @return array<int, list<\stdClass>> document id => its rows of the application table
     */
    private static function postedPayments(bool $invoices, array $ids): array
    {
        $payments = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            $applications = $invoices
                ? DB::table('receipt_applications as a')
                    ->join('customer_receipts as p', 'p.id', '=', 'a.customer_receipt_id')
                    ->where('p.status', ReceiptStatus::Posted->value)
                    ->whereIn('a.invoice_id', $chunk)
                    ->select('a.*', 'a.invoice_id as document_id')
                : DB::table('bill_payment_applications as a')
                    ->join('bill_payments as p', 'p.id', '=', 'a.bill_payment_id')
                    ->where('p.status', BillPaymentStatus::Posted->value)
                    ->whereIn('a.bill_id', $chunk)
                    ->select('a.*', 'a.bill_id as document_id');

            foreach ($applications->whereNull('p.deleted_at')->get() as $row) {
                $payments[(int) $row->document_id][] = $row;
            }
        }

        return $payments;
    }

    /**
     * A cheque, deposit or expense is in the currency of its bank or card
     * account; every other document names its own.
     */
    private static function currencyOf(Model $document): ?string
    {
        return match (true) {
            $document instanceof Cheque, $document instanceof Deposit => $document->bankAccount?->currency_code,
            $document instanceof Expense => $document->paymentAccount?->currency_code,
            default => $document->getAttribute('currency_code'),
        };
    }
}
