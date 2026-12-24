<?php

namespace App\Services\Reporting;

use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\BillPaymentStatus;
use App\Enums\BillStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Models\Account;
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
use Illuminate\Database\Query\JoinClause;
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
 * The balances are worked out from plain rows, one at a time, because most of
 * the documents read for a past day turn out to be settled; only those that were
 * open are loaded as models.
 *
 * For today it gives the documents' own balances. Amounts are in each
 * document's currency; `home` has them in home currency, at the document's
 * locked rate and to the cent the ledger holds for it that day. Every query
 * names the company, because statements are also built in queued mail, where no
 * company is bound.
 *
 * @phpstan-type Standing array{contact: int, date: string, paid: int, closed: int, balance: int}
 * @phpstan-type OpenDocument array{document: Invoice|Bill, paid: int, closed: int, balance: int, home: array{total: int, paid: int, balance: int}}
 */
class OpenDocumentHistory
{
    /**
     * Documents with a balance owing at the end of $asOf.
     *
     * @param  'ar'|'ap'  $kind
     * @param  array<array-key, mixed>  $with  relations to load
     * @param  (Closure(EloquentBuilder<Invoice>|EloquentBuilder<Bill>): mixed)|null  $narrow  filters or orders the documents; by id otherwise
     * @return list<OpenDocument>
     */
    public function open(Company $company, string $kind, CarbonInterface $asOf, array $with = [], ?Closure $narrow = null): array
    {
        $open = array_filter(
            $this->standing($company, $kind, $asOf, $narrow),
            fn (array $row): bool => $row['balance'] > 0,
        );

        $documents = $this->documents($company, $kind, array_keys($open), $with);
        $partPaid = array_filter(array_keys($open), fn (int $id): bool => $open[$id]['paid'] > 0 && HomeCurrency::converts($company, $documents[$id]));
        $payments = $this->paymentsInForce($company, $kind, DateBounds::through($asOf), $partPaid);

        $rows = [];

        foreach ($open as $id => ['paid' => $paid, 'closed' => $closed, 'balance' => $owing]) {
            $document = $documents[$id];
            $total = HomeCurrency::of($company, $document, (int) $document->total_cents);
            $balance = HomeCurrency::balanceAfter($company, $document, $paid, $closed, $payments[$id] ?? []);

            $rows[] = ['document' => $document, 'paid' => $paid, 'closed' => $closed, 'balance' => $owing, 'home' => [
                'total' => $total,
                // The rest of the total, less what was closed without a
                // payment, so that the three agree.
                'paid' => $total - $balance - HomeCurrency::of($company, $document, $closed),
                'balance' => $balance,
            ]];
        }

        return $rows;
    }

    /**
     * What had been settled on each document before the period and by its end, in
     * cents of the document's currency, for those where the two differ.
     *
     * A payment counts from its date until the date of its void, and a close
     * until the document it is on was voided, so a later void is taken back in
     * its own period and leaves the earlier one as it was reported.
     *
     * @param  'ar'|'ap'  $kind
     * @return array<int, array{0: int, 1: int}>
     */
    public function settledDuring(Company $company, string $kind, CarbonInterface $start, CarbonInterface $end): array
    {
        $map = $this->map($kind);
        $dayBefore = CarbonImmutable::parse($start->toDateString())->subDay();
        $hasCloses = $this->hasCloses($company, $map, $dayBefore);

        $paid = $this->applications($company, $map)
            ->leftJoin('journal_entries as original', fn (JoinClause $join) => $join
                ->on('original.id', '=', 'p.journal_entry_id')
                ->where('p.status', $map['payment_void']))
            ->leftJoin('journal_entries as reversal', 'reversal.id', '=', 'original.reversed_by_entry_id')
            ->where("p.{$map['payment_date']}", '<=', DateBounds::through($end))
            ->where(fn (Builder $q) => $q->where('p.status', $map['payment_posted'])->orWhereNotNull('reversal.id'))
            ->groupBy("a.{$map['fk']}")
            ->selectRaw(
                "a.{$map['fk']} AS document_id, "
                ."SUM(CASE WHEN p.{$map['payment_date']} < ? AND (reversal.id IS NULL OR reversal.entry_date >= ?) THEN a.amount_cents ELSE 0 END) AS before_cents, "
                .'SUM(CASE WHEN reversal.id IS NULL OR reversal.entry_date > ? THEN a.amount_cents ELSE 0 END) AS through_cents',
                [DateBounds::from($start), DateBounds::from($start), DateBounds::through($end)],
            );

        $settled = [];

        foreach ($paid->cursor() as $row) {
            // Only a close can still move a document whose payments didn't.
            if ($hasCloses || (int) $row->before_cents !== (int) $row->through_cents) {
                $settled[(int) $row->document_id] = [(int) $row->before_cents, (int) $row->through_cents];
            }
        }

        if ($hasCloses) {
            foreach ([$dayBefore, $end] as $index => $day) {
                foreach ($this->closedByDocument($company, $kind, $day) as $documentId => $cents) {
                    $settled[$documentId] ??= [0, 0];
                    $settled[$documentId][$index] += $cents;
                }
            }
        }

        return array_filter($settled, fn (array $cents): bool => $cents[0] !== $cents[1]);
    }

