<?php

use App\Models\TaxCode;
use App\Services\Posting\TaxCalculator;
use App\Support\Sales\DocumentDiscount;
use App\Support\Sales\DocumentLineSequence;

/*
 * How an invoice's discount on the whole document is shared over its lines, and
 * what it does to their tax. Pure arithmetic: no database.
 */

function discountTaxCode(float $basisPoints): TaxCode
{
    return (new TaxCode)->forceFill(['rate_basis_points' => $basisPoints, 'code' => 'T', 'name' => 'Tax']);
}

it('shares a discount by value, with the cents left over going to the largest remainders', function (int $cents, array $weights, array $shares) {
    expect(DocumentDiscount::share($cents, $weights))->toBe($shares);
})->with([
    'evenly' => [1000, [5000, 5000], [500, 500]],
    'a cent over goes to the first of two equal lines' => [1, [5000, 5000], [1, 0]],
    'to the largest remainders' => [100, [3333, 3333, 3334], [33, 33, 34]],
    'a negative line takes a negative share' => [900, [10000, -1000], [1000, -100]],
    'a line worth nothing takes nothing' => [500, [0, 5000, 0], [0, 500, 0]],
    'the whole of it' => [4999, [4000, 1000, -1], [4000, 1000, -1]],
    'nothing to share over' => [500, [1000, -1000], [0, 0]],
    'no discount' => [0, [1000, 2000], [0, 0]],
]);

it('always shares out exactly the discount, and never more of a line than it is worth', function () {
    mt_srand(700);

    for ($i = 0; $i < 2000; $i++) {
        $weights = [];

        for ($line = mt_rand(1, 12); $line > 0; $line--) {
            $weights[] = mt_rand(0, 5) === 0 ? -mt_rand(0, 900000) : mt_rand(0, 99999999999);
        }

        $total = array_sum($weights);

        if ($total <= 0) {
            continue;
        }

        $shares = DocumentDiscount::share($cents = mt_rand(1, $total), $weights);
        expect(array_sum($shares))->toBe($cents);

        foreach ($weights as $position => $weight) {
            expect(abs($shares[$position]))->toBeLessThanOrEqual(abs($weight))
                ->and($shares[$position] * $weight)->toBeGreaterThanOrEqual(0);
        }
    }
});

it('works every line\'s tax out on its amount less its share', function () {
    $lines = [
        ['quantity' => '1', 'unit_price_cents' => 10000, 'tax_code' => discountTaxCode(500), 'secondary_tax_code' => discountTaxCode(700)],
        ['quantity' => '1', 'unit_price_cents' => 5000],
        ['quantity' => '1', 'unit_price_cents' => -2000, 'tax_code' => discountTaxCode(500)],
        // Stated as charged: not reduced.
        ['quantity' => '1', 'unit_price_cents' => 7000, 'tax_code' => discountTaxCode(500), 'tax_override_cents' => 350],
    ];

    $rows = DocumentLineSequence::compute($lines, new TaxCalculator, discount: new DocumentDiscount('10', 0));

    expect(array_map(fn (array $row): array => [$row['subtotal_cents'], $row['tax_cents'], $row['secondary_tax_cents'], $row['total_cents']], $rows))->toBe([
        [10000, 450, 630, 11080],
        [5000, 0, 0, 5000],
        [-2000, -90, 0, -2090],
        [7000, 350, 0, 7350],
    ]);
});

it('takes a percentage off prices that include tax, and stores the part that is not tax', function () {
    $discount = new DocumentDiscount('10', 0);
    [$row] = DocumentLineSequence::compute([['quantity' => '1', 'unit_price_cents' => 11300, 'tax_code' => discountTaxCode(1300)]], new TaxCalculator, pricesIncludeTax: true, discount: $discount);

    // 113.00 less 10% is 101.70, of which 11.70 is tax.
    expect([$row['subtotal_cents'], $row['tax_cents'], $row['total_cents']])->toBe([10000, 1170, 11300])
        ->and($discount->cents(10000, 1170, 11300, pricesIncludeTax: true))->toBe(1000);
});

