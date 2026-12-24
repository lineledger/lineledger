<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\ReceiptStatus;
use App\Http\Resources\Api\V1\Concerns\HasVersionFields;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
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
     * Eager-load these before building the resource: the lines, the deposit
     * line deposit_id is read from, and the refunds (each credit memo with
     * the card refunds that pay it back) refunded_cents and refunds are read
     * from.
     */
    public const RELATIONS = ['lines', 'holdingDepositLine', 'refundCreditMemos.refundReceipts'];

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
            // Read-only: what the refunds of this receipt that stand come to
            // (POST …/refund), and each of them: its credit memo, and the card
            // refund that paid it back (null once that refund is voided).
            // Void credit memos are left out. While a refund stands the
            // receipt can't be voided and its total can't go below it.
            'refunded_cents' => $this->refundedCents(),
            'refunds' => $this->refundCreditMemos->map(fn (CreditMemo $creditMemo): array => [
                'credit_memo_id' => $creditMemo->id,
                'credit_memo_no' => $creditMemo->credit_memo_no,
                'total_cents' => (int) $creditMemo->total_cents,
                'receipt_id' => $creditMemo->refundReceipts
                    ->reject(fn (CustomerReceipt $refund): bool => $refund->status === ReceiptStatus::Void)
                    ->sortBy('id')
                    ->first()?->id,
            ])->values()->all(),
            // The lines' prices are gross and the tax was taken out of them:
            // unit_price_cents and amount_cents then include tax, while
            // line_subtotal_cents stays the net.
            'prices_include_tax' => (bool) $this->prices_include_tax,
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
                'fund_id' => $line->fund_id,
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
