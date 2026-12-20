<?php

namespace App\Services\Reporting;

use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\BillPaymentStatus;
use App\Enums\BillStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Services\Posting\InvoiceReconciler;
use App\Support\Accounting\HomeCurrency;
use App\Support\Reporting\DateBounds;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Invoices and vendor bills as they stood at the end of a past day.
 *
 * A document's status and paid amount are today's. A report as of an earlier
 * date needs what was still owed then, so this takes today's figures and undoes
 * what came later:
 *
 * - a payment dated after the day had not been made yet, and one voided since
 *   still counted (the ledger carries it until the date of its reversal);
 * - a document voided since was still owed until the date of its reversal;
 * - a balance closed with "Close ledger-settled" ({@see InvoiceReconciler})
 *   carries no date of its own. The audit trail says how much of it was closed
 *   by that day; whatever was closed or re-opened later counts only as far as
 *   the ledger had settled it by then, so a customer's open invoices never add
 *   up to less than the ledger says they owed.
 *
 * For today it gives the documents' own balances. Amounts are in each
 * document's currency; `home` has them in home currency, at the document's
 * locked rate and to the cent the ledger holds for it that day. Every query
 * names the company, because statements are also built in queued mail, where no
 * company is bound.
 *
 * @phpstan-type Standing array{document: Invoice|Bill, paid: int, closed: int, balance: int}
 * @phpstan-type OpenDocument array{document: Invoice|Bill, paid: int, closed: int, balance: int, home: array{total: int, paid: int, balance: int}}
 */
class OpenDocumentHistory
{
    /**
     * Documents with a balance owing at the end of $asOf.
     *
     * @param  'ar'|'ap'  $kind
     * @param  (Closure(EloquentBuilder<Invoice>|EloquentBuilder<Bill>): mixed)|null  $constrain  narrows, orders or eager-loads
     * @return list<OpenDocument>
     */
    public function open(Company $company, string $kind, CarbonInterface $asOf, ?Closure $constrain = null): array
    {
        $open = array_filter(
            $this->standing($company, $kind, $asOf, $constrain),
            fn (array $row): bool => $row['balance'] > 0,
        );

        $partPaid = array_filter($open, fn (array $row): bool => $row['paid'] > 0 && HomeCurrency::converts($company, $row['document']));
        $payments = $this->paymentsInForce($company, $kind, DateBounds::through($asOf), array_map(fn (array $row): int => (int) $row['document']->id, $partPaid));

        return array_values(array_map(function (array $row) use ($company, $payments): array {
            $document = $row['document'];
            $total = HomeCurrency::of($company, $document, (int) $document->total_cents);
            $balance = HomeCurrency::balanceAfter($company, $document, $row['paid'], $row['closed'], $payments[(int) $document->id] ?? []);

            return [...$row, 'home' => [
                'total' => $total,
                // The rest of the total, less what was closed without a
                // payment, so that the three agree.
                'paid' => $total - $balance - HomeCurrency::of($company, $document, $row['closed']),
                'balance' => $balance,
            ]];
        }, $open));
    }

    /**
     * What "Close ledger-settled" had closed on each live document by the end of
     * $asOf, as document id => cents.
     *
     * @param  'ar'|'ap'  $kind
     * @return array<int, int>
     */
    public function closedByDocument(Company $company, string $kind, CarbonInterface $asOf): array
    {
        $closed = [];

        foreach ($this->standing($company, $kind, $asOf, withClosed: true) as $row) {
            if ($row['closed'] > 0 && ! in_array($row['document']->status, [InvoiceStatus::Void, BillStatus::Void], true)) {
                $closed[(int) $row['document']->id] = $row['closed'];
            }
        }

        return $closed;
    }

