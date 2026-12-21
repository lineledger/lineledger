<?php

namespace App\Services\Posting;

use App\Models\TaxCode;
use App\Rules\LineAmountFits;
use App\Support\Accounting\KeptLineAmounts;
use App\Support\Accounting\LineAmount;
use App\Support\Sales\DocumentDiscount;
use Illuminate\Validation\ValidationException;

/**
 * Computes line subtotal/tax/total cents from raw decimal-string quantity,
 * cent-integer unit price, an optional per-line discount, and an optional tax code.
 * Quantity * unit price is done in cents ({@see LineAmount}: rounded half up); the
 * discount is subtracted before tax, so the returned subtotal is net of discount and
 * tax applies to the discounted amount. An invoice's discount on the whole document
 * is worked out afterwards, over all its lines ({@see DocumentDiscount}).
 *
 * Two things are opt-in, for the sales documents that record tax as another
 * system already charged it (invoices, sales receipts, credit memos). Purchase
 * documents call line() without them and compute exactly as they always have:
 *
 *  - $pricesIncludeTax: the price is the gross price, so the line's amount
 *    after markup and discount IS its total, and the tax is taken out of it
 *    ({@see taxWithin()}) instead of added on top.
 *  - $taxOverrideCents / $secondaryTaxOverrideCents: the tax for the line's
 *    first and second tax code, used in place of the computed amount.
 */
class TaxCalculator
{
    /**
     * A tax rate of 100%, in the unit {@see rateUnits()} returns: thousandths
     * of a basis point, the precision a tax code's rate is stored to (QST's
     * 9.975% is 997.5 basis points, 997,500 units).
     */
    private const int FULL_RATE = 10_000_000;

    /**
     * The most a line's quantity times price can come to and still be worked
     * out here: ten thousand times it (quantities have four decimals) has to
     * fit an integer. The forms and the API stop a line long before that.
     */
    private const int MAX_WORKABLE_CENTS = 900_000_000_000_000;

    /**
     * Resolve and apply a per-line markup then discount before tax.
     *
     * Markup ($markupPct e.g. "10", or fixed $markupCents) is added to the gross first;
     * the discount ($discountPct or $discountCents) is then taken off the marked-up base.
     * Percent wins over the fixed amount for each. The discount is clamped to [0, base]
     * so a line can never invert. The returned subtotal_cents is the net amount callers
     * persist and the GL posters sum — markup raises that line's own income, so no
     * separate account is needed (a document-level discount is handled by the poster).
     *
     * A line can carry a second tax (e.g. GST + PST/QST in a PST/QST province);
     * the secondary tax is computed on the same discounted subtotal and tracked
     * separately so the two never merge into one combined rate.
     *
     * A tax override is the tax for its tax code as stated, and is ignored when
     * the line has no such code (callers refuse that before they get here).
     * With $pricesIncludeTax the returned total_cents is exactly the amount
     * after markup and discount, and subtotal_cents is that less the two taxes.
     *
     * $kept is what a document being saved again keeps of its old amounts, and what a
     * line made from part of an order takes of the order's.
     *
     * @return array{subtotal_cents: int, tax_cents: int, secondary_tax_cents: int, total_cents: int, discount_cents: int, markup_cents: int}
     *
     * @throws ValidationException a line too large to work out
     */
    public function line(
        string $quantity,
        int $unitPriceCents,
        ?TaxCode $taxCode = null,
        int $discountCents = 0,
        ?string $discountPct = null,
        int $markupCents = 0,
        ?string $markupPct = null,
        ?TaxCode $secondaryTaxCode = null,
        bool $pricesIncludeTax = false,
        ?int $taxOverrideCents = null,
        ?int $secondaryTaxOverrideCents = null,
        ?KeptLineAmounts $kept = null,
    ): array {
        if (($problem = LineAmountFits::problem($quantity, $unitPriceCents, self::MAX_WORKABLE_CENTS)) !== null) {
            throw ValidationException::withMessages(['lines' => $problem]);
        }

        $gross = $kept?->cents($quantity, $unitPriceCents) ?? LineAmount::cents($quantity, $unitPriceCents);

        $part = $pricesIncludeTax || $markupCents !== 0 || (float) $markupPct !== 0.0
            ? null
            : $kept?->part($quantity, $unitPriceCents, null, $discountPct, $discountCents, $taxCode, $secondaryTaxCode);
        $gross = $part?->amount($gross, LineAmount::scaledQuantity($quantity)) ?? $gross;

        $markup = $markupPct !== null && $markupPct !== ''
            ? (int) round($gross * ((float) $markupPct) / 100)
            : $markupCents;
        $markup = max(0, $markup);

        $base = $gross + $markup;

        $discount = $discountCents;

        if ($discountPct !== null && $discountPct !== '') {
            $discount = (int) round($base * ((float) $discountPct) / 100);
            $discount = $part?->discount($discount, $base) ?? $discount;
        }

        $discount = max(0, min($discount, $base));

        $subtotal = $base - $discount;

        $tax = $this->taxOn($subtotal, $taxCode, $secondaryTaxCode, $pricesIncludeTax, $taxOverrideCents, $secondaryTaxOverrideCents);

        $row = [
            'subtotal_cents' => $tax['net_cents'],
            'tax_cents' => $tax['tax_cents'],
            'secondary_tax_cents' => $tax['secondary_tax_cents'],
            'total_cents' => $tax['net_cents'] + $tax['tax_cents'] + $tax['secondary_tax_cents'],
            'discount_cents' => $discount,
            'markup_cents' => $markup,
        ];

        return $part?->withTax($row, $taxOverrideCents !== null, $secondaryTaxOverrideCents !== null) ?? $row;
    }

