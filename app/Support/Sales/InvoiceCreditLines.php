<?php

namespace App\Support\Sales;

use App\Enums\DocumentLineType;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use Illuminate\Database\Eloquent\Model;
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
 * Nor does a credit memo have a markup: a line that had one comes as a quantity of 1
 * at what the line came to in the end.
 *
 * An invoice saved before 1.6.0 charged its tax on the price before the discount.
 * That tax is stated on its credit lines, because it is what the customer paid.
 */
final class InvoiceCreditLines
{
    /**
     * @return Collection<int, InvoiceLine> unsaved copies where a discount or a markup changes a line, otherwise the saved lines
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
            $asSaved = $shares[$i] === 0 && (int) $saved->line_markup_cents === 0;
            $lines->push($asSaved ? $saved : self::creditable($saved, $amount, $shares[$i], $previous, $inclusive, $taxBeforeDiscount));
            $sinceSubtotal += $amount;
            $previous = $amount;
        }

        return $lines;
    }

    /**
     * The taxes a credit memo can state on a line whose amount they don't fit: the ones
     * its invoice charged on that very line, or that it was already saved with. An
     * invoice taxed before its discount, or with its tax stated as charged, can leave
     * a line nothing but its tax (1,000.00, 100% off, 50.00 of tax to pay), and that is
     * what there is to give back. None once the prices are switched between including
     * tax and not: the same amount is then another one.
     *
     * @param  ?Model  $source  the credit memo being saved again, or what a new one is made from
     * @param  bool  $pricesIncludeTax  whether the prices of the credit memo being saved do
     * @return array<string, true> by {@see taxKey()}
     */
    public static function chargedTaxes(?Model $source, bool $pricesIncludeTax): array
    {
        if ((bool) $source?->getAttribute('prices_include_tax') !== $pricesIncludeTax) {
            return [];
        }

        $lines = match (true) {
            $source instanceof Invoice => self::of($source),
            $source instanceof CreditMemo && $source->exists => $source->loadMissing('lines')->lines,
            default => [],
        };
        $amountKey = $pricesIncludeTax ? 'line_total_cents' : 'line_subtotal_cents';
        $charged = [];

        foreach ($lines as $line) {
            if ($line->tax_override_cents !== null || $line->secondary_tax_override_cents !== null) {
                $charged[self::taxKey($line->tax_code_id, $line->tax_override_cents, $line->secondary_tax_code_id, $line->secondary_tax_override_cents, (int) $line->getAttribute($amountKey))] = true;
            }
        }

        return $charged;
    }

    /** A line's two tax codes, the tax stated for each, and the amount that is a tax on. */
    public static function taxKey(?int $taxCodeId, ?int $tax, ?int $secondaryTaxCodeId, ?int $secondaryTax, int $amountCents): string
    {
        return implode('|', [$taxCodeId, $tax, $secondaryTaxCodeId, $secondaryTax, $amountCents]);
    }

    /**
     * A copy of a line that comes to $amount, after its share of the discount, in what
     * a credit memo line has.
     *
     * @param  int  $previous  the amount of the line above, which a percentage discount is taken of
     */
    private static function creditable(InvoiceLine $saved, int $amount, int $share, int $previous, bool $inclusive, bool $taxBeforeDiscount): InvoiceLine
    {
        $line = $saved->replicate();

        if ($saved->line_type === DocumentLineType::Discount) {
            // A percentage still follows the line above it, unless rounding the
            // shares put it a cent out: then it is the amount.
            $line->unit_price_cents = $amount;
            $line->rate_pct = $saved->rate_pct !== null && DocumentLineSequence::percentOf($previous, (string) $saved->rate_pct) === -$amount
                ? $saved->rate_pct
                : null;
        } elseif ($amount >= 0 && $share > 0 && (int) $saved->line_markup_cents === 0) {
            $line->line_discount_pct = null;
            $line->line_discount_cents = (int) $saved->line_discount_cents + $share;
        } else {
            // A line with a markup, or a negative one (a coupon kept as its own line),
            // which takes no discount: its price is what it comes to.
            $line->quantity = 1;
            $line->unit_price_cents = $amount;
            $line->line_discount_pct = null;
            $line->line_discount_cents = 0;
            $line->line_markup_pct = null;
            $line->line_markup_cents = 0;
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