    /**
     * @param  'ar'|'ap'  $kind
     * @return list<Standing>
     */
    private function standing(Company $company, string $kind, CarbonInterface $asOf, ?Closure $constrain = null, bool $withClosed = false): array
    {
        $map = $this->map($kind);
        $through = DateBounds::through($asOf);

        $paidLater = $this->applications($company, $map)
            ->where('p.status', $map['payment_posted'])
            ->where("p.{$map['payment_date']}", '>', $through);

        $paidLaterCents = $this->sumByDocument(clone $paidLater, $map);
        $closedLater = $this->closedAfter($company, $map, $asOf);

        // Nothing was voided after today, so today's report skips looking.
        $voidsLater = DB::table('journal_entries')
            ->where('company_id', $company->id)
            ->where('entry_date', '>', $through)
            ->whereNotNull('reverses_entry_id')
            ->exists();

        $voidedLaterCents = ! $voidsLater ? [] : $this->sumByDocument(
            $this->reversedAfter($this->applications($company, $map), 'p', $through)
                ->where('p.status', $map['payment_void'])
                ->where("p.{$map['payment_date']}", '<=', $through),
            $map,
        );

        $table = $map['table'];

        // Open now, or settled or voided since.
        $query = $map['model']::query()
            ->where("{$table}.company_id", $company->id)
            ->when($kind === 'ap', fn ($q) => $q->vendor())
            ->where("{$table}.{$map['date']}", '<=', $through)
            ->where(fn ($q) => $q
                ->whereIn("{$table}.status", $map['open'])
                ->when($paidLaterCents !== [], fn ($q) => $q->orWhere(fn ($q) => $q
                    ->where("{$table}.status", $map['paid'])
                    ->whereIn("{$table}.id", $paidLater->select("a.{$map['fk']}"))))
                ->when($closedLater !== [], fn ($q) => $q->orWhere(fn ($q) => $q
                    ->where("{$table}.status", $map['paid'])
                    ->whereIn("{$table}.id", $this->closeRecords($company, $map, $asOf)->select('auditable_id'))))
                ->when($withClosed, fn ($q) => $q->orWhere(fn ($q) => $q
                    ->where("{$table}.status", $map['paid'])
                    ->where("{$table}.reconciled_cents", '>', 0)))
                ->when($voidsLater, fn ($q) => $q->orWhere(fn ($q) => $q
                    ->where("{$table}.status", $map['void'])
                    ->whereIn("{$table}.id", $this->reversedAfter(DB::table("{$table} as d")->where('d.company_id', $company->id), 'd', $through)->select('d.id')))));

        if ($constrain !== null) {
            $constrain($query);
        }

        $query->orderBy("{$table}.id");

        $rows = [];
        $unsettled = [];

        foreach ($query->get() as $document) {
            $id = (int) $document->id;
            $total = (int) $document->total_cents;

            $paid = (int) $document->amount_paid_cents - ($paidLaterCents[$id] ?? 0) + ($voidedLaterCents[$id] ?? 0);
            $paid = max(0, min($total, $paid));

            // Closed as it is now, and as the audit trail says it was that day.
            $now = (int) $document->reconciled_cents;
            $then = max(0, $now - ($closedLater[$id] ?? 0));
            $closed = max(0, min($total - $paid, max($now, $then)));

            $rows[$id] = ['document' => $document, 'paid' => $paid, 'closed' => $closed, 'balance' => $total - $paid - $closed];

            $least = min($closed, $now, $then);

            if ($least < $closed) {
                $unsettled[(int) $document->contact_id][$id] = $closed - $least;
            }
        }

        foreach ($this->reopened($company, $kind, $through, $rows, $unsettled) as $id => $cents) {
            $rows[$id] = [...$rows[$id], 'closed' => $rows[$id]['closed'] - $cents, 'balance' => $rows[$id]['balance'] + $cents];
        }

        return array_values($rows);
    }

