<?php

namespace App\Support\Accounting;

use Illuminate\Database\Eloquent\Model;

/**
 * The quantity × price amounts a document keeps when it is saved again.
 *
 * Before 1.6.0 a fraction of a cent was dropped from quantity × price; now it is
 * rounded ({@see LineAmount}). A document saved back then may have been sent,
 * paid or filed, so opening it and saving it, for whatever reason, must not move
 * its total by a cent. It keeps the old amount for every quantity and price it
 * was saved with, and only a line whose quantity or price is new is rounded.
 *
 * Nothing is stored for this: a saved line shows how it was worked out, because
 * its amount before markup and discount is either the dropped or the rounded one.
 *
 * A document made from another one (an invoice from an estimate, a credit memo
 * from an invoice) keeps the source's amounts the same way, so it comes to what
 * was quoted, or gives back exactly what was charged.
 */
final readonly class KeptLineAmounts
{
    /**
     * @param  array<string, int>  $amounts  "scaled quantity|unit price cents" => cents
     */
    private function __construct(private array $amounts) {}

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * From a saved document, before its lines are rewritten; nothing for a new one.
     */
    public static function of(?Model $document): self
    {
        if ($document === null || ! $document->exists) {
            return self::none();
        }

        $document->loadMissing('lines');
        // Where prices include tax, quantity × price is the line's gross amount.
        $amountKey = $document->getAttribute('prices_include_tax') ? 'line_total_cents' : 'line_subtotal_cents';
        $amounts = [];

        foreach ($document->getRelation('lines') as $line) {
            $quantity = (string) ($line->getAttribute('quantity') ?? '0');
            $price = (int) $line->getAttribute('unit_price_cents');
            $dropped = LineAmount::dropped($quantity, $price);

            if ($dropped === LineAmount::cents($quantity, $price)) {
                continue;
            }

            // The line's amount before its markup and discount. A bill line used
            // partly for business stores its share, with the full amount beside it.
            $saved = (int) ($line->getAttribute('full_amount_cents') ?? $line->getAttribute($amountKey))
                + (int) $line->getAttribute('line_discount_cents')
                - (int) $line->getAttribute('line_markup_cents');

            if ($saved === $dropped) {
                $amounts[self::key($quantity, $price)] = $dropped;
            }
        }

        return new self($amounts);
    }

    public function cents(string|int|float $quantity, int $unitPriceCents): int
    {
        return $this->amounts[self::key($quantity, $unitPriceCents)] ?? LineAmount::cents($quantity, $unitPriceCents);
    }

    private static function key(string|int|float $quantity, int $unitPriceCents): string
    {
        return LineAmount::scaledQuantity($quantity).'|'.$unitPriceCents;
    }
}
