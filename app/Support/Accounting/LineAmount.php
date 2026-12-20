<?php

namespace App\Support\Accounting;

use App\Models\TaxCode;

/**
 * A line's quantity × unit price in whole cents: the one place it is worked out,
 * for every document, the forms' totals, the API and the MCP previews.
 *
 * The rule: the quantity counts to four decimals (what a line stores), the unit
 * price is whole cents, and the product is rounded half up to the cent, away from
 * zero when it is negative. So 2.5 × 3.33 is 8.33, not 8.32, and -2.5 × 3.33 is
 * -8.33: a credit for a line comes to exactly what the line did. Tax rounds the
 * same way ({@see TaxCode::taxFor()}). Integer arithmetic only.
 *
 * Before 1.6.0 the fraction was dropped instead ({@see dropped()}). A document
 * saved then keeps its amounts: {@see KeptLineAmounts}.
 */
final class LineAmount
{
    /** A quantity's four decimals, as a whole number. */
    private const int QUANTITY_SCALE = 10000;

    public static function cents(string|int|float $quantity, int $unitPriceCents): int
    {
        $product = self::scaledQuantity($quantity) * $unitPriceCents;
        $cents = intdiv(abs($product) + intdiv(self::QUANTITY_SCALE, 2), self::QUANTITY_SCALE);

        return $product < 0 ? -$cents : $cents;
    }

    /**
     * The amount as it was worked out before 1.6.0, with any fraction of a cent
     * dropped. Only for telling which saved lines were worked out that way.
     */
    public static function dropped(string|int|float $quantity, int $unitPriceCents): int
    {
        return intdiv(self::scaledQuantity($quantity) * $unitPriceCents, self::QUANTITY_SCALE);
    }

    /** The quantity in ten-thousandths, so "1" and "1.0000" are the same quantity. */
    public static function scaledQuantity(string|int|float $quantity): int
    {
        return (int) round(((float) $quantity) * self::QUANTITY_SCALE);
    }
}
