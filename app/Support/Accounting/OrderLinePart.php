<?php

namespace App\Support\Accounting;

use App\Actions\Purchasing\FulfillPurchaseOrder;
use App\Actions\Sales\FulfillSalesOrder;
use App\Models\BillLine;
use App\Models\InvoiceLine;
use App\Models\PurchaseOrderLine;
use App\Models\SalesOrderLine;
use App\Services\Posting\TaxCalculator;
use App\Support\Sales\DocumentDiscount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * What an invoice or bill line takes of the order line it was made from, so that all
 * the invoices or bills of an order come to the order's own amounts, to the cent
 * ({@see AmountShare}). {@see FulfillSalesOrder} and {@see FulfillPurchaseOrder} work
 * it out from the lines that count now, so voiding, deleting or editing one of them
 * leaves more or less for the next. {@see TaxCalculator} applies it, and
 * {@see KeptLineAmounts} keeps it when the document is saved again.
 */
final readonly class OrderLinePart
{
    private function __construct(
        private AmountShare $amount,
        private AmountShare $discount,
        private ?AmountShare $tax,
        private ?AmountShare $secondaryTax,
    ) {}

    /**
     * The next part of an order line, after the lines that already took some of it.
     * Null when there are none (a first part, or the whole line, is simply worked
     * out), or when one of them was changed to other terms: what is left then is no
     * longer only a matter of rounding.
     *
     * @param  Collection<int, InvoiceLine>|Collection<int, BillLine>  $taken
     * @param  ?array{0: int, 1: int}  $above  for a percentage Discount line, the amount it is taken of: the order's, and what was invoiced of it
     */
    public static function next(SalesOrderLine|PurchaseOrderLine $ordered, Collection $taken, ?array $above = null): ?self
    {
        if ($taken->isEmpty() || $taken->contains(fn (InvoiceLine|BillLine $line): bool => ! self::sameTerms($ordered, $line))) {
            return null;
        }

        $amount = fn (Model $line): int => (int) $line->getAttribute('line_subtotal_cents') + (int) $line->getAttribute('line_discount_cents');
        $of = fn (string $column): int => (int) $ordered->getAttribute($column);
        $took = fn (string $column): int => (int) $taken->sum(fn (Model $line): int => (int) $line->getAttribute($column));
        [$base, $baseTaken] = $above ?? [
            LineAmount::scaledQuantity((string) $ordered->quantity),
            (int) $taken->sum(fn (Model $line): int => LineAmount::scaledQuantity((string) $line->getAttribute('quantity'))),
        ];

        return new self(
            new AmountShare($amount($ordered), (int) $taken->sum($amount), $base, $baseTaken),
            new AmountShare($of('line_discount_cents'), $took('line_discount_cents'), $amount($ordered), (int) $taken->sum($amount)),
            new AmountShare($of('line_tax_cents'), $took('line_tax_cents'), $of('line_subtotal_cents'), $took('line_subtotal_cents')),
            new AmountShare($of('secondary_tax_cents'), $took('secondary_tax_cents'), $of('line_subtotal_cents'), $took('line_subtotal_cents')),
        );
    }

    /**
     * What a saved line came to, for saving its document again. Not a tax that was
     * stated: leaving that out has it worked out.
     *
     * @param  bool  $withTax  whether its tax is the tax on its own amount (not where a discount on the whole invoice, or a business share, changed it)
     */
    public static function saved(Model $line, bool $withTax): self
    {
        $discount = (int) $line->getAttribute('line_discount_cents');

        return new self(
            AmountShare::kept((int) ($line->getAttribute('full_amount_cents') ?? $line->getAttribute('line_subtotal_cents')) + $discount),
            AmountShare::kept($discount),
            $withTax && $line->getAttribute('tax_override_cents') === null ? AmountShare::kept((int) $line->getAttribute('line_tax_cents')) : null,
            $withTax && $line->getAttribute('secondary_tax_override_cents') === null ? AmountShare::kept((int) $line->getAttribute('secondary_tax_cents')) : null,
        );
    }

    /**
     * A part's share of a discount that is an amount off the whole order line, in
     * proportion to its quantity: of what is left of the discount, over what is left of
     * the line. So the last part takes the rest of it.
     *
     * @param  Collection<int, InvoiceLine>|Collection<int, BillLine>  $taken
     */
    public static function fixedDiscount(SalesOrderLine|PurchaseOrderLine $ordered, Collection $taken, float $quantity): int
    {
        $discountLeft = (int) $ordered->line_discount_cents - (int) $taken->sum(fn (Model $line): int => (int) $line->getAttribute('line_discount_cents'));
        $now = LineAmount::scaledQuantity($quantity);
        $after = LineAmount::scaledQuantity((string) $ordered->quantity) - $now
            - (int) $taken->sum(fn (Model $line): int => LineAmount::scaledQuantity((string) $line->getAttribute('quantity')));

        return DocumentDiscount::share($discountLeft, [$now, max(0, $after)])[0];
    }

    /** Quantity × price, worked out as $own on $base (the quantity; for a percentage Discount line, the amount above it). */
    public function amount(int $own, int $base): int
    {
        return $this->amount->cents($own, $base);
    }

    /** A percentage discount, worked out as $own on an amount of $base. */
    public function discount(int $own, int $base): int
    {
        return $this->discount->cents($own, $base);
    }

    /**
     * The line's two taxes, where they were worked out and not stated.
     *
     * @template TRow of array{subtotal_cents: int, tax_cents: int, secondary_tax_cents: int, total_cents: int, ...}
     *
     * @param  TRow  $row
     * @return TRow
     */
    public function withTax(array $row, bool $stated, bool $secondaryStated): array
    {
        if (! $stated) {
            $row['tax_cents'] = $this->tax?->cents($row['tax_cents'], $row['subtotal_cents']) ?? $row['tax_cents'];
        }

        if (! $secondaryStated) {
            $row['secondary_tax_cents'] = $this->secondaryTax?->cents($row['secondary_tax_cents'], $row['subtotal_cents']) ?? $row['secondary_tax_cents'];
        }

        $row['total_cents'] = $row['subtotal_cents'] + $row['tax_cents'] + $row['secondary_tax_cents'];

        return $row;
    }

    /**
     * Whether an invoice or bill line still has the order line's price, percentage and
     * tax codes, and nothing the order hasn't: a markup, a stated tax, a business
     * share, a discount on the whole invoice, prices that include tax.
     */
    private static function sameTerms(SalesOrderLine|PurchaseOrderLine $ordered, InvoiceLine|BillLine $line): bool
    {
        $percent = fn (Model $of, string $column): ?int => $of->getAttribute($column) === null ? null : (int) round((float) $of->getAttribute($column) * 10000);
        $isDiscount = $ordered->getAttribute('rate_pct') !== null;
        $document = $line instanceof InvoiceLine ? $line->invoice : $line->bill;

        return ($isDiscount || (int) $line->unit_price_cents === (int) $ordered->unit_price_cents)
            && ($ordered->getAttribute('line_discount_pct') === null || $percent($line, 'line_discount_pct') === $percent($ordered, 'line_discount_pct'))
            && $percent($line, 'rate_pct') === $percent($ordered, 'rate_pct')
            && (int) $line->tax_code_id === (int) $ordered->tax_code_id
            && (int) $line->secondary_tax_code_id === (int) $ordered->secondary_tax_code_id
            && $line->tax_override_cents === null
            && $line->secondary_tax_override_cents === null
            && $line->getAttribute('business_use_percent') === null
            && (int) $line->getAttribute('line_markup_cents') === 0
            && ! $document?->getAttribute('prices_include_tax')
            && (int) $document?->getAttribute('document_discount_cents') === 0;
    }
}
