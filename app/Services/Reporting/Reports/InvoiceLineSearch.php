<?php

namespace App\Services\Reporting\Reports;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Support\Mcp\DocumentLinePresenter;
use App\Support\Reporting\DateBounds;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;

/**
 * Searches invoice lines across invoices (by customer, item, description,
 * account, status and date), newest invoice first. Shared by the MCP
 * invoice-lines tool and GET /api/v1/invoice-lines.
 */
final class InvoiceLineSearch
{
    /** Searched when no status is asked for: every invoice that counts as a sale. */
    public const array DEFAULT_STATUSES = [InvoiceStatus::Posted, InvoiceStatus::Partial, InvoiceStatus::Paid];

    /** Every status but void. */
    public const array ALL_STATUSES = [InvoiceStatus::Draft, InvoiceStatus::Posted, InvoiceStatus::Partial, InvoiceStatus::Paid];

    /**
     * @param  array{customer?: string, item?: string, description?: string, account?: string}  $filters  substrings, case-insensitive
     * @param  list<InvoiceStatus>  $statuses
     * @param  array{start: string, end: string}|null  $window  invoice dates, inclusive
     * @return Builder<InvoiceLine>
     */
    public function query(array $filters, array $statuses, ?array $window): Builder
    {
        $customer = trim((string) ($filters['customer'] ?? ''));
        $item = trim((string) ($filters['item'] ?? ''));
        $description = trim((string) ($filters['description'] ?? ''));
        $account = trim((string) ($filters['account'] ?? ''));

        // The line table has no company_id: whereHas('invoice') is what puts
        // CompanyScope on this query. Keep it unconditional.
        return InvoiceLine::query()
            ->whereHas('invoice', function (Builder $q) use ($statuses, $window, $customer): void {
                $q->whereIn('status', array_map(fn (InvoiceStatus $s): string => $s->value, $statuses));

                if ($window !== null) {
                    $q->whereBetween('invoice_date', DateBounds::between($window['start'], $window['end']));
                }

                if ($customer !== '') {
                    $q->whereHas('contact', fn (Builder $c) => self::whereContains($c, 'display_name', $customer));
                }
            })
            ->when($item !== '', fn (Builder $q) => $q->whereHas('item', fn (Builder $i) => $i->where(
                fn (Builder $w) => self::whereContains(self::whereContains($w, 'name', $item), 'sku', $item, 'or'),
            )))
            ->when($description !== '', fn (Builder $q) => self::whereContains($q, 'invoice_lines.description', $description))
            ->when($account !== '', fn (Builder $q) => $q->whereHas('account', fn (Builder $a) => $a->where(
                fn (Builder $w) => self::whereContains($w->where('code', $account), 'name', $account, 'or'),
            )));
    }

    /**
     * Per-currency totals of what the query matches.
     *
     * @param  Builder<InvoiceLine>  $query
     * @return BaseCollection<int, \stdClass> currency, line_count, invoice_count, amount_cents, quantity
     */
    public function totals(Builder $query): BaseCollection
    {
        return (clone $query)
            ->join('invoices as totals_invoice', 'totals_invoice.id', '=', 'invoice_lines.invoice_id')
            ->groupBy('totals_invoice.currency_code')
            ->selectRaw('totals_invoice.currency_code as currency, COUNT(*) as line_count, COUNT(DISTINCT invoice_lines.invoice_id) as invoice_count, SUM(invoice_lines.line_subtotal_cents) as amount_cents, SUM(invoice_lines.quantity) as quantity')
            ->toBase()
            ->get();
    }

    /**
     * The matching lines, newest invoice first, in line order within one.
     *
     * @param  Builder<InvoiceLine>  $query
     * @return Collection<int, InvoiceLine>
     */
    public function lines(Builder $query, int $limit, int $offset = 0): Collection
    {
        return (clone $query)
            ->with([...DocumentLinePresenter::RELATIONS, 'invoice.contact'])
            ->orderByDesc(Invoice::query()->select('invoice_date')->whereColumn('invoices.id', 'invoice_lines.invoice_id')->limit(1))
            ->orderByDesc('invoice_lines.invoice_id')
            ->orderBy('invoice_lines.line_order')
            ->offset($offset)
            ->limit($limit)
            ->get();
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private static function whereContains(Builder $query, string $column, string $term, string $boolean = 'and'): Builder
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term));

        return $query->whereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", ['%'.$escaped.'%'], $boolean);
    }
}