    /**
     * What "Close ledger-settled" had closed by the end of $asOf on each document
     * that was live then, as document id => cents.
     *
     * @param  'ar'|'ap'  $kind
     * @return array<int, int>
     */
    private function closedByDocument(Company $company, string $kind, CarbonInterface $asOf): array
    {
        return array_filter(array_map(
            fn (array $row): int => $row['closed'],
            $this->standing($company, $kind, $asOf, withClosed: true),
        ));
    }

    /**
     * Whether any document carries a close now, or carried one at some time since
     * the end of $day: one re-opened later is on the audit trail only.
     *
     * @param  array<string, mixed>  $map
     */
    private function hasCloses(Company $company, array $map, CarbonInterface $day): bool
    {
        return DB::table($map['table'])->where('company_id', $company->id)->where('reconciled_cents', '>', 0)->exists()
            || $this->closeRecords($company, $map, $day)->exists();
    }

    /**
     * How each document stood at the end of $asOf, by id: the open ones, those
     * closed later that may have been open, and with $withClosed every closed one.
     *
     * @param  'ar'|'ap'  $kind
     * @return array<int, Standing>
     */
    private function standing(Company $company, string $kind, CarbonInterface $asOf, ?Closure $narrow = null, bool $withClosed = false): array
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

        if ($narrow !== null) {
            $narrow($query);
        }

        $documents = $query->orderBy("{$table}.id")->toBase()->select([
            "{$table}.id", "{$table}.contact_id", "{$table}.{$map['date']} as document_date",
            "{$table}.total_cents", "{$table}.amount_paid_cents", "{$table}.reconciled_cents",
        ]);

        $rows = [];
        $unsettled = [];

        foreach ($documents->cursor() as $document) {
            $id = (int) $document->id;
            $total = (int) $document->total_cents;

            $paid = (int) $document->amount_paid_cents - ($paidLaterCents[$id] ?? 0) + ($voidedLaterCents[$id] ?? 0);
            $paid = max(0, min($total, $paid));

            // Closed as it is now, and as the audit trail says it was that day.
            $now = (int) $document->reconciled_cents;
            $then = max(0, $now - ($closedLater[$id] ?? 0));
            $closed = max(0, min($total - $paid, max($now, $then)));
            $least = min($closed, $now, $then);
            $balance = $total - $paid - $closed;

            if ($least < $closed) {
                $unsettled[(int) $document->contact_id][$id] = $closed - $least;
            }

            if ($balance > 0 || $least < $closed || ($withClosed && $closed > 0)) {
                $rows[$id] = [
                    'contact' => (int) $document->contact_id,
                    'date' => substr((string) $document->document_date, 0, 10),
                    'paid' => $paid,
                    'closed' => $closed,
                    'balance' => $balance,
                ];
            }
        }

        foreach ($this->reopened($company, $kind, $through, $rows, $unsettled) as $id => $cents) {
            $rows[$id]['closed'] -= $cents;
            $rows[$id]['balance'] += $cents;
        }

        return $rows;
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

        $open = [];
        foreach ($rows as $row) {
            $open[$row['contact']] = ($open[$row['contact']] ?? 0) + $row['balance'];
        }

        $reopened = [];

        foreach ($unsettled as $contactId => $documents) {
            $short = ($ledger[$contactId] ?? 0) - ($open[$contactId] ?? 0);

            if ($short <= 0) {
                continue;
            }

            uksort($documents, fn (int $a, int $b): int => [$rows[$b]['date'], $b] <=> [$rows[$a]['date'], $a]);

            foreach ($documents as $id => $cents) {
                $reopened[$id] = min($cents, $short);
                $short -= $reopened[$id];

                if ($short === 0) {
                    break;
                }
            }
        }

        return $reopened;
    }

    /**
     * @param  'ar'|'ap'  $kind
     * @param  list<int>  $ids
     * @param  array<array-key, mixed>  $with
     * @return array<int, Invoice|Bill>
     */
    private function documents(Company $company, string $kind, array $ids, array $with): array
    {
        $documents = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            $models = $this->map($kind)['model']::query()->where('company_id', $company->id)->whereIn('id', $chunk)->with($with)->get();

            foreach ($models as $model) {
                $documents[(int) $model->id] = $model;
            }
        }

        return $documents;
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
        $applications
            ->groupBy("a.{$map['fk']}")
            ->selectRaw("a.{$map['fk']} AS document_id, SUM(a.amount_cents) AS cents");

        $cents = [];

        foreach ($applications->cursor() as $row) {
            $cents[(int) $row->document_id] = (int) $row->cents;
        }

        return $cents;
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

        foreach ($this->closeRecords($company, $map, $asOf)->select(['auditable_id', 'payload'])->cursor() as $record) {
            $id = (int) $record->auditable_id;
            $closed[$id] = ($closed[$id] ?? 0) + (int) data_get(json_decode((string) $record->payload, true), 'reconciled_cents', 0);
        }

        return $closed;
    }

    /**
     * The closes and re-openings recorded after the end of $asOf.
     *
     * @param  array<string, mixed>  $map
     */
    private function closeRecords(Company $company, array $map, CarbonInterface $asOf): Builder
    {
        // Recorded in UTC; the day ends at midnight where the organization is.
        $dayAfter = CarbonImmutable::parse($asOf->toDateString(), $company->timezone ?: 'UTC')->addDay()->utc();

        return DB::table('accounting_audit_logs')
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