    /**
     * How much of the closes made after the day to give back, as document id =>
     * cents: newest document first, as {@see InvoiceReconciler::releaseExcessReconciliation()}
     * does, until the contact's open documents add up to their ledger balance
     * that day.
     *
     * @param  'ar'|'ap'  $kind
     * @param  array<int, Standing>  $rows
     * @param  array<int, array<int, int>>  $unsettled  contact id => document id => cents that can be given back
     * @return array<int, int>
     */
    private function reopened(Company $company, string $kind, string $through, array $rows, array $unsettled): array
    {
        if ($unsettled === []) {
            return [];
        }

        $ledger = $this->ledgerBalances($company, $kind, $through, array_keys($unsettled));
        $date = $this->map($kind)['date'];

        $open = [];
        foreach ($rows as $row) {
            $contactId = (int) $row['document']->contact_id;
            $open[$contactId] = ($open[$contactId] ?? 0) + $row['balance'];
        }

        $reopened = [];

        foreach ($unsettled as $contactId => $documents) {
            $short = ($ledger[$contactId] ?? 0) - ($open[$contactId] ?? 0);

            uksort($documents, fn (int $a, int $b): int => [$rows[$b]['document']->{$date}, $b] <=> [$rows[$a]['document']->{$date}, $a]);

            foreach ($documents as $id => $cents) {
                if ($short <= 0) {
                    break;
                }

                $reopened[$id] = min($cents, $short);
                $short -= $reopened[$id];
            }
        }

        return $reopened;
    }

    /**
     * Contacts' control-account balances on the ledger, in the currency their
     * documents are in: the foreign memo amounts for a foreign contact, as
     * {@see InvoiceReconciler} compares them.
     *
     * @param  'ar'|'ap'  $kind
     * @param  list<int>  $contactIds
     * @return array<int, int>
     */
    private function ledgerBalances(Company $company, string $kind, string $through, array $contactIds): array
    {
        $accountIds = Account::query()
            ->where('company_id', $company->id)
            ->where('subtype', $kind === 'ar' ? AccountSubtype::AccountsReceivable->value : AccountSubtype::AccountsPayable->value)
            ->pluck('id');

        $currencies = Contact::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('id', $contactIds)
            ->pluck('currency_code', 'id');

        $sign = $kind === 'ar' ? 1 : -1;
        $balances = [];

        $lines = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $company->id)
            ->where('je.is_posted', true)
            ->whereIn('jl.account_id', $accountIds)
            ->whereIn('jl.contact_id', $contactIds)
            ->where('je.entry_date', '<=', $through)
            ->groupBy('jl.contact_id')
            ->selectRaw('jl.contact_id, SUM(jl.debit_cents - jl.credit_cents) AS home_cents, SUM(jl.foreign_debit_cents - jl.foreign_credit_cents) AS foreign_cents')
            ->get();

        foreach ($lines as $line) {
            $currency = $currencies[$line->contact_id] ?? null;
            $foreign = $currency !== null && ! $company->isHomeCurrency($currency);

            $balances[(int) $line->contact_id] = $sign * (int) ($foreign ? $line->foreign_cents : $line->home_cents);
        }

