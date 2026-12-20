<?php

namespace App\Support\Sales;

use App\Enums\DocumentLineType;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use Illuminate\Support\Collection;

/**
 * An invoice's lines as a credit memo gives them back: without the Payment lines,
 * which belong to the invoice alone, and with the invoice's discount on the whole
 * document taken off each line.
 *
 * A credit memo has no such discount of its own. Left out, crediting a 1,000.00
 * invoice that was 10% off would give back 1,000.00 and its tax. So each line
 * carries its share of the discount ({@see DocumentDiscount::share()}) as its own,
 * and its tax is worked out on what is left, as the invoice's was. Crediting every
 * line unchanged then comes to exactly what the invoice charged, and crediting
 * part of one gives back that part of the discount.
 *
 * An invoice saved before 1.6.0 charged its tax on the price before the discount.
 * That tax is stated on its credit lines, because it is what the customer paid.
 */
final class InvoiceCreditLines
{
    /**
     * @return Collection<int, InvoiceLine> unsaved copies where the discount changes a line, otherwise the saved lines
     */
    public static function of(Invoice $invoice): Collection
    {
        $shares = $invoice->documentDiscountShares();
        $inclusive = (bool) $invoice->prices_include_tax;
        $amountKey = $inclusive ? 'line_total_cents' : 'line_subtotal_cents';
        $taxBeforeDiscount = DocumentDiscount::isOldWay($invoice);

        $lines = new Collection;
        $sinceSubtotal = 0;
        $previous = 0;

        foreach ($invoice->lines->values() as $i => $saved) {
            if ($saved->line_type === DocumentLineType::Payment) {
                continue;
            }

            if ($saved->line_type === DocumentLineType::Subtotal) {
                $previous = $sinceSubtotal;
                $sinceSubtotal = 0;
                $lines->push($saved);

                continue;
            }

            $amount = (int) $saved->getAttribute($amountKey) - $shares[$i];
            $lines->push($shares[$i] === 0 ? $saved : self::discounted($saved, $amount, $shares[$i], $previous, $inclusive, $taxBeforeDiscount));
            $sinceSubtotal += $amount;
            $previous = $amount;
        }

        return $lines;
    }

    /**
     * A copy of a line that comes to $amount, after its share of the discount.
     *
     * @param  int  $previous  the amount of the line above, which a percentage discount is taken of
     */
    private static function discounted(InvoiceLine $saved, int $amount, int $share, int $previous, bool $inclusive, bool $taxBeforeDiscount): InvoiceLine
    {
        $line = $saved->replicate();

        if ($saved->line_type === DocumentLineType::Discount) {
            // A percentage still follows the line above it, unless rounding the
            // shares put it a cent out: then it is the amount.
            $line->unit_price_cents = $amount;
            $line->rate_pct = $saved->rate_pct !== null && DocumentLineSequence::percentOf($previous, (string) $saved->rate_pct) === -$amount
                ? $saved->rate_pct
                : null;
        } elseif ($amount >= 0 && $share > 0) {
            $line->line_discount_pct = null;
            $line->line_discount_cents = (int) $saved->line_discount_cents + $share;
        } else {
            // A negative line (a coupon kept as its own line) takes no discount, so
            // its price is what is left of it.
            $line->quantity = 1;
            $line->unit_price_cents = $amount;
        }

        $tax = (int) $saved->line_tax_cents;
        $secondaryTax = (int) $saved->secondary_tax_cents;

        if ($taxBeforeDiscount) {
            $line->tax_override_cents = $saved->tax_code_id !== null ? $tax : null;
            $line->secondary_tax_override_cents = $saved->secondary_tax_code_id !== null ? $secondaryTax : null;
        }

        $line->line_subtotal_cents = $inclusive ? $amount - $tax - $secondaryTax : $amount;
        $line->line_total_cents = $inclusive ? $amount : $amount + $tax + $secondaryTax;

        return $line;
    }
}
