<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\DocumentLineType;
use App\Models\Item;
use App\Services\Posting\TaxCalculator;
use App\Support\Sales\DocumentLineSequence;
use Illuminate\Contracts\Validation\Validator;

/**
 * Shared cross-line validation for invoice lines. A line's unit price may be
 * negative (a discount or credit against the invoice), but the lines as a whole
 * must still net to a positive total — a net credit is a credit memo, and the
 * poster's "zero total" exception would mislead an integrator who sent one.
 */
final class InvoiceLineRules
{
    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    public static function validatePositiveTotal(Validator $validator, array $lines): void
    {
        // A malformed line already has a precise field error; don't stack a
        // misleading total error on top of it.
        if ($validator->errors()->hasAny(['lines', 'lines.*'])) {
            return;
        }

        if (self::subtotalCents($lines) <= 0) {
            $validator->errors()->add(
                'lines',
                'The invoice total must be greater than zero. Use a credit memo for a net credit.',
            );
        }
    }

    /**
     * The lines' pre-tax subtotal in cents, worked out as the Action will: each
     * line's type comes from its item, so a Subtotal or Payment line adds nothing
     * and a Discount takes its amount (or percentage of the line above) off. Also
     * used by {@see CreditMemoLineRules}.
     *
     * @param  array<int, mixed>  $lines
     */
    public static function subtotalCents(array $lines): int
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
        $inputs = array_map(function (array $line) use ($items): array {
            $item = $items->get((int) ($line['item_id'] ?? 0));
            $type = DocumentLineType::forItem($item);
            $price = $line['unit_price_cents'] ?? null;
            $pct = array_key_exists('rate_pct', $line)
                ? $line['rate_pct']
                : ($type === DocumentLineType::Discount && $price === null ? $item?->default_rate_pct : null);

            return [
                'line_type' => $type,
                'quantity' => (string) ($line['quantity'] ?? '1'),
                'unit_price_cents' => (int) ($price ?? $item?->default_price_cents ?? 0),
                'rate_pct' => $type === DocumentLineType::Discount ? $pct : null,
            ];
        }, $lines);

        return (int) array_sum(array_column(DocumentLineSequence::compute($inputs, new TaxCalculator), 'subtotal_cents'));
    }
}
