<?php

namespace App\Actions\Sales;

use App\Enums\DocumentLineType;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Services\Posting\InvoicePoster;
use App\Support\Database\LockedRecord;
use Illuminate\Support\Facades\DB;

/**
 * Fulfills a sales order by generating a single Draft invoice for the requested
 * quantities, drawing down each order line. The new invoice carries the
 * sales_order_id, and each invoice line carries its sales_order_line_id, so the
 * order's fulfilled/backordered quantities derive live from linked invoices.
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

            if (! $salesOrder->effectiveStatus()->canFulfill()) {
                throw new PostingValidationException(__('This sales order cannot be fulfilled.'));
            }

            $salesOrder->loadMissing('lines.invoiceLines.invoice');
            $company = app('current_company');

            $invoiceLines = [];
            // Subtotal and Discount lines aren't fulfilled by quantity; they follow
            // the lines around them. A Subtotal comes along when something above it
            // (back to the previous subtotal) is invoiced now; a percentage Discount
            // whenever the line just above it is, recomputed on what's invoiced; a
            // fixed Discount only the first time, so it's never given twice.
            $previousIncluded = false;
            $anySinceSubtotal = false;
            $anyStandard = false;

            foreach ($salesOrder->lines as $line) {
                $type = $line->line_type;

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

                $invoiceLines[] = [
                    'item_id' => $line->item_id,
                    'sales_order_line_id' => $line->id,
                    'account_id' => $line->account_id,
                    'description' => $line->description,
                    'quantity' => $type === DocumentLineType::Standard ? (float) $lineQuantities[$line->id] : 1,
                    'unit_price_cents' => (int) $line->unit_price_cents,
                    'rate_pct' => $line->rate_pct,
                    'tax_code_id' => $line->tax_code_id,
                ] + ($type === DocumentLineType::Discount ? ['secondary_tax_code_id' => $line->secondary_tax_code_id] : []);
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
                'memo' => $salesOrder->memo,
                'lines' => $invoiceLines,
            ], madeFrom: $salesOrder);
        });
    }
}
