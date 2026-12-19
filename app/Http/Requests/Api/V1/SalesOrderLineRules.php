<?php

namespace App\Http\Requests\Api\V1;

/**
 * A sales order reports a line's quantity as `qty_ordered` (beside
 * `qty_invoiced` and `qty_backordered`) and takes it as `quantity`. So that an
 * order can be sent back as it was read, `qty_ordered` is taken as the
 * quantity when `quantity` is left out. Without it an item line sent back
 * fell to a quantity of 1, and a line with no item was refused.
 */
final class SalesOrderLineRules
{
    /**
     * The request's lines with `quantity` filled in from `qty_ordered` where
     * only that was sent. Anything that isn't a list of lines is returned as
     * it came, for validation to refuse.
     */
    public static function acceptQtyOrdered(mixed $lines): mixed
    {
        if (! is_array($lines)) {
            return $lines;
        }

        foreach ($lines as $index => $line) {
            if (is_array($line) && ! isset($line['quantity']) && isset($line['qty_ordered'])) {
                $lines[$index]['quantity'] = $line['qty_ordered'];
            }
        }

        return $lines;
    }
}
