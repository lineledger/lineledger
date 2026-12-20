<?php

namespace App\Support\Accounting;

use App\Enums\BillPaymentStatus;
use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\Posting\DocumentCurrencyGuard;
use App\Support\Currency;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Narrows a query to what is in the currency its customer or vendor uses, the
 * only one their documents and their credit can be held against each other in.
 * A document an earlier release left in another currency
 * ({@see DocumentCurrencyGuard}) is neither closed by that credit nor takes any.
 *
 * Earlier releases could also apply a payment to a document in another currency,
 * and close one against credit in another. Each was counted cent for cent, so the
 * contact's ledger and their documents no longer show the same money: what
 * {@see settledAcross()} gives puts it back on the ledger's side.
 */
final class ContactCurrency
{
    /**
     * @template TDocument of Invoice|Bill
     *
     * @param  EloquentBuilder<TDocument>  $documents
     * @return EloquentBuilder<TDocument>
     */
    public static function documents(EloquentBuilder $documents, Company $company): EloquentBuilder
    {
        $table = $documents->getModel()->getTable();
        $home = mb_strtoupper((string) $company->currency_code);

        return $documents->whereExists(fn (Builder $contact) => $contact->selectRaw('1')
            ->from('contacts as payee')
            ->whereColumn('payee.id', $table.'.contact_id')
            ->whereRaw("COALESCE(NULLIF(payee.currency_code, ''), ?) = COALESCE(NULLIF({$table}.currency_code, ''), ?)", [$home, $home]));
    }

