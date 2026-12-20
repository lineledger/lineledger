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
