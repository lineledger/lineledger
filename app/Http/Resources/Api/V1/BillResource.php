<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Concerns\HasVersionFields;
use App\Models\Bill;
use App\Support\Currency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Bill
 */
class BillResource extends JsonResource
{
    use HasVersionFields;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'bill_no' => $this->bill_no,
            'bill_type' => $this->bill_type?->value,
            'contact_id' => $this->contact_id,
            'vendor_reference' => $this->vendor_reference,
            'bill_date' => optional($this->bill_date)->toDateString(),
            'due_date' => optional($this->due_date)->toDateString(),
            'terms_id' => $this->terms_id,
            'status' => $this->status?->value,
            'subtotal_cents' => (int) $this->subtotal_cents,
            'tax_cents' => (int) $this->tax_cents,
            'total_cents' => (int) $this->total_cents,
            'amount_paid_cents' => (int) $this->amount_paid_cents,
            // getAttribute: the bill's currency columns carry no @property for Larastan.
            'currency_code' => $this->getAttribute('currency_code'),
            'fx_rate' => Currency::normalizeRate($this->getAttribute('fx_rate')),
            'home_total_cents' => $this->getAttribute('home_total_cents') !== null ? (int) $this->getAttribute('home_total_cents') : null,
            'memo' => $this->memo,
            'posted_at' => optional($this->posted_at)->toIso8601String(),
            'journal_entry_id' => $this->journal_entry_id,
            'lines' => $this->lines->map(fn ($line) => [
                'id' => $line->id,
                'item_id' => $line->item_id,
                'account_id' => $line->account_id,
                'description' => $line->description,
                'quantity' => (string) $line->quantity,
                'unit_price_cents' => (int) $line->unit_price_cents,
                'line_discount_pct' => $line->line_discount_pct,
                'line_discount_cents' => (int) $line->line_discount_cents,
                'tax_code_id' => $line->tax_code_id,
                'secondary_tax_code_id' => $line->secondary_tax_code_id,
                'line_subtotal_cents' => (int) $line->line_subtotal_cents,
                'line_tax_cents' => (int) $line->line_tax_cents,
                'secondary_tax_cents' => (int) $line->secondary_tax_cents,
                // As typed on the line, in place of the computed tax: what the bill says,
                // before any business_use_percent.
                'tax_override_cents' => $line->tax_override_cents,
                'secondary_tax_override_cents' => $line->secondary_tax_override_cents,
                'line_total_cents' => (int) $line->line_total_cents,
                // Mixed-use expense: the share booked, and the receipt's subtotal it came from.
                'business_use_percent' => $line->business_use_percent,
                'full_amount_cents' => $line->full_amount_cents !== null ? (int) $line->full_amount_cents : null,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
            ])->all(),
            ...$this->versionFields(),
        ];
    }
}