        return $balances;
    }

    /**
     * The payments that counted on each document at the end of the day: dated by
     * then, and not voided until later if at all.
     *
     * @param  'ar'|'ap'  $kind
     * @param  array<array-key, int>  $documentIds
     * @return array<int, list<\stdClass>> document id => its rows of the application table
     */
    private function paymentsInForce(Company $company, string $kind, string $through, array $documentIds): array
    {
        $map = $this->map($kind);
        $payments = [];

        foreach (array_chunk($documentIds, 1000) as $chunk) {
            $dated = fn (): Builder => $this->applications($company, $map)
                ->whereIn("a.{$map['fk']}", $chunk)
                ->where("p.{$map['payment_date']}", '<=', $through)
                ->select('a.*', "a.{$map['fk']} as document_id");

            $rows = $dated()->where('p.status', $map['payment_posted'])->get()
                ->concat($this->reversedAfter($dated(), 'p', $through)->where('p.status', $map['payment_void'])->get());

            foreach ($rows as $row) {
                $payments[(int) $row->document_id][] = $row;
            }
        }

        return $payments;
    }

    /**
     * Payments applied to this kind of document, as `a` (application) and `p`
     * (payment).
     *
     * @param  array<string, mixed>  $map
     */
    private function applications(Company $company, array $map): Builder
    {
        return DB::table("{$map['applications']} as a")
            ->join("{$map['payments']} as p", 'p.id', '=', "a.{$map['payment_fk']}")
            ->where('p.company_id', $company->id)
            ->whereNull('p.deleted_at');
    }

    /**
     * Narrow to records whose journal entry was reversed by one dated later than
     * the day. The reversal's date is the void's date; voided_at is only when
     * someone clicked.
     */
    private function reversedAfter(Builder $query, string $alias, string $through): Builder
    {
        return $query
            ->join('journal_entries as original', 'original.id', '=', "{$alias}.journal_entry_id")
            ->join('journal_entries as reversal', 'reversal.id', '=', 'original.reversed_by_entry_id')
            ->where('reversal.entry_date', '>', $through);
    }

    /**
     * @param  array<string, mixed>  $map
     * @return array<int, int>
     */
    private function sumByDocument(Builder $applications, array $map): array
    {
        return $applications
            ->groupBy("a.{$map['fk']}")
            ->selectRaw("a.{$map['fk']} AS document_id, SUM(a.amount_cents) AS cents")
            ->pluck('cents', 'document_id')
            ->map(fn ($cents): int => (int) $cents)
            ->all();
    }

    /**
     * What was closed (positive) or re-opened (negative) on each document after
     * the day, from the audit trail.
     *
     * @param  array<string, mixed>  $map
     * @return array<int, int>
     */
    private function closedAfter(Company $company, array $map, CarbonInterface $asOf): array
    {
        $closed = [];

        foreach ($this->closeRecords($company, $map, $asOf)->get(['auditable_id', 'payload']) as $record) {
            $id = (int) $record->auditable_id;
            $closed[$id] = ($closed[$id] ?? 0) + (int) data_get($record->payload, 'reconciled_cents', 0);
        }

        return $closed;
    }

    /**
     * @param  array<string, mixed>  $map
     * @return EloquentBuilder<AccountingAuditLog>
     */
    private function closeRecords(Company $company, array $map, CarbonInterface $asOf): EloquentBuilder
    {
        // Recorded in UTC; the day ends at midnight where the organization is.
        $dayAfter = CarbonImmutable::parse($asOf->toDateString(), $company->timezone ?: 'UTC')->addDay()->utc();

        return AccountingAuditLog::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('recorded_at', '>=', $dayAfter->toDateTimeString())
            ->where('action', $map['closed_action'])
            ->where('auditable_type', $map['model']);
    }

    /**
     * @param  'ar'|'ap'  $kind
     * @return array{model: class-string<Invoice>|class-string<Bill>, table: string, date: string, open: list<string>, paid: string, void: string, applications: string, fk: string, payments: string, payment_fk: string, payment_date: string, payment_posted: string, payment_void: string, closed_action: string}
     */
    private function map(string $kind): array
    {
        return $kind === 'ar'
            ? [
                'model' => Invoice::class,
                'table' => 'invoices',
                'date' => 'invoice_date',
                'open' => [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value],
                'paid' => InvoiceStatus::Paid->value,
                'void' => InvoiceStatus::Void->value,
                'applications' => 'receipt_applications',
                'fk' => 'invoice_id',
                'payments' => 'customer_receipts',
                'payment_fk' => 'customer_receipt_id',
                'payment_date' => 'receipt_date',
                'payment_posted' => ReceiptStatus::Posted->value,
                'payment_void' => ReceiptStatus::Void->value,
                'closed_action' => AuditAction::InvoiceReconciled->value,
            ]
            : [
                'model' => Bill::class,
                'table' => 'bills',
                'date' => 'bill_date',
                'open' => [BillStatus::Posted->value, BillStatus::Partial->value],
                'paid' => BillStatus::Paid->value,
                'void' => BillStatus::Void->value,
                'applications' => 'bill_payment_applications',
                'fk' => 'bill_id',
                'payments' => 'bill_payments',
                'payment_fk' => 'bill_payment_id',
                'payment_date' => 'payment_date',
                'payment_posted' => BillPaymentStatus::Posted->value,
                'payment_void' => BillPaymentStatus::Void->value,
                'closed_action' => AuditAction::BillReconciled->value,
            ];
    }
}
