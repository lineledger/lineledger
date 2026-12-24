<?php

use App\Models\TaxCode;
use App\Services\Posting\TaxCalculator;

/*
 * TaxCalculator's two opt-in behaviours for sales documents that record tax
 * as another system charged it: prices that include tax, and a tax amount
 * stated per line. Pure arithmetic, so no database: tax codes are built in
 * memory with just a rate.
 */

function chargedTax(float $basisPoints): TaxCode
{
    return (new TaxCode)->forceFill(['rate_basis_points' => $basisPoints, 'code' => 'T', 'name' => 'Tax']);
}

/**
 * The four figures of a computed line, in one comparable row.
 *
 * @param  array<string, int>  $line
 * @return array{0: int, 1: int, 2: int, 3: int}
 */
function chargedFigures(array $line): array
{
    return [$line['subtotal_cents'], $line['tax_cents'], $line['secondary_tax_cents'], $line['total_cents']];
}

beforeEach(function () {
    $this->calc = new TaxCalculator;
});

// ---- prices that include tax ---------------------------------------------------

it('takes one tax out of a gross line, so the line total is exactly quantity × price', function () {
    // 3 × 10.00 at 20%: the line is worth 30.00, of which 5.00 is tax. Working
    // it out per unit instead (8.33 + 1.67, three times) would lose a cent.
    $line = $this->calc->line('3', 1000, chargedTax(2000), pricesIncludeTax: true);

    expect(chargedFigures($line))->toBe([2500, 500, 0, 3000]);
});

it('rounds the net half up when the rate does not divide the gross evenly', function () {
    // 3 × 9.99 = 29.97; ÷ 1.2 = 24.975, which rounds up to 24.98.
    expect(chargedFigures($this->calc->line('3', 999, chargedTax(2000), pricesIncludeTax: true)))->toBe([2498, 499, 0, 2997])
        // 10.00 ÷ 1.2 = 8.3333…
        ->and(chargedFigures($this->calc->line('1', 1000, chargedTax(2000), pricesIncludeTax: true)))->toBe([833, 167, 0, 1000])
        // 100.00 ÷ 1.09975 = 90.9298…
        ->and(chargedFigures($this->calc->line('1', 10000, chargedTax(997.5), pricesIncludeTax: true)))->toBe([9093, 907, 0, 10000]);
});

it('shares the tax between two tax codes in proportion to their rates', function () {
    // 100.00 ÷ 1.12 = 89.2857… so 10.71 of tax: 7/12 of it (6.2475 → 6.25) to
    // the second code, and what is left to the first.
    expect(chargedFigures($this->calc->line('1', 10000, chargedTax(500), secondaryTaxCode: chargedTax(700), pricesIncludeTax: true)))
        ->toBe([8929, 446, 625, 10000])
        // GST 5% + QST 9.975% on 114.98: exactly 100.00 + 5.00 + 9.98.
        ->and(chargedFigures($this->calc->line('1', 11498, chargedTax(500), secondaryTaxCode: chargedTax(997.5), pricesIncludeTax: true)))
        ->toBe([10000, 500, 998, 11498]);
});

it('rounds the second tax code\'s share half up and leaves the rest to the first, so equal rates give an odd cent to the second', function () {
    // 0.03 at 5% + 5%: the net is 0.03 (0.0273 rounds up), so there is no tax.
    expect(chargedFigures($this->calc->line('1', 3, chargedTax(500), secondaryTaxCode: chargedTax(500), pricesIncludeTax: true)))->toBe([3, 0, 0, 3])
        // 0.11 at 5% + 5%: one cent of tax, half each; the half rounds up to the
        // second code and the first keeps what is left, which is nothing.
        ->and(chargedFigures($this->calc->line('1', 11, chargedTax(500), secondaryTaxCode: chargedTax(500), pricesIncludeTax: true)))->toBe([10, 0, 1, 11])
        // 0.33 at 5% + 5%: three cents of tax, 1.5 each: 2 to the second, 1 to the first.
        ->and(chargedFigures($this->calc->line('1', 33, chargedTax(500), secondaryTaxCode: chargedTax(500), pricesIncludeTax: true)))->toBe([30, 1, 2, 33])
        // 11.11 at 5% + 5%: 1.01 of tax, 0.505 each: 0.51 to the second, 0.50 to the first.
        ->and(chargedFigures($this->calc->line('1', 1111, chargedTax(500), secondaryTaxCode: chargedTax(500), pricesIncludeTax: true)))->toBe([1010, 50, 51, 1111])
        // With unequal rates the rounding can fall either way: here the second
        // code's 7/12 of 0.05 is 0.0292, so it gets 0.03 and the first 0.02.
        ->and(chargedFigures($this->calc->line('1', 50, chargedTax(500), secondaryTaxCode: chargedTax(700), pricesIncludeTax: true)))->toBe([45, 2, 3, 50]);
});

