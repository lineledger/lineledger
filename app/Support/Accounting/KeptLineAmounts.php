<?php

namespace App\Support\Accounting;

use App\Enums\DocumentLineType;
use App\Models\CreditMemo;
use App\Models\TaxCode;
use App\Models\VendorCredit;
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
 *
 * A line made from part of an order line can also be a cent or so off what it would
 * round to, so that the parts add up to the order ({@see OrderLinePart}). It keeps
 * that, and a credit for it does, while its quantity, price, discount and tax codes
 * stay the same.
 */
final readonly class KeptLineAmounts
{
    /**
     * @param  array<string, int>  $amounts  "scaled quantity|unit price cents" => cents
     * @param  array<string, ?OrderLinePart>  $parts  by {@see partKey()}, with and without the order line; null where two lines alike differ
     */
    private function __construct(private array $amounts, private array $parts = [], private ?int $orderLineId = null) {}

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * From a saved document, before its lines are rewritten; nothing for a new one.
     */
    public static function of(Model|self|null $document): self
    {
        if ($document instanceof self) {
            return $document;
        }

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

        return new self($amounts, self::savedParts($document));
    }

    /**
     * The same, with what the next invoice or bill of an order takes of one of its lines.
     *
     * @param  array<string, mixed>  $line  as SaveInvoice or SaveBill takes it
     */
    public function withPart(int $orderLineId, array $line, ?OrderLinePart $part): self
    {
        $parts = $this->parts;

        if ($part !== null) {
            self::addPart($parts, $orderLineId, $line, $part);
        }

        return new self($this->amounts, $parts, $this->orderLineId);
    }

    /** For a line that says which order line it is made from, which tells two lines alike apart. */
    public function forOrderLine(mixed $orderLineId): self
    {
        return new self($this->amounts, $this->parts, is_numeric($orderLineId) ? (int) $orderLineId : null);
    }

    /** What a line like this one takes of its order line. Null for any other line. */
    public function part(string|int|float $quantity, int $unitPriceCents, ?string $ratePct, ?string $discountPct, int $discountCents, ?TaxCode $taxCode, ?TaxCode $secondaryTaxCode): ?OrderLinePart
    {
        if ($this->parts === []) {
            return null;
        }

        $key = self::partKey($quantity, $unitPriceCents, $ratePct, $discountPct, $discountCents, $taxCode?->id, $secondaryTaxCode?->id);

        return $this->parts[$this->orderLineId === null ? $key : "{$this->orderLineId}|{$key}"] ?? null;
    }

    public function cents(string|int|float $quantity, int $unitPriceCents): int
    {
        return $this->amounts[self::key($quantity, $unitPriceCents)] ?? LineAmount::cents($quantity, $unitPriceCents);
    }

    /**
     * What each line of an invoice or bill made from an order came to, or of a credit,
     * which may be for one. Nothing for any other document.
     *
     * @return array<string, ?OrderLinePart>
     */
    private static function savedParts(Model $document): array
    {
        $orderLine = fn (Model $line): mixed => $line->getAttribute('sales_order_line_id') ?? $line->getAttribute('purchase_order_line_id');
        $lines = $document->getRelation('lines');
        $isCredit = $document instanceof CreditMemo || $document instanceof VendorCredit;
        $parts = [];

        if ($document->getAttribute('prices_include_tax') || ! ($isCredit || $lines->contains(fn (Model $line): bool => $orderLine($line) !== null))) {
            return [];
        }

        foreach ($lines as $line) {
            $standard = DocumentLineType::fromLine($line->getAttribute('line_type')) === DocumentLineType::Standard;

            if ((int) $line->getAttribute('line_markup_cents') === 0 && ($standard || $line->getAttribute('rate_pct') !== null)) {
                self::addPart($parts, $orderLine($line), $line->getAttributes(), OrderLinePart::saved(
                    $line,
                    withTax: (int) $document->getAttribute('document_discount_cents') === 0 && $line->getAttribute('business_use_percent') === null,
                ));
            }
        }

        return $parts;
    }

    /**
     * @param  array<string, ?OrderLinePart>  $parts
     * @param  array<string, mixed>  $line
     */
    private static function addPart(array &$parts, mixed $orderLineId, array $line, OrderLinePart $part): void
    {
        $key = self::partKey($line['quantity'], (int) $line['unit_price_cents'], $line['rate_pct'] ?? null, $line['line_discount_pct'] ?? null, (int) ($line['line_discount_cents'] ?? 0), $line['tax_code_id'] ?? null, $line['secondary_tax_code_id'] ?? null);

        if ($orderLineId !== null) {
            $parts["{$orderLineId}|{$key}"] = $part;
        }

        // For a caller that doesn't know the order line, unless two lines alike differ.
        $parts[$key] = ! array_key_exists($key, $parts) || $parts[$key] == $part ? $part : null;
    }

    /** A percentage Discount line has no quantity or price of its own, only its percentage. */
    private static function partKey(string|int|float $quantity, int $unitPriceCents, mixed $ratePct, mixed $discountPct, int $discountCents, mixed $taxCodeId, mixed $secondaryTaxCodeId): string
    {
        $percent = fn (mixed $value): int => (int) round((float) $value * 10000);

        return implode('|', [
            filled($ratePct) ? 'rate '.$percent($ratePct) : self::key($quantity, $unitPriceCents),
            filled($discountPct) ? 'pct '.$percent($discountPct) : $discountCents,
            (int) $taxCodeId,
            (int) $secondaryTaxCodeId,
        ]);
    }

    private static function key(string|int|float $quantity, int $unitPriceCents): string
    {
        return LineAmount::scaledQuantity($quantity).'|'.$unitPriceCents;
    }
}
