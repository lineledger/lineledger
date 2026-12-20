<?php

namespace App\Http\Requests\Api\V1;

use App\Actions\Sales\SalesLineBuilder;
use App\Enums\DocumentLineType;
use App\Enums\SalesDocumentKind;
use App\Models\Item;
use App\Services\Posting\TaxCalculator;
use App\Support\Sales\DocumentLineSequence;
use Illuminate\Contracts\Validation\Validator;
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
     * Refuse lines that come to less than zero with their tax. A gift card
     * taken off after tax leaves the lines below zero before it, so there the
     * tax is worked out, as the Action will; otherwise it isn't needed.
     *
     * @param  array<int, mixed>  $lines
     */
    public static function validateTotalNotBelowZero(Validator $validator, array $lines, SalesDocumentKind $kind, bool $pricesIncludeTax, string $message): void
    {
        // A malformed line already has a precise field error; don't stack a
        // misleading total error on top of it.
        if ($validator->errors()->hasAny(['lines', 'lines.*'])) {
            return;
        }

        $withMarkup = $kind === SalesDocumentKind::Invoice;

        if (self::subtotalCents($lines, $withMarkup) > 0) {
            return;
        }

        try {
            $rows = app(SalesLineBuilder::class)->build($lines, $kind, $withMarkup, pricesIncludeTax: $pricesIncludeTax);
        } catch (ValidationException) {
            return; // The Action refuses the same line, naming the field.
        }

        if ((int) array_sum(array_column($rows, 'line_total_cents')) < 0) {
            $validator->errors()->add('lines', $message);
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
        $lines = array_values(array_filter($lines, 'is_array'));

        $ids = array_values(array_filter(array_map(
            fn (array $line) => is_numeric($line['item_id'] ?? null) ? (int) $line['item_id'] : null,
            $lines,
        )));

        // CompanyScope keeps the lookup to the key's company.
        $items = $ids === [] ? collect() : Item::query()->whereIn('id', $ids)->get()->keyBy('id');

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

        return (int) array_sum(array_column(DocumentLineSequence::compute($inputs, new TaxCalculator), 'subtotal_cents'));
    }
}
