<?php

namespace App\Support\Mcp;

use App\Enums\DocumentLineType;
use App\Models\BillLine;
use App\Models\InvoiceLine;
use App\Models\TaxCode;
use App\Support\Money;

/**
 * Presents one invoice or bill line for the MCP tools, as a text row and as
 * an array for JSON output. Invoice and bill lines share these columns, so
 * the invoice and bill tools render lines identically.
 *
 * The line's own description wins over the item name — it is what was typed
 * on the document ("Airfare for the family" on a generic disbursement item).
 * Amounts are in the document's currency; JSON amounts are exact decimal
 * strings ("3495.00"), never floats.
 *
 * On a document whose prices include tax ($pricesIncludeTax), a line's unit
 * price and amount are the gross ones, and its text row says so, so that
 * quantity × price still equals the amount shown.
 */
final class DocumentLinePresenter
{
    /**
     * The relations present() reads; eager-load them with the lines.
     *
     * @var list<string>
     */
    public const RELATIONS = ['item', 'account', 'taxCode', 'secondaryTaxCode', 'classification', 'location'];

    public function __construct(private readonly string $currency, private readonly bool $pricesIncludeTax = false) {}

    /**
     * @return array{
     *   line: int, line_type: string, rate_pct: ?string, description: string, item: ?string, item_id: ?int, sku: ?string,
     *   quantity: string, unit_price: string, discount: ?string, amount: string,
     *   tax_codes: list<string>, tax_flags: string, tax: string, tax_as_charged: bool, total: string,
     *   account: ?string, account_id: ?int, section: string, class: ?string, location: ?string,
     * }
     */
    public function toArray(InvoiceLine|BillLine $line, int $number, ?int $amountCents = null): array
    {
        $discount = (int) $line->line_discount_cents;
        $type = DocumentLineType::fromLine($line->getAttribute('line_type'));

        return [
            'line' => $number,
            // QuickBooks-style line kind: a subtotal's amount sums the lines above
            // it, a discount's is negative, a payment's is money already received.
            'line_type' => $type->value,
            'rate_pct' => $type === DocumentLineType::Discount && $line->getAttribute('rate_pct') !== null ? self::trimDecimal($line->getAttribute('rate_pct')) : null,
            'description' => $this->description($line),
            'item' => $line->item?->name,
            'item_id' => $line->item_id,
            'sku' => $line->item?->sku,
            'quantity' => self::trimDecimal($line->quantity),
            'unit_price' => $this->decimal((int) $line->unit_price_cents),
            'discount' => $discount !== 0 ? $this->decimal($discount) : null,
            'amount' => $this->decimal($amountCents ?? (int) $line->line_subtotal_cents),
            'tax_codes' => $this->taxCodes($line),
            'tax_flags' => TaxFlags::for($line->taxCode, $line->secondaryTaxCode),
            'tax' => $this->decimal($this->taxCents($line)),
            // The tax was stated for the line (a sale another system already
            // taxed) rather than worked out from the rate.
            'tax_as_charged' => $line->getAttribute('tax_override_cents') !== null || $line->getAttribute('secondary_tax_override_cents') !== null,
            'total' => $this->decimal((int) $line->line_total_cents),
            'account' => $line->account !== null ? trim("{$line->account->code} {$line->account->name}") : null,
            'account_id' => $line->account_id,
            'section' => StatementSections::for($line)->value,
            'class' => $line->classification?->name,
            'location' => $line->location?->name,
        ];
    }

