<?php

namespace App\Support\Sales;

use App\Enums\DocumentLineType;
use App\Models\TaxCode;
use App\Services\Posting\TaxCalculator;
use App\Support\Accounting\KeptLineAmounts;

/**
 * Works out a sales form's lines in order, the way QuickBooks Desktop does, so that
 * Subtotal and Discount lines can depend on the lines above them. Every sales Action,
 * every sales form and every place that shows a document's lines goes through here,
 * so a subtotal or a percentage discount can't come out differently in two places.
 *
 *  - A Subtotal's amount is the sum of the Standard and Discount lines above it, back
 *    to the previous Subtotal. It stores no money of its own.
 *  - A percentage Discount takes its rate of the line immediately above it (a
 *    Subtotal's amount, or another line's pre-tax amount). A fixed Discount is its
 *    amount. Either way the discount is computed as quantity 1 at a negative rate,
 *    so its pre-tax amount and its tax (from its own tax code) are negative.
 *  - A Payment stores the amount received as its rate and nothing else; it never
 *    counts toward a subtotal, a percentage base or the document's totals.
 *
 * In a document whose prices include tax, every amount above is the gross one: a
 * Subtotal adds up the lines' totals, a percentage Discount takes its rate of the
 * gross amount above it, and a fixed Discount is a gross amount. Each line's tax
 * is then taken out of its gross amount (TaxCalculator::taxWithin()).
 *
 * Pure: no database access. Tax codes are passed in already resolved.
 */
final class DocumentLineSequence
{
    /**
     * Compute every line's amounts, in order.
     *
     * Each input line:
     *   line_type:           DocumentLineType|string|null (null = Standard)
     *   quantity:            numeric string (Standard only)
     *   unit_price_cents:    int (Standard: the rate; Discount: the fixed amount, either sign;
     *                        Payment: the amount received)
     *   rate_pct:            ?string (Discount only: a percentage of the line above)
     *   tax_code:            ?TaxCode
     *   secondary_tax_code:  ?TaxCode
     *   tax_override_cents, secondary_tax_override_cents:  ?int (Standard and Discount: the
     *                        tax for that tax code as stated, in place of the computed amount)
     *   line_discount_cents, line_discount_pct, line_markup_cents, line_markup_pct (Standard only)
     *   order_line_id:       ?int, the sales order line it invoices, where the caller knows it
     *
     * Each output line (same keys as TaxCalculator::line, plus):
     *   line_type:         DocumentLineType
     *   quantity:          string (what to store)
     *   unit_price_cents:  int (what to store: a Discount's is negative)
     *   rate_pct:          ?string
     *   amount_cents:      int, the amount shown in the line's Amount column: the pre-tax
     *                      amount, or with $pricesIncludeTax the gross one
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  bool  $pricesIncludeTax  the document's prices are gross (see the class comment)
     * @param  ?KeptLineAmounts  $kept  what a document being saved again keeps of its old amounts
     * @param  ?DocumentDiscount  $discount  an invoice's discount on the whole document, which its tax is worked out after
     * @return list<array{line_type: DocumentLineType, quantity: string, unit_price_cents: int, rate_pct: ?string, subtotal_cents: int, tax_cents: int, secondary_tax_cents: int, total_cents: int, discount_cents: int, markup_cents: int, amount_cents: int}>
     */
    public static function compute(array $lines, TaxCalculator $calculator, bool $pricesIncludeTax = false, ?KeptLineAmounts $kept = null, ?DocumentDiscount $discount = null): array
    {
        $out = [];
        $taxes = [];
        $sinceSubtotal = 0;
        $previousAmount = null;
        // What a line counts for toward a Subtotal or a percentage Discount.
        $amountKey = $pricesIncludeTax ? 'total_cents' : 'subtotal_cents';

        foreach (array_values($lines) as $line) {
            $type = DocumentLineType::fromLine($line['line_type'] ?? null);
            $taxCode = ($line['tax_code'] ?? null) instanceof TaxCode ? $line['tax_code'] : null;
            $secondary = ($line['secondary_tax_code'] ?? null) instanceof TaxCode ? $line['secondary_tax_code'] : null;
            $taxOverride = self::intOrNull($line['tax_override_cents'] ?? null);
            $secondaryTaxOverride = self::intOrNull($line['secondary_tax_override_cents'] ?? null);

            switch ($type) {
                case DocumentLineType::Subtotal:
                    $row = self::zeroRow($type, '1', 0, null, $sinceSubtotal);
                    $sinceSubtotal = 0;
                    $previousAmount = $row['amount_cents'];
                    break;

                case DocumentLineType::Discount:
                    $pct = self::pct($line['rate_pct'] ?? null);
                    $amount = $pct !== null
                        ? self::percentOf($previousAmount ?? 0, $pct)
                        : abs((int) ($line['unit_price_cents'] ?? 0));
                    // A percentage of part of an order takes its part of the order's discount.
                    $part = $pct !== null && ! $pricesIncludeTax
                        ? $kept?->forOrderLine($line['order_line_id'] ?? null)->part('1', 0, $pct, null, 0, $taxCode, $secondary)
                        : null;
                    $amount = -($part?->amount(-$amount, $previousAmount ?? 0) ?? -$amount);

                    $totals = $calculator->line(
                        '1',
                        -$amount,
                        $taxCode,
                        secondaryTaxCode: $secondary,
                        pricesIncludeTax: $pricesIncludeTax,
                        taxOverrideCents: $taxOverride,
                        secondaryTaxOverrideCents: $secondaryTaxOverride,
                    );
                    $totals = $part?->withTax($totals, $taxOverride !== null, $secondaryTaxOverride !== null) ?? $totals;
                    $row = [
                        'line_type' => $type,
                        'quantity' => '1',
                        'unit_price_cents' => -$amount,
                        'rate_pct' => $pct,
                        ...$totals,
                        'amount_cents' => $totals[$amountKey],
                    ];
                    $sinceSubtotal += $totals[$amountKey];
                    $previousAmount = $totals[$amountKey];
                    break;

                case DocumentLineType::Payment:
                    $received = abs((int) ($line['unit_price_cents'] ?? 0));
                    $row = self::zeroRow($type, '1', $received, null, -$received);
                    break;

                default:
                    $quantity = (string) ($line['quantity'] ?? '0');
                    $totals = $calculator->line(
                        $quantity,
                        (int) ($line['unit_price_cents'] ?? 0),
                        $taxCode,
                        (int) ($line['line_discount_cents'] ?? 0),
                        self::blankToNull($line['line_discount_pct'] ?? null),
                        (int) ($line['line_markup_cents'] ?? 0),
                        self::blankToNull($line['line_markup_pct'] ?? null),
                        $secondary,
                        $pricesIncludeTax,
                        $taxOverride,
                        $secondaryTaxOverride,
                        $kept?->forOrderLine($line['order_line_id'] ?? null),
                    );
                    $row = [
                        'line_type' => $type,
                        'quantity' => $quantity,
                        'unit_price_cents' => (int) ($line['unit_price_cents'] ?? 0),
                        'rate_pct' => null,
                        ...$totals,
                        'amount_cents' => $totals[$amountKey],
                    ];
                    $sinceSubtotal += $totals[$amountKey];
                    $previousAmount = $totals[$amountKey];
            }

            $out[] = $row;
            $taxes[] = $type->postsIncome() ? [$taxCode, $secondary, $taxOverride, $secondaryTaxOverride] : [null, null, null, null];
        }

        return $discount?->taxAfter($out, $taxes, $calculator, $pricesIncludeTax) ?? $out;
    }

