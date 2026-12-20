<?php

namespace App\Support\Accounting;

use App\Actions\Purchasing\FulfillPurchaseOrder;
use App\Actions\Sales\FulfillSalesOrder;
use App\Models\Bill;
use App\Models\BillLine;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\PurchaseOrderLine;
use App\Models\SalesOrderLine;
use Illuminate\Support\Collection;

/**
 * Which order line each line of an invoice or bill fills. {@see FulfillSalesOrder}
 * and {@see FulfillPurchaseOrder} set it, and an order works out what is still to
 * invoice or bill from it, so a line that loses it can be billed a second time.
 * Saving a document rewrites all of its lines; this carries the links across.
 *
 * A line that names its order line (the web forms do) keeps it. One that says
 * nothing (an API client never sees the link) takes the link of the saved line it
 * replaces: the one with the same item and description, else the same item, else,
 * for a line without an item, the one in the same place on the same account.
 *
 * A link only ever goes to a line of the order the document was made from, and not
 * from a line that now sells another item.
 */
final class OrderLineLinks
{
    /**
     * @param  array<int|string, array<string, mixed>>  $lines  the lines about to replace the invoice's
     * @return list<array<string, mixed>> the same lines, each with its sales_order_line_id
     */
    public static function forInvoice(Invoice $invoice, array $lines): array
    {
        $saved = $invoice->lines()->whereNotNull('sales_order_line_id')->get();

        $orderItems = $invoice->sales_order_id === null && $saved->isEmpty() ? [] : SalesOrderLine::query()
            ->where('sales_order_id', $invoice->sales_order_id)
            ->orWhereIn('id', $saved->pluck('sales_order_line_id'))
            ->pluck('item_id', 'id')
            ->all();

        return self::carry('sales_order_line_id', array_values($lines), $saved, $orderItems);
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $lines  the lines about to replace the bill's
     * @return list<array<string, mixed>> the same lines, each with its purchase_order_line_id
     */
    public static function forBill(Bill $bill, array $lines): array
    {
        $saved = $bill->lines()->whereNotNull('purchase_order_line_id')->get();

        $orderItems = $bill->purchase_order_id === null && $saved->isEmpty() ? [] : PurchaseOrderLine::query()
            ->where('purchase_order_id', $bill->purchase_order_id)
            ->orWhereIn('id', $saved->pluck('purchase_order_line_id'))
            ->pluck('item_id', 'id')
            ->all();

        return self::carry('purchase_order_line_id', array_values($lines), $saved, $orderItems);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  Collection<int, InvoiceLine>|Collection<int, BillLine>  $saved  the linked lines being replaced
     * @param  array<int, mixed>  $orderItems  the item of each order line a link may go to
     * @return list<array<string, mixed>>
     */
    private static function carry(string $column, array $lines, Collection $saved, array $orderItems): array
    {
        $left = $saved->sortBy('line_order')->values()->all();

        foreach ($lines as $line) {
            foreach ($left as $key => $was) {
                if (isset($line[$column]) && (int) $line[$column] === (int) $was->getAttribute($column)) {
                    unset($left[$key]);

                    break;
                }
            }
        }

        $item = fn (mixed $id): ?int => is_numeric($id) ? (int) $id : null;
        $text = fn (mixed $description): string => trim((string) $description);

        /** @var list<callable(int, array<string, mixed>, InvoiceLine|BillLine): bool> $sameLine */
        $sameLine = [
            fn (int $i, array $line, InvoiceLine|BillLine $was): bool => $item($line['item_id'] ?? null) === $item($was->getAttribute('item_id'))
                && $text($line['description'] ?? null) !== ''
                && $text($line['description'] ?? null) === $text($was->getAttribute('description')),
            fn (int $i, array $line, InvoiceLine|BillLine $was): bool => $item($line['item_id'] ?? null) !== null
                && $item($line['item_id'] ?? null) === $item($was->getAttribute('item_id')),
            fn (int $i, array $line, InvoiceLine|BillLine $was): bool => $item($line['item_id'] ?? null) === null
                && $item($was->getAttribute('item_id')) === null
                && $i === (int) $was->getAttribute('line_order')
                && (int) ($line['account_id'] ?? 0) === (int) $was->getAttribute('account_id'),
        ];

        foreach ($sameLine as $isSame) {
            foreach ($left as $key => $was) {
                foreach ($lines as $i => $line) {
                    if (! array_key_exists($column, $line) && $isSame($i, $line, $was)) {
                        $lines[$i][$column] = (int) $was->getAttribute($column);
                        unset($left[$key]);

                        break;
                    }
                }
            }
        }

        foreach ($lines as $i => $line) {
            $link = $item($line[$column] ?? null);
            $now = $item($line['item_id'] ?? null);
            $ordered = $link !== null ? $item($orderItems[$link] ?? null) : null;

            $lines[$i][$column] = $link !== null
                && array_key_exists($link, $orderItems)
                && ($now === null || $ordered === null || $now === $ordered) ? $link : null;
        }

        return $lines;
    }
}
