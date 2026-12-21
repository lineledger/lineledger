<?php

namespace App\Services\Reporting;

use App\Enums\DocumentLineType;
use App\Enums\PurchaseOrderStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Support\Accounting\HomeCurrency;
use App\Support\Reporting\ComparisonRow;
use App\Support\Reporting\DateBounds;
use App\Support\Reporting\RepSalesRow;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pure read service for Sales and Purchases reports. Aggregates line-item
 * subtotals (pre-tax cents) over a period, grouped by a dimension, netting the
 * relevant credit document. Draft and void documents are excluded so the totals
 * match the accrual figures that hit the GL.
 *
 * Two things keep them matching to the cent:
 *
 *  - Amounts are home-currency cents. A foreign document's lines convert at its
 *    locked rate, in the same groups its journal entry was posted in, and take
 *    the cent that entry moved to make itself balance ({@see foreignLines()}).
 *  - Sales are net of a discount on a whole invoice, which the ledger holds as
 *    one debit to Sales Discounts rather than on the lines. It comes off the
 *    invoice's customer and sales rep. It belongs to no item, so by item it is a
 *    row of its own. The ledger gives it no class or location either, so a
 *    report filtered by one leaves it out, like the income statement.
 *
 * Uses the query builder (not Eloquent) for the grouped sums, so the company is
 * scoped explicitly. Dates are compared as Y-m-d strings to stay correct on both
 * MySQL and SQLite (see the date-handling project memory).
 */
class SalesPurchaseReportBuilder
{
    /**
     * Line tables that record a line type (see DocumentLineType).
     *
     * @var list<string>
     */
    private const TYPED_LINE_TABLES = ['invoice_lines', 'sales_receipt_lines', 'credit_memo_lines'];

    /** Document statuses that count toward sales/purchases (everything live). */
    private const LIVE_STATUSES_EXCLUDED = ['draft', 'void'];

    /** Documents whose lines post as credits, so a credit on the ledger is a positive amount here. */
    private const CREDIT_SIDE_TABLES = ['invoices', 'sales_receipts', 'vendor_credits'];

    /** The `key` of the row by-item reports give whole-invoice discounts. No item has id 0. */
    public const INVOICE_DISCOUNTS = 0;

    /**
     * Sales grouped by customer, item, or sales rep. Invoice + pay-now sales-receipt
     * line subtotals less credit-memo line subtotals and whole-invoice discounts.
     *
     * @param  'contact'|'item'|'sales_rep'  $groupBy
     * @return Collection<int, array{key: int|null, label: string, qty: float, amount_cents: int}>
     */
    public function salesByDimension(Company $company, CarbonInterface $start, CarbonInterface $end, string $groupBy, ?int $classId = null, ?int $locationId = null, ?int $contactId = null): Collection
    {
        $expr = $this->groupExpression($groupBy);

        $sales = $this->aggregate('invoices', 'invoice_lines', 'invoice_id', 'invoice_date', $expr, $company, $start, $end, $classId, $locationId, $contactId);

        // Pay-now sales receipts are sales too. They carry no sales_rep, so they
        // only fold into the contact/item groupings.
        if ($groupBy !== 'sales_rep') {
            $salesReceipts = $this->aggregate('sales_receipts', 'sales_receipt_lines', 'sales_receipt_id', 'receipt_date', $expr, $company, $start, $end, $classId, $locationId, $contactId);
            $sales = $this->sumAggregates($sales, $salesReceipts);
        }

        $credits = $this->aggregate('credit_memos', 'credit_memo_lines', 'credit_memo_id', 'credit_memo_date', $expr, $company, $start, $end, $classId, $locationId, $contactId);

        $discounts = $this->invoiceDiscounts($company, $start, $end, $classId, $locationId, $contactId)
            ->groupBy(fn (\stdClass $invoice): string => (string) match ($groupBy) {
                'contact' => $invoice->contact_id,
                'sales_rep' => $invoice->sales_rep_id,
                'item' => self::INVOICE_DISCOUNTS,
            })
            ->map(fn (Collection $invoices): \stdClass => $this->group((int) $invoices->sum('discount_cents')));

        return $this->mergeSigned($sales, $this->sumAggregates($credits, $discounts), $groupBy);
    }