it('takes a discount and a markup off the gross before it takes the tax out', function () {
    // 2 × 50.00 less 10% is 90.00 gross: 75.00 + 15.00 at 20%.
    $percent = $this->calc->line('2', 5000, chargedTax(2000), discountPct: '10', pricesIncludeTax: true);

    expect(chargedFigures($percent))->toBe([7500, 1500, 0, 9000])
        ->and($percent['discount_cents'])->toBe(1000);

    // 3 × 19.99 less a 5.00 coupon is 54.97 gross at 5% + 7%.
    $amount = $this->calc->line('3', 1999, chargedTax(500), 500, secondaryTaxCode: chargedTax(700), pricesIncludeTax: true);

    expect(chargedFigures($amount))->toBe([4908, 245, 344, 5497])
        ->and($amount['discount_cents'])->toBe(500);

    // 100.00 plus a 10% markup is 110.00 gross at 10%.
    $markup = $this->calc->line('1', 10000, chargedTax(1000), markupPct: '10', pricesIncludeTax: true);

    expect(chargedFigures($markup))->toBe([10000, 1000, 0, 11000])
        ->and($markup['markup_cents'])->toBe(1000);
});

it('keeps every part of a negative line negative', function () {
    // A discount line, or a credit memo's re-charge: −15.00 at 5%.
    expect(chargedFigures($this->calc->line('1', -1500, chargedTax(500), pricesIncludeTax: true)))->toBe([-1429, -71, 0, -1500])
        // The mirror of the positive line, cent for cent.
        ->and(chargedFigures($this->calc->line('1', 1500, chargedTax(500), pricesIncludeTax: true)))->toBe([1429, 71, 0, 1500])
        // A negative quantity, as on a credit memo, with two taxes.
        ->and(chargedFigures($this->calc->line('-1', 10000, chargedTax(500), secondaryTaxCode: chargedTax(700), pricesIncludeTax: true)))->toBe([-8929, -446, -625, -10000]);
});

it('leaves a line with no tax, or a tax of zero, all net', function () {
    expect(chargedFigures($this->calc->line('2', 2100, pricesIncludeTax: true)))->toBe([4200, 0, 0, 4200])
        ->and(chargedFigures($this->calc->line('2', 2100, chargedTax(0), secondaryTaxCode: chargedTax(0), pricesIncludeTax: true)))->toBe([4200, 0, 0, 4200])
        // A zero-rated code beside a real one takes none of the tax.
        ->and(chargedFigures($this->calc->line('1', 10500, chargedTax(0), secondaryTaxCode: chargedTax(500), pricesIncludeTax: true)))->toBe([10000, 0, 500, 10500])
        ->and(chargedFigures($this->calc->line('1', 10500, chargedTax(500), secondaryTaxCode: chargedTax(0), pricesIncludeTax: true)))->toBe([10000, 500, 0, 10500])
        ->and(chargedFigures($this->calc->line('0', 2100, chargedTax(500), pricesIncludeTax: true)))->toBe([0, 0, 0, 0]);
});

