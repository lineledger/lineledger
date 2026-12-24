<?php

use App\Enums\DocumentLineType;
use App\Models\TaxCode;
use App\Services\Posting\TaxCalculator;
use App\Support\Sales\DocumentLineSequence;

function seqLine(string $type, array $extra = []): array
{
    return ['line_type' => $type, 'quantity' => '1', 'unit_price_cents' => 0, ...$extra];
}

function seqTax(int $basisPoints): TaxCode
{
    return (new TaxCode)->forceFill(['rate_basis_points' => $basisPoints, 'code' => 'T', 'name' => 'Tax']);
}

it('adds up the lines above a subtotal, back to the previous subtotal', function () {
    $rows = DocumentLineSequence::compute([
        seqLine('standard', ['unit_price_cents' => 10000]),
        seqLine('standard', ['quantity' => '2', 'unit_price_cents' => 2500]),
        seqLine('subtotal'),
        seqLine('standard', ['unit_price_cents' => 700]),
        seqLine('subtotal'),
    ], new TaxCalculator);

    expect(array_column($rows, 'amount_cents'))->toBe([10000, 5000, 15000, 700, 700])
        // A subtotal stores no money of its own, so totals never count it twice.
        ->and($rows[2]['subtotal_cents'])->toBe(0)
        ->and($rows[2]['line_type'])->toBe(DocumentLineType::Subtotal);
});

it('takes a percentage discount of the subtotal above it, with its own tax', function () {
    $rows = DocumentLineSequence::compute([
        seqLine('standard', ['unit_price_cents' => 10000]),
        seqLine('standard', ['unit_price_cents' => 5000]),
        seqLine('subtotal'),
        seqLine('discount', ['rate_pct' => '10', 'tax_code' => seqTax(500)]),
    ], new TaxCalculator);

    expect($rows[3])
        ->subtotal_cents->toBe(-1500)
        ->tax_cents->toBe(-75)
        ->unit_price_cents->toBe(-1500)
        ->rate_pct->toBe('10')
        ->amount_cents->toBe(-1500);
});

it('applies a percentage discount to the single line above when there is no subtotal', function () {
    $rows = DocumentLineSequence::compute([
        seqLine('standard', ['unit_price_cents' => 10000]),
        seqLine('standard', ['unit_price_cents' => 4000]),
        seqLine('discount', ['rate_pct' => '25']),
    ], new TaxCalculator);

    expect($rows[2]['subtotal_cents'])->toBe(-1000);
});

it('treats a fixed discount as its amount, whatever sign it arrives with', function () {
    $positive = DocumentLineSequence::compute([
        seqLine('standard', ['unit_price_cents' => 10000]),
        seqLine('discount', ['unit_price_cents' => 2500]),
    ], new TaxCalculator);

    $negative = DocumentLineSequence::compute([
        seqLine('standard', ['unit_price_cents' => 10000]),
        seqLine('discount', ['unit_price_cents' => -2500]),
    ], new TaxCalculator);

    expect($positive[1]['subtotal_cents'])->toBe(-2500)
        ->and($negative[1]['subtotal_cents'])->toBe(-2500);
});

it('gives a percentage discount with nothing above it no amount', function () {
    $rows = DocumentLineSequence::compute([
        seqLine('discount', ['rate_pct' => '10']),
        seqLine('standard', ['unit_price_cents' => 10000]),
    ], new TaxCalculator);

    expect($rows[0]['subtotal_cents'])->toBe(0);
});

it('includes discounts in the next subtotal and keeps payments out of everything', function () {
    $rows = DocumentLineSequence::compute([
        seqLine('standard', ['unit_price_cents' => 10000]),
        seqLine('discount', ['rate_pct' => '10']),
        seqLine('payment', ['unit_price_cents' => 3000]),
        seqLine('subtotal'),
        seqLine('discount', ['rate_pct' => '50']),
    ], new TaxCalculator);

    expect($rows[3]['amount_cents'])->toBe(9000)
        ->and($rows[2])->subtotal_cents->toBe(0)->unit_price_cents->toBe(3000)->amount_cents->toBe(-3000)
        ->and($rows[4]['subtotal_cents'])->toBe(-4500);
});

it('rounds a percentage half away from zero and never past the base', function () {
    expect(DocumentLineSequence::percentOf(1005, '10'))->toBe(101)
        ->and(DocumentLineSequence::percentOf(1000, '150'))->toBe(1000)
        ->and(DocumentLineSequence::percentOf(-1000, '10'))->toBe(0);
});

it('works out saved lines for display without recomputing them', function () {
    $saved = [
        ['line_type' => 'standard', 'line_subtotal_cents' => 10000, 'unit_price_cents' => 10000],
        ['line_type' => 'discount', 'line_subtotal_cents' => -1000, 'unit_price_cents' => -1000],
        ['line_type' => 'subtotal', 'line_subtotal_cents' => 0, 'unit_price_cents' => 0],
        ['line_type' => 'payment', 'line_subtotal_cents' => 0, 'unit_price_cents' => 2000],
    ];

    expect(DocumentLineSequence::amounts($saved))->toBe([10000, -1000, 9000, -2000])
        ->and(DocumentLineSequence::paymentTotal($saved))->toBe(2000);
});

// ---- prices that include tax, and a stated tax ---------------------------------