    /**
     * What payments applied across currencies do to a customer's or vendor's
     * balance in their own currency, as their documents count it: positive for
     * what the ledger has to add to what it says they owe. A payment in their
     * currency took money off their ledger for a document left out of it; one in
     * another currency paid a document of theirs without touching their ledger.
     * Only payments to their own documents count: one applied to someone else's
     * is out of both sides' figures as it always was.
     *
     * With $closes, what a document in another currency was closed for counts as
     * credit it used, as it did then: for a home-currency contact at the larger of
     * its own amount and its home value. It may have used credit in the other
     * currency instead, so it is only for not closing too much: counted when
     * looking for credit that is gone, a document closed correctly would open.
     *
     * @param  string  $role  ControlAccountRoles::CUSTOMER or VENDOR
     * @param  list<int>  $contactIds
     * @param  ?CarbonInterface  $asOf  the ledger's date: a payment in their currency counts only if dated then or before; null for all
     * @return array<int, array{unit: 'home'|'foreign', cents: int}> contact id => cents, in their currency
     */
    public static function settledAcross(Company $company, string $role, array $contactIds, ?CarbonInterface $asOf = null, bool $closes = false): array
    {
        if ($contactIds === []) {
            return [];
        }

        $home = mb_strtoupper((string) $company->currency_code);
        $currency = fn (string $column): string => "COALESCE(NULLIF({$column}, ''), ?)";
        [$own, $paid, $of] = [$currency('payee.currency_code'), $currency('payment.currency_code'), $currency('document.currency_code')];
        $sale = $role === ControlAccountRoles::CUSTOMER;
        $counted = $sale
            ? [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value, InvoiceStatus::Paid->value]
            : [BillStatus::Posted->value, BillStatus::Partial->value, BillStatus::Paid->value];

        $applied = DB::table(($sale ? 'receipt_applications' : 'bill_payment_applications').' as applied')
            ->join(($sale ? 'customer_receipts' : 'bill_payments').' as payment', 'payment.id', '=', 'applied.'.($sale ? 'customer_receipt_id' : 'bill_payment_id'))
            ->join(($sale ? 'invoices' : 'bills').' as document', 'document.id', '=', 'applied.'.($sale ? 'invoice_id' : 'bill_id'))
            ->join('contacts as payee', 'payee.id', '=', 'payment.contact_id')
            ->where('payment.company_id', $company->id)
            ->where('payment.status', ($sale ? ReceiptStatus::Posted : BillPaymentStatus::Posted)->value)
            ->whereNull('payment.deleted_at')
            ->when(! $sale, fn (Builder $query) => $query->where('payment.payment_type', BillType::Vendor->value))
            ->whereIntegerInRaw('payment.contact_id', $contactIds)
            ->whereColumn('document.contact_id', 'payment.contact_id')
            ->when($asOf !== null, fn (Builder $query) => $query->where(fn (Builder $dated) => $dated
                ->where('payment.'.($sale ? 'receipt_date' : 'payment_date'), '<=', $asOf?->toDateString())
                ->orWhereRaw("{$paid} <> {$own}", [$home, $home])))
            ->whereRaw("({$paid} = {$own}) <> ({$of} = {$own})", [$home, $home, $home, $home])
            // What paid one of their documents counts only if that document does.
            ->where(fn (Builder $query) => $query->whereRaw("{$paid} = {$own}", [$home, $home])
                ->orWhere(fn (Builder $document) => $document->whereIn('document.status', $counted)->whereNull('document.deleted_at')))
            ->groupBy('payment.contact_id', 'payee.currency_code')
            ->selectRaw("payment.contact_id as contact_id, payee.currency_code as currency_code, SUM(CASE WHEN {$paid} = {$own} THEN applied.amount_cents ELSE -applied.amount_cents END) as cents", [$home, $home])
            ->get();

        $closed = ! $closes ? collect() : DB::table(($sale ? 'invoices' : 'bills').' as document')
            ->join('contacts as payee', 'payee.id', '=', 'document.contact_id')
            ->where('document.company_id', $company->id)
            ->whereIn('document.status', $counted)
            ->whereNull('document.deleted_at')
            ->when(! $sale, fn (Builder $query) => $query->where('document.bill_type', BillType::Vendor->value))
            ->whereIntegerInRaw('document.contact_id', $contactIds)
            ->where('document.reconciled_cents', '>', 0)
            ->whereRaw("{$of} <> {$own}", [$home, $home])
            ->get(['document.contact_id', 'payee.currency_code', 'document.reconciled_cents', 'document.total_cents', 'document.amount_paid_cents', 'document.fx_rate'])
            ->map(function (object $document) use ($company): object {
                // currency_code is the contact's: a home-currency contact's credit is in home cents.
                $cents = min((int) $document->reconciled_cents, (int) $document->total_cents - (int) $document->amount_paid_cents);
                $atHome = $company->isHomeCurrency($document->currency_code) && filled($document->fx_rate)
                    ? Currency::toHomeCents($cents, (string) $document->fx_rate)
                    : $cents;

                return (object) ['contact_id' => $document->contact_id, 'currency_code' => $document->currency_code, 'cents' => max($cents, $atHome)];
            });

        $settled = [];

        foreach ($applied->concat($closed) as $row) {
            $total = ($settled[(int) $row->contact_id]['cents'] ?? 0) + (int) $row->cents;
            $settled[(int) $row->contact_id] = [
                'unit' => $company->isHomeCurrency($row->currency_code) ? 'home' : 'foreign',
                'cents' => $total,
            ];
        }

        return $settled;
    }

    /**
     * Lines on A/R and A/P control accounts: for a home-currency contact those on
     * a home-currency account, for a foreign one those with an amount in their
     * currency.
     *
     * @param  string  $table  the journal_lines table, as the query names it
     */
    public static function controlLines(Builder $lines, Company $company, string $table = 'journal_lines'): Builder
    {
        $home = mb_strtoupper((string) $company->currency_code);

        return $lines->whereExists(fn (Builder $contact) => $contact->selectRaw('1')
            ->from('contacts as payee')
            ->crossJoin('accounts as control')
            ->whereColumn('payee.id', $table.'.contact_id')
            ->whereColumn('control.id', $table.'.account_id')
            ->where(fn (Builder $currency) => $currency
                ->whereColumn($table.'.currency_code', 'payee.currency_code')
                ->orWhereRaw("COALESCE(NULLIF(payee.currency_code, ''), ?) = ? AND COALESCE(NULLIF(control.currency_code, ''), ?) = ?", [$home, $home, $home, $home])));
    }
}
