<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Concerns\HasVersionFields;
use App\Models\CreditMemo;
use App\Support\Currency;
use App\Support\Sales\DocumentLineSequence;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CreditMemo
 */
class CreditMemoResource extends JsonResource
{
    use HasVersionFields;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Where prices include tax, a line's printed amount is the gross one
        // its price multiplies out to.
        $lineAmounts = DocumentLineSequence::amounts($this->lines, withTax: (bool) $this->prices_include_tax);

        return [
            'id' => $this->id,
            'credit_memo_no' => $this->credit_memo_no,
            'contact_id' => $this->contact_id,
            // Read-only: the sales receipt this credit memo refunds, when it
            // was made by POST /sales-receipts/{id}/refund; null otherwise.
            'sales_receipt_id' => $this->sales_receipt_id,
            'sales_rep_id' => $this->sales_rep_id,
            'credit_memo_date' => optional($this->credit_memo_date)->toDateString(),
            'status' => $this->status?->value,
            'subtotal_cents' => (int) $this->subtotal_cents,
            'tax_cents' => (int) $this->tax_cents,
            'total_cents' => (int) $this->total_cents,
            // The lines' prices are gross and the tax was taken out of them:
            // unit_price_cents and amount_cents then include tax, while
            // line_subtotal_cents stays the net.
            'prices_include_tax' => (bool) $this->prices_include_tax,
            'currency_code' => $this->currency_code,
            'fx_rate' => Currency::normalizeRate($this->getAttribute('fx_rate')),
            'home_total_cents' => $this->getAttribute('home_total_cents') !== null ? (int) $this->getAttribute('home_total_cents') : null,
            'memo' => $this->memo,
            'posted_at' => optional($this->posted_at)->toIso8601String(),
            'journal_entry_id' => $this->journal_entry_id,
            'lines' => $this->lines->values()->map(fn ($line, int $index) => [
                'id' => $line->id,
                'line_type' => $line->line_type->value,
                'description' => $line->description,
                'service_date' => optional($line->service_date)->toDateString(),
                'quantity' => (string) $line->quantity,
                'unit_price_cents' => (int) $line->unit_price_cents,
                'rate_pct' => $line->rate_pct !== null ? (string) $line->rate_pct : null,
                // The line's own discount, already taken off line_subtotal_cents:
                // the amount, and the percentage it came from when one was given
                // (null for a fixed amount off).
                'line_discount_cents' => (int) $line->line_discount_cents,
                'line_discount_pct' => $line->line_discount_pct !== null ? (string) $line->line_discount_pct : null,
                'amount_cents' => $lineAmounts[$index],
                'account_id' => $line->account_id,
                'item_id' => $line->item_id,
                'tax_code_id' => $line->tax_code_id,
                'secondary_tax_code_id' => $line->secondary_tax_code_id,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
                'line_subtotal_cents' => (int) $line->line_subtotal_cents,
                'line_tax_cents' => (int) $line->line_tax_cents,
                'secondary_tax_cents' => (int) $line->secondary_tax_cents,
                // The tax stated for the line's first / second tax code in place
                // of the computed amount; null where the tax was worked out.
                'tax_override_cents' => $line->tax_override_cents !== null ? (int) $line->tax_override_cents : null,
                'secondary_tax_override_cents' => $line->secondary_tax_override_cents !== null ? (int) $line->secondary_tax_override_cents : null,
                'line_total_cents' => (int) $line->line_total_cents,
            ])->all(),
            ...$this->versionFields(),
        ];
    }
}