    /**
     * The two taxes on an amount, and the net they leave. Added on top, the net is
     * the amount itself. With $pricesIncludeTax the amount is the gross: the tax
     * comes out of it and what is left is the net, so the three always add back up
     * to the gross. A stated tax is used for its tax code in place of the computed one.
     *
     * @return array{net_cents: int, tax_cents: int, secondary_tax_cents: int}
     */
    public function taxOn(
        int $amountCents,
        ?TaxCode $taxCode,
        ?TaxCode $secondaryTaxCode = null,
        bool $pricesIncludeTax = false,
        ?int $taxOverrideCents = null,
        ?int $secondaryTaxOverrideCents = null,
    ): array {
        $computed = $pricesIncludeTax
            ? $this->taxWithin($amountCents, $taxCode, $secondaryTaxCode)
            : ['tax_cents' => $taxCode?->taxFor($amountCents) ?? 0, 'secondary_tax_cents' => $secondaryTaxCode?->taxFor($amountCents) ?? 0];

        $tax = $taxCode ? ($taxOverrideCents ?? $computed['tax_cents']) : 0;
        $secondaryTax = $secondaryTaxCode ? ($secondaryTaxOverrideCents ?? $computed['secondary_tax_cents']) : 0;

        return [
            'net_cents' => $pricesIncludeTax ? $amountCents - $tax - $secondaryTax : $amountCents,
            'tax_cents' => $tax,
            'secondary_tax_cents' => $secondaryTax,
        ];
    }

    /**
     * The tax inside an amount that already includes it, for a document whose
     * prices include tax.
     *
     * The net is the gross divided by (1 + the two rates together), rounded
     * half away from zero as {@see TaxCode::taxFor()} rounds; the tax is the
     * gross less that. Two tax codes share the tax in proportion to their
     * rates: the second code's share is rounded to the cent, half up, and the
     * first takes the rest (so when equal rates split an odd number of cents,
     * the extra cent is the second's). So net + tax + secondary tax equals the
     * gross exactly, and each has the gross's sign or is zero (a Discount line
     * or a credit memo's re-charge is negative throughout).
     *
     * Integer arithmetic only: the rates are scaled to whole numbers and each
     * division is done on a remainder, so no intermediate value can lose
     * cents to a float or overflow.
     *
     * @return array{net_cents: int, tax_cents: int, secondary_tax_cents: int}
     */
    public function taxWithin(int $grossCents, ?TaxCode $taxCode, ?TaxCode $secondaryTaxCode = null): array
    {
        $rate = self::rateUnits($taxCode);
        $secondaryRate = self::rateUnits($secondaryTaxCode);
        $combined = $rate + $secondaryRate;

        if ($grossCents === 0 || $combined === 0) {
            return ['net_cents' => $grossCents, 'tax_cents' => 0, 'secondary_tax_cents' => 0];
        }

        $sign = $grossCents < 0 ? -1 : 1;
        $gross = abs($grossCents);

        $net = self::multiplyThenDivide($gross, self::FULL_RATE, self::FULL_RATE + $combined);
        $tax = $gross - $net;
        $secondaryTax = self::multiplyThenDivide($tax, $secondaryRate, $combined);

        return [
            'net_cents' => $sign * $net,
            'tax_cents' => $sign * ($tax - $secondaryTax),
            'secondary_tax_cents' => $sign * $secondaryTax,
        ];
    }

    /**
     * A tax code's rate as a whole number of thousandths of a basis point
     * (5% = 500 basis points = 500,000). Zero for no code or a rate of zero.
     */
    private static function rateUnits(?TaxCode $taxCode): int
    {
        if ($taxCode === null) {
            return 0;
        }

        return max(0, (int) round(((float) $taxCode->rate_basis_points) * 1000));
    }

    /**
     * $amount × $numerator ÷ $denominator, rounded half up, for non-negative
     * integers with $numerator no larger than $denominator. The whole multiples
     * of the denominator are divided first and only the remainder is
     * multiplied, so the product stays far inside an integer.
     */
    private static function multiplyThenDivide(int $amount, int $numerator, int $denominator): int
    {
        $whole = intdiv($amount, $denominator) * $numerator;
        $product = ($amount % $denominator) * $numerator;
        $quotient = intdiv($product, $denominator);

        if (2 * ($product % $denominator) >= $denominator) {
            $quotient++;
        }

        return $whole + $quotient;
    }
}
