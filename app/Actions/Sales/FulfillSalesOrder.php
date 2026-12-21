<?php

namespace App\Actions\Sales;

use App\Enums\DocumentLineType;
use App\Enums\SalesOrderStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Services\Posting\InvoicePoster;
use App\Support\Accounting\KeptLineAmounts;
use App\Support\Accounting\OrderLinePart;
use App\Support\Database\LockedRecord;
use Illuminate\Support\Facades\DB;

/**
 * Fulfills a sales order by generating a single Draft invoice for the requested
 * quantities, drawing down each order line. The new invoice carries the
 * sales_order_id, and each invoice line carries its sales_order_line_id, so the
 * order's fulfilled/backordered quantities derive live from linked invoices.
 *
 * The invoice says what the order says. A line keeps its percentage discount and its
 * two tax codes, and takes its share of a discount that is an amount. The invoices of
 * a fully invoiced order come to exactly the order's total ({@see OrderLinePart}).
 *
 * No posting and no inventory movement happen here — the invoice is a Draft.
 * When the caller posts it, the existing {@see InvoicePoster}
 * issues stock and COGS exactly as for any other invoice.
 */
final class FulfillSalesOrder
{
    public function __construct(protected SaveInvoice $saveInvoice) {}

    /**
     * @param  array<int|string, mixed>  $lineQuantities  map of sales_order_line_id => qty to invoice
     */
    public function handle(SalesOrder $salesOrder, array $lineQuantities): Invoice
    {
        return DB::transaction(function () use ($salesOrder, $lineQuantities): Invoice {
            // What is left to invoice may have changed since it was read.
            LockedRecord::reload($salesOrder);

            $status = $salesOrder->effectiveStatus();

            if (! $status->canFulfill()) {
                throw new PostingValidationException(__('This sales order cannot be fulfilled.'));
            }

            $salesOrder->loadMissing('lines.invoiceLines.invoice');
            $company = app('current_company');

            $invoiceLines = [];
            $kept = KeptLineAmounts::of($salesOrder);
            // Subtotal and Discount lines aren't fulfilled by quantity; they follow
            // the lines around them. A Subtotal comes along when something above it
            // (back to the previous subtotal) is invoiced now; a percentage Discount
            // whenever the line just above it is, recomputed on what's invoiced; a
            // fixed Discount only the first time, so it's never given twice.
            $previousIncluded = false;
            $anySinceSubtotal = false;
            $anyStandard = false;
            // The amount a percentage Discount is taken of (the line above, or a
            // Subtotal's lines): what the order has of it, and what was invoiced of it.
            $above = $sinceSubtotal = [0, 0];

            foreach ($salesOrder->lines as $line) {
                $type = $line->line_type;
                $invoiced = $line->countedInvoiceLines();
                $takenOf = $above;

                if ($type === DocumentLineType::Subtotal) {
                    $above = $sinceSubtotal;
                    $sinceSubtotal = [0, 0];
                } else {
                    $above = [(int) $line->line_subtotal_cents, (int) $invoiced->sum('line_subtotal_cents')];
                    $sinceSubtotal = [$sinceSubtotal[0] + $above[0], $sinceSubtotal[1] + $above[1]];
                }

                if ($type === DocumentLineType::Subtotal) {
                    $included = $anySinceSubtotal;
                    $anySinceSubtotal = false;
                } elseif ($type === DocumentLineType::Discount) {
                    $included = $previousIncluded
                        && ($line->rate_pct !== null || $line->qtyInvoiced() < 0.00001);
                } else {
                    $requested = (float) ($lineQuantities[$line->id] ?? 0);
                    $included = $requested > 0.00001;

                    if ($included && $requested - $line->qtyBackordered() > 0.00001) {
                        throw new PostingValidationException(
                            __('Cannot invoice more than the outstanding quantity for a line.')
                        );
                    }

                    $anySinceSubtotal = $anySinceSubtotal || $included;
                    $anyStandard = $anyStandard || $included;
                }

                $previousIncluded = $included;

                if (! $included) {
                    continue;
                }

                $quantity = $type === DocumentLineType::Standard ? (float) $lineQuantities[$line->id] : 1.0;
                $invoiceLine = [
                    'item_id' => $line->item_id,
                    'sales_order_line_id' => $line->id,
                    'account_id' => $line->account_id,
                    'description' => $line->description,
                    'service_date' => $line->service_date,
                    'quantity' => $quantity,
                    'unit_price_cents' => (int) $line->unit_price_cents,
                    'rate_pct' => $line->rate_pct,
                    'line_discount_pct' => $line->line_discount_pct,
                    'line_discount_cents' => $line->line_discount_pct === null ? OrderLinePart::fixedDiscount($line, $invoiced, $quantity) : 0,
                    'tax_code_id' => $line->tax_code_id,
                    'secondary_tax_code_id' => $line->secondary_tax_code_id,
                    'class_id' => $line->class_id,
                    'location_id' => $line->location_id,
                ];
                $invoiceLines[] = $invoiceLine;

                if ($type === DocumentLineType::Standard || $line->rate_pct !== null) {
                    $kept = $kept->withPart($line->id, $invoiceLine, OrderLinePart::next($line, $invoiced, $type === DocumentLineType::Discount ? $takenOf : null));
                }
            }

            if (! $anyStandard) {
                $invoiceLines = [];
            }

            if ($invoiceLines === []) {
                throw new PostingValidationException(__('Select at least one quantity to invoice.'));
            }

            return $this->saveInvoice->handle([
                'contact_id' => $salesOrder->contact_id,
                'sales_order_id' => $salesOrder->id,
                'invoice_no' => null,
                'invoice_date' => $company->currentDateTime()->toDateString(),
                'due_date' => null, // SaveInvoice derives from terms_id, else invoice_date
                'terms_id' => $salesOrder->terms_id,
                'customer_po' => $salesOrder->customer_po,
                'contract_contact' => $salesOrder->contract_contact,
                'sales_rep_id' => $salesOrder->sales_rep_id,
                'ship_via' => $salesOrder->ship_via,
                'fob' => $salesOrder->fob,
                // These are one shipment's: a later invoice is for another.
                'ship_date' => $status === SalesOrderStatus::Open ? $salesOrder->ship_date : null,
                'tracking_no' => $status === SalesOrderStatus::Open ? $salesOrder->tracking_no : null,
                'memo' => $salesOrder->memo,
                'customer_message' => $salesOrder->customer_message,
                'lines' => $invoiceLines,
            ], madeFrom: $kept);
        });
    }
}