    /**
     * Net sales of each document in the period, pre-tax, for the by-document
     * listing. A total equals the same total on Sales by Customer.
     *
     * @param  'invoices'|'sales_receipts'|'credit_memos'  $docTable
     * @return array<int, int> document id => home cents, positive for a credit memo too
     */
    public function salesByDocument(Company $company, CarbonInterface $start, CarbonInterface $end, string $docTable): array
    {
        [$lineTable, $docFk, $dateCol] = match ($docTable) {
            'invoices' => ['invoice_lines', 'invoice_id', 'invoice_date'],
            'sales_receipts' => ['sales_receipt_lines', 'sales_receipt_id', 'receipt_date'],
            'credit_memos' => ['credit_memo_lines', 'credit_memo_id', 'credit_memo_date'],
        };

        $amounts = $this->aggregate($docTable, $lineTable, $docFk, $dateCol, 'doc.id', $company, $start, $end, null, null, null)
            ->map(fn (object $row): int => (int) $row->amount)
            ->all();

        if ($docTable === 'invoices') {
            foreach ($this->invoiceDiscounts($company, $start, $end) as $invoice) {
                $amounts[$invoice->doc_id] = ($amounts[$invoice->doc_id] ?? 0) - $invoice->discount_cents;
            }
        }

        return $amounts;
    }

    /**
     * One sales rep's period, broken out by revenue account and then by document
     * — the drill-down behind a row on Sales by Rep.
     *
     * Deliberately mirrors {@see salesByDimension()}'s filters so the two can't
     * disagree: pay-now sales receipts are skipped (they carry no sales_rep_id),
     * amounts are pre-tax line subtotals, and draft/void documents are excluded.
     * The sum of the rows returned here equals that rep's amount on the summary.
     *
     * One document appears once per revenue account it touches, so an invoice
     * split across two income accounts contributes a row to each, and one with a
     * discount on the whole invoice a negative row to Sales Discounts.
     *
     * @return Collection<int, RepSalesRow>
     */
    public function salesByRepDetail(Company $company, CarbonInterface $start, CarbonInterface $end, int $repId, ?int $classId = null, ?int $locationId = null): Collection
    {
        $raw = [];

        $sources = [
            ['invoices', 'invoice_lines', 'invoice_id', 'invoice_date', 'invoice_no', __('Invoice'), 'invoices.show', 'invoice', 1],
            ['credit_memos', 'credit_memo_lines', 'credit_memo_id', 'credit_memo_date', 'credit_memo_no', __('Credit memo'), 'credit-memos.show', 'credit_memo', -1],
        ];

        foreach ($sources as [$docTable, $lineTable, $docFk, $dateCol, $numberCol, $label, $route, $param, $sign]) {
            foreach ($this->repDocumentLines($docTable, $lineTable, $docFk, $dateCol, $numberCol, $company, $start, $end, $repId, $classId, $locationId) as $r) {
                $raw[] = [
                    'account_id' => $r->account_id === null ? null : (int) $r->account_id,
                    'doc_type' => (string) $label,
                    'doc_id' => (int) $r->doc_id,
                    'doc_no' => (string) $r->doc_no,
                    'doc_date' => (string) $r->doc_date,
                    'contact_id' => $r->contact_id === null ? null : (int) $r->contact_id,
                    'amount_cents' => (int) $sign * (int) round((float) $r->amount),
                    'route_name' => (string) $route,
                    'route_param' => (string) $param,
                ];
            }
        }

        foreach ($this->invoiceDiscounts($company, $start, $end, $classId, $locationId)->where('sales_rep_id', $repId) as $invoice) {
            $raw[] = [
                'account_id' => $invoice->discount_account_id === null ? null : (int) $invoice->discount_account_id,
                'doc_type' => (string) __('Invoice'),
                'doc_id' => (int) $invoice->doc_id,
                'doc_no' => (string) $invoice->doc_no,
                'doc_date' => (string) $invoice->doc_date,
                'contact_id' => $invoice->contact_id === null ? null : (int) $invoice->contact_id,
                'amount_cents' => -$invoice->discount_cents,
                'route_name' => 'invoices.show',
                'route_param' => 'invoice',
            ];
        }

        return $this->withAccountAndContactLabels($raw, $company);
    }