    /**
     * The Amount column of already-saved lines, in order: a Subtotal's running sum,
     * a Payment's amount received (negative), every other line's pre-tax amount.
     *
     * With $withTax, each line's amount includes its tax (line_total_cents), for
     * documents that print lines with tax, and a Subtotal adds those up. That is
     * also how to read a document whose prices include tax: pass its
     * prices_include_tax and the amounts are the gross ones its prices multiply
     * out to.
     *
     * @param  iterable<int, object|array<string, mixed>>  $lines  line models or arrays, in line order
     * @return list<int>
     */
    public static function amounts(iterable $lines, bool $withTax = false): array
    {
        $amounts = [];
        $sinceSubtotal = 0;

        foreach ($lines as $line) {
            $type = DocumentLineType::fromLine(self::read($line, 'line_type'));
            $subtotal = (int) self::read($line, $withTax ? 'line_total_cents' : 'line_subtotal_cents');

            switch ($type) {
                case DocumentLineType::Subtotal:
                    $amounts[] = $sinceSubtotal;
                    $sinceSubtotal = 0;
                    break;

                case DocumentLineType::Payment:
                    $amounts[] = -abs((int) self::read($line, 'unit_price_cents'));
                    break;

                default:
                    $amounts[] = $subtotal;
                    $sinceSubtotal += $subtotal;
            }
        }

        return $amounts;
    }

    /**
     * The total of a document's Payment lines, positive.
     *
     * @param  iterable<int, object|array<string, mixed>>  $lines
     */
    public static function paymentTotal(iterable $lines): int
    {
        $total = 0;

        foreach ($lines as $line) {
            if (DocumentLineType::fromLine(self::read($line, 'line_type')) === DocumentLineType::Payment) {
                $total += abs((int) self::read($line, 'unit_price_cents'));
            }
        }

        return $total;
    }

    /**
     * A percentage of an amount, rounded half away from zero, never larger than the
     * amount itself and never negative (a discount can't add to the bill).
     */
    public static function percentOf(int $base, string $pct): int
    {
        if ($base <= 0) {
            return 0;
        }

        $amount = (int) round($base * ((float) $pct) / 100);

        return max(0, min($amount, $base));
    }

    /**
     * @return array{line_type: DocumentLineType, quantity: string, unit_price_cents: int, rate_pct: ?string, subtotal_cents: int, tax_cents: int, secondary_tax_cents: int, total_cents: int, discount_cents: int, markup_cents: int, amount_cents: int}
     */
    private static function zeroRow(DocumentLineType $type, string $quantity, int $unitPrice, ?string $pct, int $amount): array
    {
        return [
            'line_type' => $type,
            'quantity' => $quantity,
            'unit_price_cents' => $unitPrice,
            'rate_pct' => $pct,
            'subtotal_cents' => 0,
            'tax_cents' => 0,
            'secondary_tax_cents' => 0,
            'total_cents' => 0,
            'discount_cents' => 0,
            'markup_cents' => 0,
            'amount_cents' => $amount,
        ];
    }

    private static function pct(mixed $value): ?string
    {
        $value = self::blankToNull($value);

        return $value === null ? null : (string) $value;
    }

    private static function blankToNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    /**
     * @param  object|array<string, mixed>  $line
     */
    private static function read(object|array $line, string $key): mixed
    {
        if (is_array($line)) {
            return $line[$key] ?? null;
        }

        return $line->{$key} ?? null;
    }
}
