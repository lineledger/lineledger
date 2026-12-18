<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Concerns\HasVersionFields;
use App\Models\SalesReceipt;
use App\Support\Currency;
use App\Support\Sales\DocumentLineSequence;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SalesReceipt
 */
class SalesReceiptResource extends JsonResource
{
    use HasVersionFields;

    /**
     * Eager-load these before building the resource: the lines, and the
     * deposit line deposit_id is read from.
     */
    public const RELATIONS = ['lines', 'holdingDepositLine'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $lineAmounts = DocumentLineSequence::amounts($this->lines);

        return [
            'id' => $this->id,
            'sales_receipt_no' => $this->sales_receipt_no,
            // Null for a sale with no customer on file (a walk-in, a guest checkout).
            'contact_id' => $this->contact_id,
            'receipt_date' => optional($this->receipt_date)->toDateString(),
            'deposit_to_account_id' => $this->deposit_to_account_id,
            // Read-only: the deposit (a draft or posted one) that has taken
            // this receipt out of Undeposited Funds. While it is set the
            // receipt can't be voided and its total can't change.
            'deposit_id' => $this->holdingDepositLine?->deposit_id,
            'payment_method_id' => $this->payment_method_id,
            'reference' => $this->reference,
            'status' => $this->status->value,
            'subtotal_cents' => (int) $this->subtotal_cents,
            'tax_cents' => (int) $this->tax_cents,
            'total_cents' => (int) $this->total_cents,
            // A foreign-currency receipt: its currency, the rate it converts
            // at (sent with it, or the rate on file locked at first post) and
            // the home value that gives. All null on a home-currency receipt.
            'currency_code' => $this->currency_code,
            'fx_rate' => Currency::normalizeRate($this->getAttribute('fx_rate')),
            'home_total_cents' => $this->home_total_cents !== null ? (int) $this->home_total_cents : null,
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
                // the amount, and the percentage it came from when one was given.
                'line_discount_cents' => (int) $line->line_discount_cents,
                'line_discount_pct' => $line->line_discount_pct !== null ? (string) $line->line_discount_pct : null,
                'amount_cents' => $lineAmounts[$index],
                'account_id' => $line->account_id,
                'item_id' => $line->item_id,
                'tax_code_id' => $line->tax_code_id,
                'secondary_tax_code_id' => $line->secondary_tax_code_id,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
                'fund_id' => $line->fund_id,
                'line_subtotal_cents' => (int) $line->line_subtotal_cents,
                'line_tax_cents' => (int) $line->line_tax_cents,
                'secondary_tax_cents' => (int) $line->secondary_tax_cents,
                'line_total_cents' => (int) $line->line_total_cents,
            ])->all(),
            ...$this->versionFields(),
        ];
    }
}