    /**
     * Purchases grouped by vendor or item. Bill line subtotals less vendor-credit
     * line subtotals.
     *
     * @param  'contact'|'item'  $groupBy
     * @return Collection<int, array{key: int|null, label: string, qty: float, amount_cents: int}>
     */
    public function purchasesByDimension(Company $company, CarbonInterface $start, CarbonInterface $end, string $groupBy, ?int $classId = null, ?int $locationId = null, ?int $contactId = null): Collection
    {
        $expr = $this->groupExpression($groupBy);

        $bills = $this->aggregate('bills', 'bill_lines', 'bill_id', 'bill_date', $expr, $company, $start, $end, $classId, $locationId, $contactId);
        $credits = $this->aggregate('vendor_credits', 'vendor_credit_lines', 'vendor_credit_id', 'vendor_credit_date', $expr, $company, $start, $end, $classId, $locationId, $contactId);

        // Pay-now expenses carry a payee but no item, so they only contribute to
        // the by-vendor view (a bill and an expense are disjoint documents, so
        // adding both cannot double count).
        $plus = $groupBy === 'contact'
            ? $this->sumAggregates($bills, $this->aggregate(
                'expenses', 'expense_lines', 'expense_id', 'expense_date', 'doc.payee_contact_id',
                $company, $start, $end, $classId, $locationId, $contactId,
                contactColumn: 'payee_contact_id', amountColumn: 'amount_cents', qtyExpr: '0', softDeletes: true,
            ))
            : $bills;

        return $this->mergeSigned($plus, $credits, $groupBy);
    }

    /**
     * Purchase orders not yet fully received (Open or Partial), newest first.
     *
     * @return Collection<int, PurchaseOrder>
     */
    public function openPurchaseOrders(Company $company): Collection
    {
        return PurchaseOrder::query()
            ->where('company_id', $company->id)
            ->whereIn('status', [PurchaseOrderStatus::Open->value, PurchaseOrderStatus::Partial->value])
            ->with('contact')
            ->orderByDesc('po_date')
            ->get();
    }

    /**
     * Merge a current-period and prior-period result set (each already produced
     * by {@see salesByDimension()} / {@see purchasesByDimension()}) into
     * comparison rows, outer-joined by dimension key so a row present in only
     * one period still appears (with 0 on the missing side). Both inputs already
     * carry a label, so it is taken from whichever side has the row. Sorted by
     * current amount, descending.
     *
     * @param  Collection<int, array{key: int|null, label: string, qty: float, amount_cents: int}>  $current
     * @param  Collection<int, array{key: int|null, label: string, qty: float, amount_cents: int}>  $prior
     * @return Collection<int, ComparisonRow>
     */
    public function mergeComparison(Collection $current, Collection $prior): Collection
    {
        $cur = $current->keyBy(fn (array $row): string => $row['key'] === null ? '' : (string) $row['key']);
        $pri = $prior->keyBy(fn (array $row): string => $row['key'] === null ? '' : (string) $row['key']);

        return $cur->keys()->merge($pri->keys())->unique()
            ->map(fn (string $key): ComparisonRow => $this->comparisonRow($cur->get($key), $pri->get($key)))
            ->sortByDesc(fn (ComparisonRow $row): int => $row->amountCents)
            ->values();
    }

    /**
     * Build one comparison row from the current- and prior-period entries for a
     * single dimension key (either may be null when that period has no activity).
     *
     * @param  array{key: int|null, label: string, qty: float, amount_cents: int}|null  $c
     * @param  array{key: int|null, label: string, qty: float, amount_cents: int}|null  $p
     */
    private function comparisonRow(?array $c, ?array $p): ComparisonRow
    {
        return new ComparisonRow(
            key: $c['key'] ?? $p['key'] ?? null,
            label: $c['label'] ?? $p['label'] ?? '',
            qty: $c['qty'] ?? 0.0,
            amountCents: $c['amount_cents'] ?? 0,
            priorQty: $p['qty'] ?? 0.0,
            priorAmountCents: $p['amount_cents'] ?? 0,
        );
    }

    private function groupExpression(string $groupBy): string
    {
        return match ($groupBy) {
            'contact' => 'doc.contact_id',
            'sales_rep' => 'doc.sales_rep_id',
            'item' => 'line.item_id',
        };
    }

