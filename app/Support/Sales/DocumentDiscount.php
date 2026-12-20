<?php

namespace App\Support\Sales;

use App\Models\Invoice;
use App\Models\TaxCode;
use App\Services\Posting\TaxCalculator;

/**
 * An invoice's discount on the whole document, and what it does to the tax.
 *
 * A discount given at the time of sale lowers the price the customer pays, so the
 * tax is worked out on what is left (CRA guide RC4022, "Volume discounts: at the
 * time of sale"; HMRC VAT Notice 700 §7.3.2(a), "Unconditional discounts"). The
 * discount is shared over all the lines in proportion to their amounts (so an
 * exempt line takes its part, and a negative line a negative one), to the cent, and
 * each line's two taxes are worked out on its amount less its share. A tax stated
 * for a line is what was charged: it is never reduced.
 *
 * What is stored, for a discounted invoice:
 *  - line_subtotal_cents, as without the discount: the line's amount before tax;
 *  - line_tax_cents and secondary_tax_cents, the tax after the discount;
 *  - document_discount_cents, what the discount takes off subtotal_cents, before
 *    tax. So the total is always subtotal + tax - discount, the discount posts to
 *    Sales Discounts, and what is left is what the tax was charged on.
 * Where prices include tax the percentage comes off the prices shown, and the amount
 * stored is the part of that which isn't tax (a 113.00 line with 13% HST and 10% off:
 * subtotal 100.00, discount 10.00, tax 11.70, total 101.70). That part is negative
 * where the tax falls by more than the whole discount: a large line without tax takes
 * its share the other way (1,000.00 with 20% VAT in it and -900.00 without any, 10% off:
 * the customer pays 10.00 less, the VAT is 16.67 less, so the discount stored is -6.67).
 *
 * Invoices saved before 1.6.0 charged tax on the price before the discount. They may
 * have been sent, paid and filed, so they keep that ($reducesTax false, the invoice's
 * document_discount_reduces_tax column) until somebody changes the discount or asks
 * for the tax to be worked out after it: {@see forInvoice()}.
 */
