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
 * replaces, the closest match first: see {@see self::carry()}. The pieces of a line
 * that was split share its link, up to the quantity it had.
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
        $saved = $invoice->lines()->get();
        $links = $saved->pluck('sales_order_line_id')->filter();

        $orderItems = $invoice->sales_order_id === null && $links->isEmpty() ? [] : SalesOrderLine::query()
            ->where('sales_order_id', $invoice->sales_order_id)
            ->orWhereIn('id', $links)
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
        $saved = $bill->lines()->get();
        $links = $saved->pluck('purchase_order_line_id')->filter();

        $orderItems = $bill->purchase_order_id === null && $links->isEmpty() ? [] : PurchaseOrderLine::query()
            ->where('purchase_order_id', $bill->purchase_order_id)
            ->orWhereIn('id', $links)
            ->pluck('item_id', 'id')
            ->all();

        return self::carry('purchase_order_line_id', array_values($lines), $saved, $orderItems);
    }

    /**
     * Matches the lines that say nothing to the saved ones. All of them are tried
     * on one rule before any is tried on a looser one, so a line that was only
     * moved never loses its link to one that was changed. Saved lines without a
     * link take part too: the line that replaces one is not from the order either.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  Collection<int, InvoiceLine>|Collection<int, BillLine>  $saved  the lines being replaced
     * @param  array<int, mixed>  $orderItems  the item of each order line a link may go to
     * @return list<array<string, mixed>>
     */
    private static function carry(string $column, array $lines, Collection $saved, array $orderItems): array
    {
        $saved = $orderItems === [] ? [] : $saved->sortBy('line_order')->values()->all();

        // Saved lines nothing has replaced yet, and what each still has of its
        // quantity (in ten-thousandths, as stored) once something has.
        $free = array_fill_keys(array_keys($saved), true);
        $room = array_map(fn (InvoiceLine|BillLine $was): int => self::quantity($was->getAttribute('quantity')), $saved);

        $take = function (int $i, int $key) use (&$lines, &$free, &$room, $saved, $column): void {
            $lines[$i][$column] ??= $saved[$key]->getAttribute($column);
            $room[$key] -= self::quantity($lines[$i]['quantity'] ?? 1);
            unset($free[$key]);
        };

        foreach ($lines as $i => $line) {
            foreach ($saved as $key => $was) {
                if (isset($line[$column], $free[$key]) && (int) $line[$column] === (int) $was->getAttribute($column)) {
                    $take($i, $key);

                    break;
                }
            }
        }

        // One new line for one saved line.
        $replace = function (array $on) use (&$lines, &$free, $saved, $column, $take): void {
            foreach ($saved as $key => $was) {
                foreach ($lines as $i => $line) {
                    if (isset($free[$key]) && ! array_key_exists($column, $line) && self::matches($i, $line, $was, $on)) {
                        $take($i, $key);
                    }
                }
            }
        };

        // More pieces of a saved line that already has its replacement.
        $split = function (array $on) use (&$lines, &$free, &$room, $saved, $column, $take): void {
            foreach ($lines as $i => $line) {
                foreach ($saved as $key => $was) {
                    $quantity = self::quantity($line['quantity'] ?? 1);

                    if (! isset($free[$key]) && ! array_key_exists($column, $line) && $quantity > 0 && $quantity <= $room[$key] && self::matches($i, $line, $was, $on)) {
                        $take($i, $key);

                        break;
                    }
                }
            }
        };

        foreach ([['item', 'description'], ['item']] as $same) {
            $replace([...$same, 'quantity', 'price']);
            $replace([...$same, 'price']);
            $replace([...$same, 'quantity']);
            $split([...$same, 'price']);
            $replace($same);
            $split($same);
        }

        $replace(['place']);

        foreach ($lines as $i => $line) {
            $link = self::id($line[$column] ?? null);
            $now = self::id($line['item_id'] ?? null);
            $ordered = $link !== null ? self::id($orderItems[$link] ?? null) : null;

            $lines[$i][$column] = $link !== null
                && array_key_exists($link, $orderItems)
                && ($now === null || $ordered === null || $now === $ordered) ? $link : null;
        }

        return $lines;
    }

    /**
     * Whether a new line is like a saved one in every way named. A line without an
     * item is only known by its description or, as a last resort, by its place and
     * account.
     *
     * @param  array<string, mixed>  $line
     * @param  list<string>  $on  item, description, quantity, price or place
     */
    private static function matches(int $i, array $line, InvoiceLine|BillLine $was, array $on): bool
    {
        $item = self::id($line['item_id'] ?? null);
        $description = trim((string) ($line['description'] ?? null));

        if ($item !== self::id($was->getAttribute('item_id'))) {
            return false;
        }

        if ($on === ['place']) {
            return $item === null
                && $i === (int) $was->getAttribute('line_order')
                && self::sameAccount($line, $was);
        }

        // Two lines with neither are alike only if something else says so.
        if ($item === null && (! in_array('description', $on, true) || ($description === '' && (count($on) < 3 || ! self::sameAccount($line, $was))))) {
            return false;
        }

        return (! in_array('description', $on, true) || $description === trim((string) $was->getAttribute('description')))
            && (! in_array('quantity', $on, true) || self::quantity($line['quantity'] ?? 1) === self::quantity($was->getAttribute('quantity')))
            && (! in_array('price', $on, true) || (isset($line['unit_price_cents']) && (int) $line['unit_price_cents'] === (int) $was->getAttribute('unit_price_cents')));
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private static function sameAccount(array $line, InvoiceLine|BillLine $was): bool
    {
        return self::id($line['account_id'] ?? null) === self::id($was->getAttribute('account_id'));
    }

    private static function id(mixed $id): ?int
    {
        return is_numeric($id) ? (int) $id : null;
    }

    /** A quantity in ten-thousandths, the four decimals it is stored with. */
    private static function quantity(mixed $quantity): int
    {
        return is_numeric($quantity) ? (int) round((float) $quantity * 10000) : 0;
    }
}