    /**
     * @return Collection<int|string, \stdClass> keyed by the group ('' for none): amount, qty
     */
    private function aggregate(
        string $docTable,
        string $lineTable,
        string $docFk,
        string $dateCol,
        string $groupExpr,
        Company $company,
        CarbonInterface $start,
        CarbonInterface $end,
        ?int $classId,
        ?int $locationId,
        ?int $contactId,
        string $contactColumn = 'contact_id',
        string $amountColumn = 'line_subtotal_cents',
        string $qtyExpr = 'line.quantity',
        bool $softDeletes = false,
    ): Collection {
        $lines = fn (): Builder => $this->documentLines($docTable, $lineTable, $docFk, $dateCol, $company, $start, $end, $classId, $locationId)
            ->when($softDeletes, fn ($q) => $q->whereNull('doc.deleted_at'))
            ->when($contactId !== null, fn ($q) => $q->where("doc.{$contactColumn}", $contactId));

        $home = $this->inHomeCurrency($lines(), $docTable, $company)
            ->groupBy(DB::raw($groupExpr))
            ->selectRaw("{$groupExpr} as group_key, SUM(line.{$amountColumn}) as amount, SUM({$qtyExpr}) as qty")
            ->get()
            ->keyBy(fn (\stdClass $row): int|string => $row->group_key ?? '');

        $foreign = $this->foreignLines($lines()->selectRaw("{$groupExpr} as group_key, {$qtyExpr} as qty"), $docTable, $company, $amountColumn)
            ->groupBy(fn (\stdClass $line): int|string => $line->group_key ?? '')
            ->map(fn (Collection $group): \stdClass => $this->group((int) $group->sum('amount'), (float) $group->sum('qty')));

        return $foreign->isEmpty() ? $home : $this->sumAggregates($home, $foreign);
    }

    /**
     * The lines that count toward a report, joined to their document (`doc`)
     * and, for an expense, to the account it was paid from (`paid_from`), whose
     * currency is the expense's.
     */
    private function documentLines(
        string $docTable,
        string $lineTable,
        string $docFk,
        string $dateCol,
        Company $company,
        CarbonInterface $start,
        CarbonInterface $end,
        ?int $classId,
        ?int $locationId,
    ): Builder {
        return DB::table("{$lineTable} as line")
            ->join("{$docTable} as doc", "line.{$docFk}", '=', 'doc.id')
            ->when($docTable === 'expenses', fn ($q) => $q->join('accounts as paid_from', 'paid_from.id', '=', 'doc.payment_account_id'))
            ->where('doc.company_id', $company->id)
            ->whereNotIn('doc.status', self::LIVE_STATUSES_EXCLUDED)
            ->whereBetween("doc.{$dateCol}", DateBounds::between($start, $end))
            ->when($classId !== null, fn ($q) => $q->where('line.class_id', $classId))
            ->when($locationId !== null, fn ($q) => $q->where('line.location_id', $locationId))
            // Subtotal and Payment lines aren't sales (and hold no amount); only
            // standard and Discount lines count, as only they post to income.
            ->when(in_array($lineTable, self::TYPED_LINE_TABLES, true), fn ($q) => $q->whereIn('line.line_type', [
                DocumentLineType::Standard->value,
                DocumentLineType::Discount->value,
            ]));
    }

    /**
     * Keep the documents whose cents are home cents already: those in the home
     * currency, and any with no locked rate to convert at. foreignLines() takes
     * exactly the others.
     */
    private function inHomeCurrency(Builder $lines, string $docTable, Company $company): Builder
    {
        $currency = $this->currencyColumn($docTable);

        return $lines->where(fn (Builder $q) => $q
            ->whereNull('doc.fx_rate')
            ->orWhereNull($currency)
            ->orWhereRaw("UPPER({$currency}) = ?", [mb_strtoupper((string) $company->currency_code)]));
    }