it('stores a negative part where a large line without tax outweighs the net of the others', function () {
    $discount = new DocumentDiscount('10', 0);
    $rows = DocumentLineSequence::compute([
        ['quantity' => '1', 'unit_price_cents' => 100000, 'tax_code' => discountTaxCode(2000)],
        ['quantity' => '1', 'unit_price_cents' => -90000],
    ], new TaxCalculator, pricesIncludeTax: true, discount: $discount);

    // 100.00 less 10% is 90.00, of which 150.00 is tax: the rest went from -66.67 to -60.00.
    expect(array_sum(array_column($rows, 'subtotal_cents')))->toBe(-6667)
        ->and(array_sum(array_column($rows, 'tax_cents')))->toBe(15000)
        ->and($discount->cents(-6667, 15000, 10000, pricesIncludeTax: true))->toBe(-667);
});

it('always takes exactly the percentage off what the customer pays, whatever the lines are', function () {
    mt_srand(479);
    $negative = 0;

    for ($i = 0; $i < 3000; $i++) {
        $inclusive = mt_rand(0, 1) === 1;
        $lines = [];

        for ($line = mt_rand(1, 6); $line > 0; $line--) {
            // A coupon or deposit line, often a large one, and often without tax.
            $isNegative = mt_rand(0, 2) === 0;
            $lines[] = [
                'quantity' => (string) (mt_rand(1, 40000) / 10000),
                'unit_price_cents' => $isNegative ? -mt_rand(0, 90000) : mt_rand(0, 100000),
                'tax_code' => mt_rand(0, 4) < ($isNegative ? 1 : 4) ? discountTaxCode([500, 1300, 2000][mt_rand(0, 2)]) : null,
                'secondary_tax_code' => mt_rand(0, 4) === 0 ? discountTaxCode(997.5) : null,
            ];
        }

        $before = DocumentLineSequence::compute($lines, new TaxCalculator, pricesIncludeTax: $inclusive);

        // A deposit already paid, taken off without tax, that leaves little to pay.
        if (mt_rand(0, 3) === 0 && ($sum = array_sum(array_column($before, 'total_cents'))) > 0) {
            $lines[] = ['quantity' => '1', 'unit_price_cents' => -mt_rand(intdiv($sum, 2), $sum), 'tax_code' => null, 'secondary_tax_code' => null];
            $before = DocumentLineSequence::compute($lines, new TaxCalculator, pricesIncludeTax: $inclusive);
        }

        $amounts = array_column($before, $inclusive ? 'total_cents' : 'subtotal_cents');
        $discount = new DocumentDiscount((string) (mt_rand(1, 10000) / 100), 0);
        $off = $discount->off(array_sum($amounts));
        $rows = DocumentLineSequence::compute($lines, new TaxCalculator, pricesIncludeTax: $inclusive, discount: $discount);

        $subtotal = array_sum(array_column($rows, 'subtotal_cents'));
        $tax = array_sum(array_column($rows, 'tax_cents')) + array_sum(array_column($rows, 'secondary_tax_cents'));
        $cents = $discount->cents($subtotal, $tax, array_sum(array_column($rows, 'total_cents')), $inclusive);
        $negative += $cents < 0 ? 1 : 0;

        // What is left of each amount, and the tax on it.
        $expectedTax = 0;

        foreach (DocumentDiscount::share($off, $amounts) as $position => $share) {
            $on = (new TaxCalculator)->taxOn($amounts[$position] - $share, $lines[$position]['tax_code'], $lines[$position]['secondary_tax_code'], $inclusive);
            $expectedTax += $on['tax_cents'] + $on['secondary_tax_cents'];
        }

        expect($subtotal + $tax - $cents)->toBe(array_sum($amounts) - $off + ($inclusive ? 0 : $tax))
            ->and($tax)->toBe($expectedTax);
    }

    // The shapes include the one above.
    expect($negative)->toBeGreaterThan(50);
});

it('leaves the tax alone on an invoice that keeps it as it was charged', function () {
    $lines = [['quantity' => '1', 'unit_price_cents' => 100000, 'tax_code' => discountTaxCode(1300)]];
    $oldWay = new DocumentDiscount('10', 0, reducesTax: false);

    expect(DocumentLineSequence::compute($lines, new TaxCalculator, discount: $oldWay))
        ->toBe(DocumentLineSequence::compute($lines, new TaxCalculator))
        ->and($oldWay->cents(100000, 13000, 113000, pricesIncludeTax: false))->toBe(10000);
});

it('never takes off more than the lines come to', function () {
    expect((new DocumentDiscount(null, 5000))->off(3000))->toBe(3000)
        ->and((new DocumentDiscount('100', 0))->off(3000))->toBe(3000)
        ->and((new DocumentDiscount('10', 0))->off(-3000))->toBe(0);
});