final readonly class DocumentDiscount
{
    /**
     * @param  ?string  $percent  of the lines' amounts; wins over the amount
     * @param  int  $amountCents  a fixed amount off the lines' amounts
     */
    public function __construct(
        public ?string $percent,
        public int $amountCents,
        public bool $reducesTax = true,
    ) {}

    /**
     * The discount an invoice is being saved with. Its tax is worked out after the
     * discount, unless the invoice is an older one saved the other way whose discount
     * is not being changed ($moveToNewWay asks for it all the same).
     */
    public static function forInvoice(?Invoice $existing, mixed $percent, int $amountCents, bool $moveToNewWay = false): self
    {
        $percent = $percent === null || $percent === '' ? null : (string) $percent;
        $amountCents = $percent === null ? max(0, $amountCents) : 0;

        $keepsOldWay = ! $moveToNewWay
            && $existing !== null
            && $existing->exists
            && self::isOldWay($existing)
            && self::sameDiscount($existing, $percent, $amountCents);

        return new self($percent, $amountCents, ! $keepsOldWay);
    }

    /** A discounted invoice whose tax was worked out before its discount. */
    public static function isOldWay(Invoice $invoice): bool
    {
        return (int) $invoice->document_discount_cents !== 0 && ! $invoice->document_discount_reduces_tax;
    }

    private static function sameDiscount(Invoice $existing, ?string $percent, int $amountCents): bool
    {
        $saved = $existing->document_discount_pct;

        if ($percent === null || $saved === null) {
            return $percent === null && $saved === null && $amountCents === (int) $existing->document_discount_cents;
        }

        // At the four decimals the column holds.
        return (int) round((float) $percent * 10000) === (int) round((float) $saved * 10000);
    }

    /**
     * What it takes off the lines' amounts as they are shown: before tax, or
     * including it where prices include tax. Never more than they come to.
     */
    public function off(int $amountsCents): int
    {
        $off = $this->percent !== null
            ? (int) round($amountsCents * (float) $this->percent / 100)
            : $this->amountCents;

        return max(0, min($off, $amountsCents));
    }

    /**
     * Work the lines' tax out again after the discount. Takes and returns
     * {@see DocumentLineSequence::compute()}'s lines; only the taxes change, and the
     * line's total with them where tax is added on top.
     *
     * @template TRow of array{subtotal_cents: int, tax_cents: int, secondary_tax_cents: int, total_cents: int, ...}
     *
     * @param  list<TRow>  $rows
     * @param  list<array{0: ?TaxCode, 1: ?TaxCode, 2: ?int, 3: ?int}>  $taxes  each line's two tax codes and the tax stated for each
     * @return list<TRow>
     */
    public function taxAfter(array $rows, array $taxes, TaxCalculator $calculator, bool $pricesIncludeTax): array
    {
        if (! $this->reducesTax) {
            return $rows;
        }

        $amounts = array_column($rows, $pricesIncludeTax ? 'total_cents' : 'subtotal_cents');
        $off = $this->off(array_sum($amounts));

        if ($off === 0) {
            return $rows;
        }

        foreach (self::share($off, $amounts) as $i => $share) {
            [$taxCode, $secondaryTaxCode, $stated, $secondaryStated] = $taxes[$i];
            $tax = $calculator->taxOn($amounts[$i] - $share, $taxCode, $secondaryTaxCode, $pricesIncludeTax, $stated, $secondaryStated);

            $rows[$i]['tax_cents'] = $tax['tax_cents'];
            $rows[$i]['secondary_tax_cents'] = $tax['secondary_tax_cents'];

            if (! $pricesIncludeTax) {
                $rows[$i]['total_cents'] = $rows[$i]['subtotal_cents'] + $tax['tax_cents'] + $tax['secondary_tax_cents'];
            }
        }

        return $rows;
    }

    /**
     * The invoice's document_discount_cents, from its lines' totals once taxAfter()
     * has run. Below zero where the tax falls by more than the discount (see above).
     *
     * @param  int  $subtotalCents  the lines' amounts before tax
     * @param  int  $taxCents  their taxes
     * @param  int  $totalCents  their totals: where prices include tax, what the prices multiply out to
     */
    public function cents(int $subtotalCents, int $taxCents, int $totalCents, bool $pricesIncludeTax): int
    {
        if (! $pricesIncludeTax) {
            return $this->off($subtotalCents);
        }

        $off = $this->off($totalCents);

        // The prices less the discount are what the customer pays, tax included.
        // What the discount took off the net is the rest.
        return $this->reducesTax ? $subtotalCents + $taxCents - ($totalCents - $off) : $off;
    }

    /**
     * A stored discount as the screens show it: in brackets, because it comes off the
     * subtotal, and plain where it adds to it.
     */
    public static function shown(int $cents): string
    {
        $amount = number_format(abs($cents) / 100, 2);

        return $cents > 0 ? "({$amount})" : $amount;
    }

    /**
     * Share an amount over weights in proportion, to the cent: each share is rounded
     * down and the cents left over go to the largest remainders, the first line first
     * where two are equal. The shares add up to the amount exactly, take their
     * weight's sign and are never larger than it. Nothing when the weights don't come
     * to more than zero.
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    public static function share(int $cents, array $weights): array
    {
        $total = array_sum($weights);

        if ($cents <= 0 || $total <= 0) {
            return array_fill(0, count($weights), 0);
        }

        $shares = [];
        $remainders = [];

        // bcmath, as the products can pass what an integer holds.
        foreach ($weights as $i => $weight) {
            $product = bcmul((string) $cents, (string) $weight, 0);
            $share = (int) bcdiv($product, (string) $total, 0);
            $remainder = (int) bcmod($product, (string) $total, 0);

            if ($remainder < 0) {
                $share--;
                $remainder += $total;
            }

            $shares[$i] = $share;
            $remainders[$i] = $remainder;
        }

        $left = $cents - array_sum($shares);
        arsort($remainders);

        foreach (array_slice(array_keys($remainders), 0, $left) as $i) {
            $shares[$i]++;
        }

        return $shares;
    }
}
