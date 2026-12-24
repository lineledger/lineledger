<?php

namespace App\Http\Requests\Api\V1;

use App\Actions\Sales\SalesLineBuilder;
use App\Enums\DocumentLineType;
use App\Enums\SalesDocumentKind;
use App\Models\Item;
use App\Services\Posting\TaxCalculator;
use App\Support\Sales\DocumentLineSequence;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Shared cross-line validation for invoice and sales receipt lines. A line's
 * unit price may be negative (a discount, a credit or a gift card), and the
 * lines as a whole may come to 0.00, but not to less: a net credit is a credit
 * memo.
 */
final class InvoiceLineRules
{
    /**
     * Refuse lines that come to less than zero with their tax, and lines that
     * come to 0.00 because an item's price is missing. Only a negative line can
     * take them below zero, so without one the tax isn't needed; with one it is
     * worked out as the Action will, because the tax on either side can tip the
     * total (a gift card taken off after tax, a taxed coupon beside an exempt
     * sale).
     *
     * @param  array<int, mixed>  $lines
     */
    public static function validateTotal(Validator $validator, array $lines, SalesDocumentKind $kind, bool $pricesIncludeTax, string $belowZero): void
    {
        // A malformed line already has a precise field error; don't stack a
        // misleading total error on top of it.
        if ($validator->errors()->hasAny(['lines', 'lines.*'])) {
            return;
        }

        $withMarkup = $kind === SalesDocumentKind::Invoice;
        $subtotals = self::subtotals($lines, $withMarkup);
        $total = array_sum($subtotals);

        if (min([0, ...$subtotals]) < 0) {
            try {
                $rows = app(SalesLineBuilder::class)->build($lines, $kind, $withMarkup, pricesIncludeTax: $pricesIncludeTax);
            } catch (ValidationException) {
                return; // The Action refuses the same line, naming the field.
            }

            $total = (int) array_sum(array_column($rows, 'line_total_cents'));
        }

        if ($total < 0) {
            $validator->errors()->add('lines', $belowZero);
        } elseif ($total === 0) {
            self::refuseMissingPrices($validator, $lines);
        }
    }

    /**
     * On a sale that comes to 0.00, refuse an item line sent without a price
     * when its item has none either: a client that left the price out would give
     * the goods away. A price of 0 says so on purpose. Beside lines that come to
     * something it stays a line of 0.00. Subtotal, Discount and Payment lines
     * aren't priced this way.
     *
     * @param  array<int, mixed>  $lines
     */
    private static function refuseMissingPrices(Validator $validator, array $lines): void
    {
        $items = self::items($lines);

        foreach ($lines as $index => $line) {
            $item = is_array($line) && is_numeric($line['item_id'] ?? null) ? $items->get((int) $line['item_id']) : null;

            if ($item !== null
                && ($line['unit_price_cents'] ?? null) === null
                && (int) $item->default_price_cents === 0
                && DocumentLineType::forItem($item) === DocumentLineType::Standard) {
                $validator->errors()->add(
                    "lines.{$index}.unit_price_cents",
                    'This item has no default price, so send unit_price_cents. Send 0 to give it away.',
                );
            }
        }
    }

    /**
     * The lines' pre-tax subtotal in cents, worked out as the Action will: each
     * line's type comes from its item, so a Subtotal or Payment line adds nothing
     * and a Discount takes its amount (or percentage of the line above) off. A
     * line's own discount comes off too, and on an invoice ($withMarkup) its
     * markup goes on. Also used by {@see CreditMemoLineRules} and
     * {@see SalesReceiptLineRules}.
     *
     * @param  array<int, mixed>  $lines
     */
    public static function subtotalCents(array $lines, bool $withMarkup = false): int
    {
        return (int) array_sum(self::subtotals($lines, $withMarkup));
    }

    /**
     * Each line's pre-tax amount, as {@see subtotalCents()} adds them up.
     *
     * @param  array<int, mixed>  $lines
     * @return list<int>
     */
    private static function subtotals(array $lines, bool $withMarkup): array
    {
        $lines = array_values(array_filter($lines, 'is_array'));
        $items = self::items($lines);

        // The same defaults SalesLineBuilder fills in: an item line sent without
        // a price takes the item's, and a Discount its percentage or amount.
        $inputs = array_map(function (array $line) use ($items, $withMarkup): array {
            $item = $items->get((int) ($line['item_id'] ?? 0));
            $type = DocumentLineType::forItem($item);
            $price = $line['unit_price_cents'] ?? null;
            $pct = array_key_exists('rate_pct', $line)
                ? $line['rate_pct']
                : ($type === DocumentLineType::Discount && $price === null ? $item?->default_rate_pct : null);

            return [
                'line_type' => $type,
                'quantity' => (string) ($line['quantity'] ?? '1'),
                'unit_price_cents' => (int) ($price ?? $item->default_price_cents ?? 0),
                'rate_pct' => $type === DocumentLineType::Discount ? $pct : null,
                'line_discount_cents' => (int) ($line['line_discount_cents'] ?? 0),
                'line_discount_pct' => $line['line_discount_pct'] ?? null,
                'line_markup_cents' => $withMarkup ? (int) ($line['line_markup_cents'] ?? 0) : 0,
                'line_markup_pct' => $withMarkup ? ($line['line_markup_pct'] ?? null) : null,
            ];
        }, $lines);

        return array_column(DocumentLineSequence::compute($inputs, new TaxCalculator), 'subtotal_cents');
    }

    /**
     * The items the lines name, by id. CompanyScope keeps the lookup to the
     * key's company.
     *
     * @param  array<int, mixed>  $lines
     * @return Collection<int, Item>
     */
    private static function items(array $lines): Collection
    {
        $ids = array_values(array_filter(array_map(
            fn (mixed $line): ?int => is_array($line) && is_numeric($line['item_id'] ?? null) ? (int) $line['item_id'] : null,
            $lines,
        )));

        return $ids === [] ? new Collection : Item::query()->whereIn('id', $ids)->get()->keyBy('id');
    }
}
