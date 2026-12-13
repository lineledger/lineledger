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