    /**
     * "3. Urn (Oak) — 1 × $350.00 = $350.00 | GST, PST-BC (GP) | item: Urn - Oak (API id 12) | account: 4530 Urns | services"
     */
    public function toText(InvoiceLine|BillLine $line, int $number, ?int $amountCents = null): string
    {
        $row = $this->toArray($line, $number, $amountCents);
        $type = DocumentLineType::fromLine($row['line_type']);

        if ($type === DocumentLineType::Subtotal) {
            return sprintf('%d. Subtotal of the lines above — %s', $number, $this->format($amountCents ?? 0));
        }

        if ($type === DocumentLineType::Payment) {
            return sprintf('%d. Payment received at the time of sale: %s — %s | account: %s', $number, $row['description'], $this->format(abs((int) $line->unit_price_cents)), $row['account'] ?? '—');
        }

        // What quantity × price comes to: the pre-tax amount, or the gross one
        // where prices include tax.
        $extended = (int) ($this->pricesIncludeTax ? $line->line_total_cents : $line->line_subtotal_cents);

        if ($type === DocumentLineType::Discount && $row['rate_pct'] !== null) {
            return implode(' | ', [
                sprintf('%d. Discount %s — %s%% of the line above = %s', $number, $row['description'], $row['rate_pct'], $this->format($extended)).$this->taxNote($line, $row),
                ($row['tax_codes'] === [] ? 'no tax' : implode(', ', $row['tax_codes'])).' ('.$row['tax_flags'].')',
                'account: '.($row['account'] ?? '—'),
            ]);
        }

        $parts = [sprintf(
            '%d. %s — %s × %s = %s',
            $number,
            $row['description'],
            $row['quantity'],
            $this->format((int) $line->unit_price_cents),
            $this->format($extended),
        )];

        if ($row['discount'] !== null) {
            $parts[0] .= ' (after a '.$this->format((int) $line->line_discount_cents).' discount)';
        }

        $parts[0] .= $this->taxNote($line, $row);

        $parts[] = ($row['tax_codes'] === [] ? 'no tax' : implode(', ', $row['tax_codes'])).' ('.$row['tax_flags'].')';

        if ($row['item'] !== null) {
            $parts[] = 'item: '.$row['item'].($row['sku'] ? " [{$row['sku']}]" : '')." (API id {$row['item_id']})";
        }

        if ($row['account'] !== null) {
            $parts[] = 'account: '.$row['account'];
        }

        $parts[] = $row['section'];

        foreach (['class', 'location'] as $tag) {
            if ($row[$tag] !== null) {
                $parts[] = "{$tag}: {$row[$tag]}";
            }
        }

        return implode(' | ', $parts);
    }

    /**
     * What a text row adds about the line's tax: that the amount includes it
     * (prices that include tax), and that it is the tax as charged rather
     * than worked out. Empty for an ordinary line.
     *
     * @param  array<string, mixed>  $row
     */
    private function taxNote(InvoiceLine|BillLine $line, array $row): string
    {
        $tax = $this->format($this->taxCents($line));

        return match (true) {
            $this->pricesIncludeTax && $row['tax_as_charged'] => " (including {$tax} tax, as charged)",
            $this->pricesIncludeTax => " (including {$tax} tax)",
            $row['tax_as_charged'] => " (tax {$tax}, as charged)",
            default => '',
        };
    }

    /**
     * What the line says: its own description, else the item's name.
     */
    public function description(InvoiceLine|BillLine $line): string
    {
        $text = trim((string) $line->description);

        if ($text !== '') {
            return $text;
        }

        return $line->item->name ?? '(no description)';
    }

    /**
     * The line's tax in the document currency: the primary tax plus any
     * secondary tax (GST + PST on one line).
     */
    public function taxCents(InvoiceLine|BillLine $line): int
    {
        return (int) $line->line_tax_cents + (int) $line->secondary_tax_cents;
    }

    /**
     * @return list<string>
     */
    private function taxCodes(InvoiceLine|BillLine $line): array
    {
        return array_values(array_filter(
            [$line->taxCode?->code, $line->secondaryTaxCode?->code],
            fn (?string $code): bool => $code !== null && $code !== '',
        ));
    }

    public function format(int $cents): string
    {
        return Money::fromCents($cents, $this->currency)->format();
    }

    public function decimal(int $cents): string
    {
        return Money::fromCents($cents, $this->currency)->toDecimalString();
    }

    /**
     * "2", "1.5", "1.35" — a stored decimal (quantity, FX rate) without trailing zeros.
     */
    public static function trimDecimal(mixed $quantity): string
    {
        $text = (string) ($quantity ?? '0');

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /**
     * Rate of a tax code as a percentage string: 500 basis points → "5".
     */
    public static function ratePercent(TaxCode $code): string
    {
        $bp = (int) $code->rate_basis_points;
        $whole = intdiv($bp, 100);
        $fraction = rtrim(str_pad((string) ($bp % 100), 2, '0', STR_PAD_LEFT), '0');

        return $fraction === '' ? (string) $whole : "{$whole}.{$fraction}";
    }
}