it('always splits a gross amount into parts that add back up to it, each with its sign', function () {
    // Property-style: many random quantities, prices, discounts, markups and
    // rate pairs. Seeded, so a failure can be reproduced.
    mt_srand(20261218);

    $rates = [0, 100, 250, 500, 600, 700, 800, 875, 997.5, 1000, 1200, 1300, 1400, 1500, 2000, 2100, 2500];
    $checked = 0;

    for ($i = 0; $i < 25000; $i++) {
        $primary = mt_rand(0, 9) === 0 ? null : chargedTax($rates[array_rand($rates)]);
        $secondary = mt_rand(0, 2) === 0 ? chargedTax(mt_rand(0, 3) === 0 ? mt_rand(1, 25000) / 10 : $rates[array_rand($rates)]) : null;

        $quantity = match (mt_rand(0, 3)) {
            0 => (string) mt_rand(1, 20),
            1 => number_format(mt_rand(1, 999999) / 10000, 4, '.', ''),
            2 => '-'.mt_rand(1, 12),
            default => number_format(mt_rand(1, 5000) / 100, 2, '.', ''),
        };
        $price = mt_rand(0, 9) === 0 ? -mt_rand(1, 500000) : mt_rand(0, 2500000);
        $discountPct = mt_rand(0, 3) === 0 ? (string) (mt_rand(0, 1000000) / 10000) : null;
        $discountCents = mt_rand(0, 3) === 0 ? mt_rand(0, 300000) : 0;
        $markupPct = mt_rand(0, 5) === 0 ? (string) (mt_rand(0, 5000) / 100) : null;

        $arguments = [$quantity, $price, $primary, $discountCents, $discountPct, 0, $markupPct, $secondary];

        // What the line's amount is, worked out the long-standing way with no tax.
        $gross = $this->calc->line($quantity, $price, null, $discountCents, $discountPct, 0, $markupPct)['subtotal_cents'];
        $line = $this->calc->line(...[...$arguments, true]);

        $label = "#{$i}: {$quantity} × {$price}, disc {$discountPct}%/{$discountCents}, markup {$markupPct}%, rates "
            .($primary?->rate_basis_points ?? '-').' + '.($secondary?->rate_basis_points ?? '-');

        expect($line['total_cents'])->toBe($gross, $label)
            ->and($line['subtotal_cents'] + $line['tax_cents'] + $line['secondary_tax_cents'])->toBe($gross, $label);

        foreach (['subtotal_cents', 'tax_cents', 'secondary_tax_cents'] as $part) {
            // Zero, or the sign of the gross: never the other way.
            expect($line[$part] === 0 || ($line[$part] <=> 0) === ($gross <=> 0))->toBeTrue("{$label}: {$part} is {$line[$part]} on a gross of {$gross}");
            expect(abs($line[$part]))->toBeLessThanOrEqual(abs($gross), $label);
        }

        // And the tax taken out is the tax the rates would put on that net,
        // give or take the cent that rounding moves.
        $onNet = ($primary?->taxFor($line['subtotal_cents']) ?? 0) + ($secondary?->taxFor($line['subtotal_cents']) ?? 0);
        $rate = (float) ($primary?->rate_basis_points ?? 0) + (float) ($secondary?->rate_basis_points ?? 0);
        $tolerance = 1 + (int) ceil($rate / 10000);

        expect(abs($line['tax_cents'] + $line['secondary_tax_cents'] - $onNet))->toBeLessThanOrEqual($tolerance, $label);

        $checked++;
    }

    expect($checked)->toBe(25000);
});

it('splits very large amounts without losing a cent', function () {
    // 9,223,372,036,854,775 is the largest whole number of cents PHP can
    // multiply by ten without overflowing; the split never multiplies by more
    // than the remainder, so it stays exact far beyond any real invoice.
    $gross = 900_000_000_000_000;
    $split = $this->calc->taxWithin($gross, chargedTax(500), chargedTax(997.5));

    expect($split['net_cents'] + $split['tax_cents'] + $split['secondary_tax_cents'])->toBe($gross)
        ->and($split['net_cents'])->toBe(782_778_864_970_646)
        ->and($split['tax_cents'])->toBe(39_138_943_248_532)
        ->and($split['secondary_tax_cents'])->toBe(78_082_191_780_822);
});

// ---- a stated tax ---------------------------------------------------------------

it('uses a stated tax in place of the computed one, and adds it on top of a net price', function () {
    // 100.00 at 5% would be 5.00; the shop charged 5.01.
    expect(chargedFigures($this->calc->line('1', 10000, chargedTax(500), taxOverrideCents: 501)))->toBe([10000, 501, 0, 10501])
        // Each code has its own: the second stated, the first computed.
        ->and(chargedFigures($this->calc->line('1', 10000, chargedTax(500), secondaryTaxCode: chargedTax(700), secondaryTaxOverrideCents: 699)))->toBe([10000, 500, 699, 11199])
        ->and(chargedFigures($this->calc->line('1', 10000, chargedTax(500), secondaryTaxCode: chargedTax(700), taxOverrideCents: 499, secondaryTaxOverrideCents: 701)))->toBe([10000, 499, 701, 11200])
        // Zero is a stated tax too: the shop charged none on this line.
        ->and(chargedFigures($this->calc->line('1', 10000, chargedTax(500), taxOverrideCents: 0)))->toBe([10000, 0, 0, 10000]);
});

