<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Concerns\HasVersionFields;
use App\Models\CustomerReceipt;
use App\Support\Currency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CustomerReceipt
 */
class ReceiptResource extends JsonResource
{
    use HasVersionFields;

    /**
     * Eager-load these before building the resource: the applications and the
     * refunds that unapplied_cents and refunded_cents are worked out from, and
     * the deposit line deposit_id is read from.
     */
    public const RELATIONS = ['applications', 'refundCheques', 'refundReceipts', 'holdingDepositLine'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'receipt_no' => $this->receipt_no,
            'contact_id' => $this->contact_id,
            'receipt_date' => optional($this->receipt_date)->toDateString(),
            'deposit_to_account_id' => $this->deposit_to_account_id,
            // Read-only: the deposit (a draft or posted one) that has taken
            // this payment out of Undeposited Funds. While it is set the
            // payment can't be voided and its amount can't change.
            'deposit_id' => $this->holdingDepositLine?->deposit_id,
            'payment_method_id' => $this->payment_method_id,
            'reference' => $this->reference,
            'amount_cents' => (int) $this->amount_cents,
            // A foreign-currency receipt: its currency, the rate it converts
            // at (typed on the receipt, or the rate on file locked at first
            // post) and the home value that gives. All null on a
            // home-currency receipt; the last two null until a rate is set.
            'currency_code' => $this->currency_code,
            'fx_rate' => Currency::normalizeRate($this->getAttribute('fx_rate')),
            'home_amount_cents' => $this->home_amount_cents !== null ? (int) $this->home_amount_cents : null,
            // The part neither applied to an invoice nor refunded — the
            // customer's credit on this receipt. Applying it is a PUT/PATCH
            // with the full applications list (existing rows plus the new
            // one); refunding it is POST /invoices/{id}/refund. Always 0 on a
            // refund receipt.
            'unapplied_cents' => $this->isRefund()
                ? 0
                : (int) $this->amount_cents - (int) $this->applications->sum('amount_cents') - $this->refundedCents(),
            // Paid back to the customer out of this receipt's unapplied credit.
            'refunded_cents' => $this->isRefund() ? 0 : $this->refundedCents(),
            // On a refund receipt: the credit memo or payment it pays back, and
            // the invoice it was issued from.
            'credit_memo_id' => $this->credit_memo_id,
            'refunded_receipt_id' => $this->refunded_receipt_id,
            'from_invoice_id' => $this->from_invoice_id,
            'memo' => $this->memo,
            'status' => $this->status?->value,
            'posted_at' => optional($this->posted_at)->toIso8601String(),
            'journal_entry_id' => $this->journal_entry_id,
            'applications' => $this->applications->map(fn ($app) => [
                'id' => $app->id,
                'invoice_id' => $app->invoice_id,
                'amount_cents' => (int) $app->amount_cents,
            ])->all(),
            ...$this->versionFields(),
        ];
    }
}