    /**
     * The lines of foreign-currency documents, each with its `amount` in home
     * cents, adding up to what their journal entries booked.
     *
     * A poster converts a document's lines per account, class and location, not
     * one by one, then moves a cent onto the largest of those to make the entry
     * balance. So each such group is converted whole here too and takes the cent
     * its ledger line took. Within the group the largest line absorbs what is
     * left of the rounding, so one line can be a cent or two from its own
     * conversion while every total still ties.
     *
     * @return Collection<int, \stdClass>
     */
    private function foreignLines(Builder $lines, string $docTable, Company $company, string $amountColumn = 'line_subtotal_cents'): Collection
    {
        $currency = $this->currencyColumn($docTable);

        $rows = $lines
            ->whereNotNull('doc.fx_rate')
            ->whereRaw("UPPER({$currency}) <> ?", [mb_strtoupper((string) $company->currency_code)])
            // A stocked item's bill line posts to its inventory asset account,
            // whatever account the line names.
            ->when($docTable === 'bills', fn ($q) => $q
                ->leftJoin('items as stock_item', fn ($join) => $join->on('stock_item.id', '=', 'line.item_id')->where('stock_item.track_inventory', true))
                ->selectRaw('stock_item.id as stock_item_id, stock_item.inventory_asset_account_id as stock_account_id'))
            ->orderBy('line.id')
            ->addSelect(['doc.id as doc_id', 'doc.journal_entry_id', 'line.account_id', 'line.class_id', 'line.location_id'])
            ->selectRaw("{$currency} as currency_code, doc.fx_rate as fx_rate, line.{$amountColumn} as cents")
            ->get();

        if ($rows->isEmpty()) {
            return $rows;
        }

        foreach ($rows as $line) {
            $accountId = ($line->stock_item_id ?? null) === null
                ? $line->account_id
                : $line->stock_account_id ?? $company->default_inventory_asset_account_id;

            $line->leg = "{$accountId}:{$line->class_id}:{$line->location_id}";
        }

        $entryLines = $this->foreignEntryLines($rows->pluck('journal_entry_id')->filter()->unique()->values()->all());
        $side = in_array($docTable, self::CREDIT_SIDE_TABLES, true) ? -1 : 1;

        foreach ($rows->groupBy(fn (\stdClass $line): string => "{$line->doc_id}:{$line->leg}") as $leg) {
            $document = $leg->first();
            $home = fn (int|string $cents): int => HomeCurrency::cents($company, (int) $cents, $document->currency_code, $document->fx_rate);
            $foreign = (int) $leg->sum('cents');

            // The ledger line this group posted. A tax coded to the same
            // account posts a second one; the amount tells them apart.
            $posted = $entryLines->get("{$document->journal_entry_id}:{$document->leg}", collect());
            $posted = $posted->first(fn (\stdClass $line): bool => $side * (int) $line->foreign_cents === $foreign) ?? $posted->first();

            // What the entry moved onto that line beyond its own conversion. The
            // line can be larger than the group: it carries tax that can't be
            // claimed back, which is not part of these reports.
            $moved = $posted === null ? 0 : $side * ((int) $posted->home_cents - $home($posted->foreign_cents));

            foreach ($leg as $line) {
                $line->amount = $home($line->cents);
            }

            $largest = $leg->sortByDesc(fn (\stdClass $line): int => abs((int) $line->cents))->first();
            $largest->amount += $home($foreign) + $moved - (int) $leg->sum('amount');
        }

        return $rows;
    }

    /**
     * The foreign-currency ledger lines of these journal entries, debits
     * positive, keyed "entry:account:class:location" as foreignLines() groups
     * them. A cost-of-sales line carries no currency, so it is never among them.
     *
     * @param  list<int>  $entryIds
     * @return Collection<int|string, Collection<int, \stdClass>>
     */
    private function foreignEntryLines(array $entryIds): Collection
    {
        /** @var Collection<int, \stdClass> $lines */
        $lines = collect();

        foreach (array_chunk($entryIds, 1000) as $chunk) {
            $lines = $lines->concat(DB::table('journal_lines')
                ->whereIn('journal_entry_id', $chunk)
                ->whereNotNull('currency_code')
                ->orderBy('line_order')
                ->selectRaw('journal_entry_id, account_id, class_id, location_id, debit_cents - credit_cents as home_cents, foreign_debit_cents - foreign_credit_cents as foreign_cents')
                ->get());
        }

        return $lines->groupBy(fn (\stdClass $line): string => implode(':', [$line->journal_entry_id, $line->account_id, $line->class_id, $line->location_id]));
    }

    private function currencyColumn(string $docTable): string
    {
        return $docTable === 'expenses' ? 'paid_from.currency_code' : 'doc.currency_code';
    }