it('adds up gross amounts under a subtotal when prices include tax', function () {
    $rows = DocumentLineSequence::compute([
        seqLine('standard', ['quantity' => '3', 'unit_price_cents' => 1000, 'tax_code' => seqTax(2000)]),
        seqLine('standard', ['unit_price_cents' => 999, 'tax_code' => seqTax(500), 'secondary_tax_code' => seqTax(700)]),
        seqLine('subtotal'),
    ], new TaxCalculator, pricesIncludeTax: true);

    // Each line's amount is what its price multiplies out to; the net is what is left.
    expect(array_column($rows, 'amount_cents'))->toBe([3000, 999, 3999])
        ->and(array_column($rows, 'total_cents'))->toBe([3000, 999, 0])
        ->and(array_column($rows, 'subtotal_cents'))->toBe([2500, 892, 0])
        ->and([$rows[1]['tax_cents'], $rows[1]['secondary_tax_cents']])->toBe([45, 62]);
});

it('takes a percentage discount of the gross amount above it, and its own tax out of that', function () {
    $rows = DocumentLineSequence::compute([
        seqLine('standard', ['unit_price_cents' => 6000, 'tax_code' => seqTax(2000)]),
        seqLine('standard', ['unit_price_cents' => 6000, 'tax_code' => seqTax(2000)]),
        seqLine('subtotal'),
        seqLine('discount', ['rate_pct' => '10', 'tax_code' => seqTax(2000)]),
        seqLine('subtotal'),
    ], new TaxCalculator, pricesIncludeTax: true);

    // 10% of the 120.00 gross subtotal is 12.00 off, of which 2.00 was tax.
    expect($rows[3])
        ->total_cents->toBe(-1200)
        ->subtotal_cents->toBe(-1000)
        ->tax_cents->toBe(-200)
        ->unit_price_cents->toBe(-1200)
        ->amount_cents->toBe(-1200)
        // The discount opens the next run, so the subtotal after it is its own.
        ->and($rows[4]['amount_cents'])->toBe(-1200)
        ->and(array_sum(array_column($rows, 'total_cents')))->toBe(10800)
        ->and(array_sum(array_column($rows, 'subtotal_cents')) + array_sum(array_column($rows, 'tax_cents')))->toBe(10800);
});

it('treats a fixed discount as a gross amount when prices include tax', function () {
    $rows = DocumentLineSequence::compute([
        seqLine('standard', ['unit_price_cents' => 10500, 'tax_code' => seqTax(500)]),
        seqLine('discount', ['rate_pct' => '50']),
        seqLine('discount', ['unit_price_cents' => 2100, 'tax_code' => seqTax(500)]),
    ], new TaxCalculator, pricesIncludeTax: true);

    // A percentage of the line above: half of its 105.00 gross, with no tax code of its own.
    expect($rows[1])->total_cents->toBe(-5250)->subtotal_cents->toBe(-5250)->tax_cents->toBe(0)
        // 21.00 off, of which 1.00 was tax.
        ->and($rows[2])->total_cents->toBe(-2100)->subtotal_cents->toBe(-2000)->tax_cents->toBe(-100);
});

it('uses a line\'s stated tax, on a standard line and on a discount', function () {
    $net = DocumentLineSequence::compute([
        seqLine('standard', ['unit_price_cents' => 10000, 'tax_code' => seqTax(500), 'tax_override_cents' => 501]),
        seqLine('discount', ['unit_price_cents' => 1000, 'tax_code' => seqTax(500), 'secondary_tax_code' => seqTax(700), 'tax_override_cents' => -49, 'secondary_tax_override_cents' => -71]),
        seqLine('subtotal'),
    ], new TaxCalculator);

    expect($net[0])->subtotal_cents->toBe(10000)->tax_cents->toBe(501)->total_cents->toBe(10501)
        ->and($net[1])->subtotal_cents->toBe(-1000)->tax_cents->toBe(-49)->secondary_tax_cents->toBe(-71)->total_cents->toBe(-1120)
        // A subtotal is of pre-tax amounts here, so the stated tax doesn't move it.
        ->and($net[2]['amount_cents'])->toBe(9000);

    $gross = DocumentLineSequence::compute([
        seqLine('standard', ['unit_price_cents' => 10500, 'tax_code' => seqTax(500), 'tax_override_cents' => 499]),
        seqLine('subtotal'),
    ], new TaxCalculator, pricesIncludeTax: true);

    // The gross stays 105.00; the stated tax moves a cent into the net.
    expect($gross[0])->total_cents->toBe(10500)->tax_cents->toBe(499)->subtotal_cents->toBe(10001)
        ->and($gross[1]['amount_cents'])->toBe(10500);
});

it('gives a subtotal and a payment no tax of their own, whatever is stated', function () {
    $rows = DocumentLineSequence::compute([
        seqLine('standard', ['unit_price_cents' => 10000]),
        seqLine('subtotal', ['tax_override_cents' => 500]),
        seqLine('payment', ['unit_price_cents' => 3000, 'tax_override_cents' => 500]),
    ], new TaxCalculator, pricesIncludeTax: true);

    expect($rows[1])->tax_cents->toBe(0)->total_cents->toBe(0)->amount_cents->toBe(10000)
        ->and($rows[2])->tax_cents->toBe(0)->total_cents->toBe(0)->amount_cents->toBe(-3000);
});

it('reads saved lines of an inclusive document as gross amounts', function () {
    $saved = [
        ['line_type' => 'standard', 'line_subtotal_cents' => 2500, 'line_total_cents' => 3000, 'unit_price_cents' => 1000],
        ['line_type' => 'discount', 'line_subtotal_cents' => -250, 'line_total_cents' => -300, 'unit_price_cents' => -300],
        ['line_type' => 'subtotal', 'line_subtotal_cents' => 0, 'line_total_cents' => 0, 'unit_price_cents' => 0],
    ];

    expect(DocumentLineSequence::amounts($saved, withTax: true))->toBe([3000, -300, 2700])
        ->and(DocumentLineSequence::amounts($saved))->toBe([2500, -250, 2250]);
});