it('takes a stated tax out of a gross price, leaving the net as the rest', function () {
    // 30.00 gross at 20% would split 25.00 + 5.00; the shop says 4.99 was tax.
    expect(chargedFigures($this->calc->line('3', 1000, chargedTax(2000), pricesIncludeTax: true, taxOverrideCents: 499)))->toBe([2501, 499, 0, 3000])
        // One stated, the other its computed share (6.25 of 10.71).
        ->and(chargedFigures($this->calc->line('1', 10000, chargedTax(500), secondaryTaxCode: chargedTax(700), pricesIncludeTax: true, taxOverrideCents: 450)))->toBe([8925, 450, 625, 10000])
        // A negative line with a stated negative tax.
        ->and(chargedFigures($this->calc->line('1', -1500, chargedTax(500), pricesIncludeTax: true, taxOverrideCents: -70)))->toBe([-1430, -70, 0, -1500]);
});

it('ignores a stated tax that has no tax code to belong to', function () {
    // SalesLineBuilder refuses this before it gets here; the calculator never
    // invents a tax with nowhere to post.
    expect(chargedFigures($this->calc->line('1', 10000, null, taxOverrideCents: 501, secondaryTaxOverrideCents: 7)))->toBe([10000, 0, 0, 10000])
        ->and(chargedFigures($this->calc->line('1', 10000, null, pricesIncludeTax: true, taxOverrideCents: 501)))->toBe([10000, 0, 0, 10000])
        ->and(chargedFigures($this->calc->line('1', 10000, chargedTax(500), secondaryTaxOverrideCents: 7)))->toBe([10000, 500, 0, 10500]);
});

// ---- everything else is as it was -----------------------------------------------

it('computes exactly as before for a caller that asks for neither', function () {
    // The purchase Actions (bills, purchase orders, vendor credits) call line()
    // with the eight arguments they always have. Held against the arithmetic
    // as it was written before the new arguments existed.
    mt_srand(4127);

    for ($i = 0; $i < 5000; $i++) {
        $quantity = number_format(mt_rand(-50000, 500000) / 10000, 4, '.', '');
        $price = mt_rand(-200000, 2000000);
        $primary = mt_rand(0, 4) === 0 ? null : chargedTax([0, 500, 700, 997.5, 1300, 2000][mt_rand(0, 5)]);
        $secondary = mt_rand(0, 2) === 0 ? chargedTax([700, 997.5, 800][mt_rand(0, 2)]) : null;
        $discountCents = mt_rand(0, 2) === 0 ? mt_rand(0, 100000) : 0;
        $discountPct = mt_rand(0, 2) === 0 ? (string) (mt_rand(0, 10000) / 100) : null;
        $markupCents = mt_rand(0, 4) === 0 ? mt_rand(0, 50000) : 0;
        $markupPct = mt_rand(0, 4) === 0 ? (string) (mt_rand(0, 20000) / 100) : null;

        // Rounded half away from zero since 1.6.0; the fraction was dropped before.
        $product = ((int) round(((float) $quantity) * 10000)) * $price;
        $gross = ($product <=> 0) * intdiv(abs($product) + 5000, 10000);
        $markup = max(0, $markupPct !== null ? (int) round($gross * ((float) $markupPct) / 100) : $markupCents);
        $base = $gross + $markup;
        $discount = max(0, min($discountPct !== null ? (int) round($base * ((float) $discountPct) / 100) : $discountCents, $base));
        $subtotal = $base - $discount;
        $tax = $primary ? $primary->taxFor($subtotal) : 0;
        $secondaryTax = $secondary ? $secondary->taxFor($subtotal) : 0;

        expect($this->calc->line($quantity, $price, $primary, $discountCents, $discountPct, $markupCents, $markupPct, $secondary))->toBe([
            'subtotal_cents' => $subtotal,
            'tax_cents' => $tax,
            'secondary_tax_cents' => $secondaryTax,
            'total_cents' => $subtotal + $tax + $secondaryTax,
            'discount_cents' => $discount,
            'markup_cents' => $markup,
        ]);
    }
});