    /**
     * The invoices with a discount on the whole invoice, and what the ledger
     * debits to Sales Discounts for it. None when the report is filtered by
     * class or location: the ledger books the discount without either.
     *
     * @return Collection<int, \stdClass> doc_id, doc_no, doc_date, contact_id, sales_rep_id, discount_cents (home), discount_account_id
     */
    private function invoiceDiscounts(Company $company, CarbonInterface $start, CarbonInterface $end, ?int $classId = null, ?int $locationId = null, ?int $contactId = null): Collection
    {
        if ($classId !== null || $locationId !== null) {
            return collect();
        }

        $invoices = DB::table('invoices')
            ->where('company_id', $company->id)
            ->whereNotIn('status', self::LIVE_STATUSES_EXCLUDED)
            ->whereBetween('invoice_date', DateBounds::between($start, $end))
            ->when($contactId !== null, fn ($q) => $q->where('contact_id', $contactId))
            // Below zero on an invoice whose prices include tax and whose untaxed
            // part is negative: the ledger credits Sales Discounts for it.
            ->where('document_discount_cents', '!=', 0)
            ->get(['id as doc_id', 'invoice_no as doc_no', 'invoice_date as doc_date', 'contact_id', 'sales_rep_id', 'journal_entry_id', 'document_discount_cents', 'currency_code', 'fx_rate']);

        $posted = collect();

        foreach ($invoices->pluck('journal_entry_id')->filter()->chunk(1000) as $entryIds) {
            $posted = $posted->concat(DB::table('journal_lines')
                ->whereIn('journal_entry_id', $entryIds->all())
                ->where('memo', 'Sales discount')
                ->get(['journal_entry_id', 'account_id', 'debit_cents', 'credit_cents']));
        }

        $posted = $posted->groupBy('journal_entry_id');

        foreach ($invoices as $invoice) {
            $lines = $posted->get($invoice->journal_entry_id);

            $invoice->discount_account_id = $lines?->first()->account_id;
            $invoice->discount_cents = $lines === null
                ? HomeCurrency::cents($company, (int) $invoice->document_discount_cents, $invoice->currency_code, $invoice->fx_rate)
                : (int) $lines->sum('debit_cents') - (int) $lines->sum('credit_cents');
        }

        return $invoices;
    }

    /**
     * Add two same-sign aggregate result sets (e.g. invoices + sales receipts),
     * keyed the same way {@see aggregate()} keys its output.
     *
     * @param  Collection<int|string, \stdClass>  $a
     * @param  Collection<int|string, \stdClass>  $b
     * @return Collection<int|string, \stdClass>
     */
    private function sumAggregates(Collection $a, Collection $b): Collection
    {
        return $a->keys()->merge($b->keys())->unique()->mapWithKeys(fn (string|int $key): array => [
            $key => $this->group(
                (int) round((float) ($a->get($key)?->amount ?? 0) + (float) ($b->get($key)?->amount ?? 0)),
                (float) ($a->get($key)?->qty ?? 0) + (float) ($b->get($key)?->qty ?? 0),
            ),
        ]);
    }

    private function group(int $amount, float $qty = 0.0): \stdClass
    {
        return (object) ['amount' => $amount, 'qty' => $qty];
    }

    /**
     * @param  Collection<int|string, \stdClass>  $plus
     * @param  Collection<int|string, \stdClass>  $minus
     * @return Collection<int, array{key: int|null, label: string, qty: float, amount_cents: int}>
     */
    private function mergeSigned(Collection $plus, Collection $minus, string $groupBy): Collection
    {
        $keys = $plus->keys()->merge($minus->keys())->unique();

        $rows = $keys->map(function (string|int $key) use ($plus, $minus): array {
            $p = $plus->get($key);
            $m = $minus->get($key);

            return [
                'key' => $key === '' ? null : (int) $key,
                'qty' => (float) ($p->qty ?? 0) - (float) ($m->qty ?? 0),
                'amount_cents' => (int) round((float) ($p->amount ?? 0)) - (int) round((float) ($m->amount ?? 0)),
            ];
        });

        return $this->withLabels($rows, $groupBy)
            ->reject(fn (array $row): bool => $row['amount_cents'] === 0 && $row['qty'] === 0.0)
            ->sortByDesc('amount_cents')
            ->values();
    }

    /**
     * @param  Collection<int, array{key: int|null, qty: float, amount_cents: int}>  $rows
     * @return Collection<int, array{key: int|null, label: string, qty: float, amount_cents: int}>
     */
    private function withLabels(Collection $rows, string $groupBy): Collection
    {
        $ids = $rows->pluck('key')->filter()->all();

        $labels = match ($groupBy) {
            'item' => Item::query()->whereIn('id', $ids)->pluck('name', 'id'),
            default => Contact::query()->whereIn('id', $ids)->pluck('display_name', 'id'),
        };

        $fallback = match ($groupBy) {
            'item' => __('No item'),
            'sales_rep' => __('No sales rep'),
            default => __('No contact'),
        };

        return $rows->map(function (array $row) use ($labels, $fallback): array {
            $row['label'] = match ($row['key']) {
                null => $fallback,
                self::INVOICE_DISCOUNTS => __('Invoice discounts'),
                default => $labels[$row['key']] ?? $fallback,
            };

            return $row;
        });
    }

