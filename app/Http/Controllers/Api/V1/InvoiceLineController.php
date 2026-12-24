<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\InvoiceStatus;
use App\Models\InvoiceLine;
use App\Services\Reporting\Reports\InvoiceLineSearch;
use App\Support\Api\ListPaging;
use App\Support\Api\SingleValueParameters;
use App\Support\Mcp\DocumentLinePresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * GET /invoice-lines: lines across invoices — what was sold, to whom, when —
 * filtered by customer, item, description, account, status and invoice date,
 * newest invoice first, with per-currency totals of everything matched. The
 * same search as the MCP invoice-lines tool (InvoiceLineSearch).
 */
class InvoiceLineController extends ApiController
{
    public function index(Request $request, InvoiceLineSearch $search): JsonResponse
    {
        ListPaging::check($request);
        SingleValueParameters::refuseArrays($request, 'customer', 'item', 'description', 'account');

        $request->validate([
            'status' => ['sometimes', Rule::in([...array_column(InvoiceStatus::cases(), 'value'), 'all'])],
            'start' => ['sometimes', 'date_format:Y-m-d'],
            'end' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:start'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $status = (string) $request->query('status', '');
        $statuses = match (true) {
            $status === '' => InvoiceLineSearch::DEFAULT_STATUSES,
            $status === 'all' => InvoiceLineSearch::ALL_STATUSES,
            default => [InvoiceStatus::from($status)],
        };

        $window = $request->filled('start') || $request->filled('end')
            ? ['start' => (string) $request->query('start', '0001-01-01'), 'end' => (string) $request->query('end', '9999-12-31')]
            : null;

        $query = $search->query($request->only(['customer', 'item', 'description', 'account']), $statuses, $window);
        $totals = $search->totals($query);
        $total = (int) $totals->sum('line_count');
        $perPage = max(1, min((int) $request->integer('per_page', 50), 200));
        $page = max(1, (int) $request->integer('page', 1));
        $home = (string) app('current_company')->currency_code;

        $lines = $search->lines($query, $perPage, ($page - 1) * $perPage)->map(function (InvoiceLine $line) use ($home): array {
            $invoice = $line->invoice;
            $row = (new DocumentLinePresenter($invoice->currency_code ?: $home))->toArray($line, (int) $line->line_order + 1);

            return [
                'invoice' => [
                    'id' => (int) $invoice->id,
                    'invoice_no' => $invoice->invoice_no,
                    'invoice_date' => $invoice->invoice_date?->toDateString(),
                    'status' => $invoice->status?->value,
                    'currency_code' => $invoice->currency_code ?: $home,
                    // True when the line's unit_price_cents includes tax
                    // (line_subtotal_cents never does).
                    'prices_include_tax' => (bool) $invoice->prices_include_tax,
                    'contact' => ['id' => (int) $invoice->contact_id, 'display_name' => $invoice->contact?->display_name],
                ],
                'line_order' => (int) $line->line_order,
                'description' => $row['description'],
                'quantity' => DocumentLinePresenter::trimDecimal($line->quantity),
                'unit_price_cents' => (int) $line->unit_price_cents,
                'line_subtotal_cents' => (int) $line->line_subtotal_cents,
                'account_id' => (int) $line->account_id,
                'item_id' => $line->item_id === null ? null : (int) $line->item_id,
                'tax_codes' => $row['tax_codes'],
            ];
        })->all();

        return response()->json([
            'data' => $lines,
            'meta' => [
                'totals' => $totals->map(fn (object $row): array => [
                    'currency' => $row->currency ?: $home,
                    'line_count' => (int) $row->line_count,
                    'invoice_count' => (int) $row->invoice_count,
                    'quantity' => DocumentLinePresenter::trimDecimal($row->quantity),
                    'amount_cents' => (int) $row->amount_cents,
                ])->values()->all(),
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);
    }
}
