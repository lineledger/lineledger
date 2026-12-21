<?php

namespace App\Actions\Purchasing;

use App\Models\Bill;
use App\Models\PurchaseOrder;
use App\Services\Posting\BillPoster;
use App\Support\Accounting\KeptLineAmounts;
use App\Support\Accounting\OrderLinePart;
use App\Support\Database\LockedRecord;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Receives against a purchase order by generating a single Draft bill for the
 * requested quantities, drawing down each order line. The new bill carries the
 * purchase_order_id, and each bill line carries its purchase_order_line_id, so the
 * order's billed/backordered quantities derive live from linked bills.
 *
 * A line keeps its percentage discount and its two tax codes, and takes its share of
 * a discount that is an amount. The bills of a fully billed order come to exactly the
 * order's total ({@see OrderLinePart}).
 *
 * No posting and no inventory movement happen here — the bill is a Draft. When the
 * caller posts it, the existing {@see BillPoster} receives stock for tracked items
 * exactly as for any other bill.
 */
final class FulfillPurchaseOrder
{
    public function __construct(protected SaveBill $saveBill) {}

    /**
     * @param  array<int|string, mixed>  $lineQuantities  map of purchase_order_line_id => qty to bill
     */
    public function handle(PurchaseOrder $purchaseOrder, array $lineQuantities): Bill
    {
        return DB::transaction(function () use ($purchaseOrder, $lineQuantities): Bill {
            // What is left to bill may have changed since it was read.
            LockedRecord::reload($purchaseOrder);

            if (! $purchaseOrder->effectiveStatus()->canReceive()) {
                throw new RuntimeException(__('This purchase order cannot be received.'));
            }

            $purchaseOrder->loadMissing('lines.billLines.bill');

            $billLines = [];
            $kept = KeptLineAmounts::of($purchaseOrder);

            foreach ($purchaseOrder->lines as $line) {
                $requested = (float) ($lineQuantities[$line->id] ?? 0);

                if ($requested <= 0.00001) {
                    continue;
                }

                if ($requested - $line->qtyBackordered() > 0.00001) {
                    throw new RuntimeException(
                        __('Cannot bill more than the outstanding quantity for a line.')
                    );
                }

                $billed = $line->countedBillLines();
                $billLine = [
                    'item_id' => $line->item_id,
                    'purchase_order_line_id' => $line->id,
                    'account_id' => $line->account_id,
                    'description' => $line->description,
                    'quantity' => $requested,
                    'unit_price_cents' => (int) $line->unit_price_cents,
                    'line_discount_pct' => $line->line_discount_pct,
                    'line_discount_cents' => $line->line_discount_pct === null ? OrderLinePart::fixedDiscount($line, $billed, $requested) : 0,
                    'tax_code_id' => $line->tax_code_id,
                    'secondary_tax_code_id' => $line->secondary_tax_code_id,
                    'class_id' => $line->class_id,
                    'location_id' => $line->location_id,
                ];
                $billLines[] = $billLine;
                $kept = $kept->withPart($line->id, $billLine, OrderLinePart::next($line, $billed));
            }

            if ($billLines === []) {
                throw new RuntimeException(__('Select at least one quantity to bill.'));
            }

            return $this->saveBill->handle([
                'contact_id' => $purchaseOrder->contact_id,
                'purchase_order_id' => $purchaseOrder->id,
                'bill_no' => null,
                'bill_date' => $purchaseOrder->company->currentDateTime()->toDateString(),
                'due_date' => null, // SaveBill derives from terms_id, else bill_date
                'terms_id' => $purchaseOrder->terms_id,
                'memo' => $purchaseOrder->memo,
                'lines' => $billLines,
            ], madeFrom: $kept);
        });
    }
}