    /**
     * Per revenue account, per document line-subtotal sums for one sales rep.
     * Every non-aggregated column is in the GROUP BY so MySQL's ONLY_FULL_GROUP_BY
     * is satisfied; dates compare as Y-m-d strings to stay correct on SQLite too.
     *
     * @return Collection<int, \stdClass>
     */
    private function repDocumentLines(
        string $docTable,
        string $lineTable,
        string $docFk,
        string $dateCol,
        string $numberCol,
        Company $company,
        CarbonInterface $start,
        CarbonInterface $end,
        int $repId,
        ?int $classId,
        ?int $locationId,
    ): Collection {
        $lines = fn (): Builder => $this->documentLines($docTable, $lineTable, $docFk, $dateCol, $company, $start, $end, $classId, $locationId)
            ->where('doc.sales_rep_id', $repId);

        $home = $this->inHomeCurrency($lines(), $docTable, $company)
            ->groupBy('line.account_id', 'doc.id', "doc.{$numberCol}", "doc.{$dateCol}", 'doc.contact_id')
            ->selectRaw("line.account_id as account_id, doc.id as doc_id, doc.{$numberCol} as doc_no, doc.{$dateCol} as doc_date, doc.contact_id as contact_id, SUM(line.line_subtotal_cents) as amount")
            ->get();

        $foreign = $this->foreignLines($lines()->selectRaw("doc.{$numberCol} as doc_no, doc.{$dateCol} as doc_date, doc.contact_id as contact_id"), $docTable, $company)
            ->groupBy(fn (\stdClass $line): string => $line->doc_id.':'.$line->account_id)
            ->map(function (Collection $group): \stdClass {
                $row = $group->first();
                $row->amount = (int) $group->sum('amount');

                return $row;
            });

        return $home->concat($foreign->values());
    }

    /**
     * Attach account code/name and customer name in two batched lookups, then
     * order by account then date. Accounts are read with an explicit company
     * filter, matching how the rest of this class scopes its query-builder reads.
     *
     * @param  list<array{account_id: int|null, doc_type: string, doc_id: int, doc_no: string, doc_date: string, contact_id: int|null, amount_cents: int, route_name: string, route_param: string}>  $rows
     * @return Collection<int, RepSalesRow>
     */
    private function withAccountAndContactLabels(array $rows, Company $company): Collection
    {
        $accountIds = array_values(array_unique(array_filter(array_column($rows, 'account_id'))));
        $contactIds = array_values(array_unique(array_filter(array_column($rows, 'contact_id'))));

        $accounts = DB::table('accounts')
            ->where('company_id', $company->id)
            ->whereIn('id', $accountIds)
            ->get(['id', 'code', 'name'])
            ->keyBy('id');

        $contacts = DB::table('contacts')
            ->where('company_id', $company->id)
            ->whereIn('id', $contactIds)
            ->pluck('display_name', 'id');

        $mapped = [];

        foreach ($rows as $row) {
            $account = $row['account_id'] !== null ? $accounts->get($row['account_id']) : null;

            $mapped[] = new RepSalesRow(
                accountId: $row['account_id'],
                accountCode: (string) ($account->code ?? ''),
                accountName: isset($account->name) ? __((string) $account->name) : __('Unassigned'),
                docType: $row['doc_type'],
                docId: $row['doc_id'],
                docNo: $row['doc_no'],
                docDate: $row['doc_date'],
                contactId: $row['contact_id'],
                contact: (string) ($row['contact_id'] !== null
                    ? ($contacts[$row['contact_id']] ?? __('No contact'))
                    : __('No contact')),
                amountCents: $row['amount_cents'],
                routeName: $row['route_name'],
                routeParam: $row['route_param'],
            );
        }

        usort($mapped, fn (RepSalesRow $a, RepSalesRow $b): int => [$a->accountCode, $a->accountName, $a->docDate, $a->docNo]
            <=> [$b->accountCode, $b->accountName, $b->docDate, $b->docNo]);

        return collect($mapped);
    }
}
