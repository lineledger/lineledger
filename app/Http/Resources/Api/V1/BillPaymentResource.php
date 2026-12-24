<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Concerns\HasVersionFields;
use App\Models\BillPayment;
use App\Support\Currency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin BillPayment
 */
class BillPaymentResource extends JsonResource
{
    use HasVersionFields;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'payment_no' => $this->payment_no,
            'payment_type' => $this->payment_type?->value,
            'contact_id' => $this->contact_id,
            'payment_date' => optional($this->payment_date)->toDateString(),
            'paid_from_account_id' => $this->paid_from_account_id,
            'payment_method_id' => $this->payment_method_id,
            'reference' => $this->reference,
            'amount_cents' => (int) $this->amount_cents,
            // A foreign-currency payment: its currency, the rate it converts
            // at (typed on the payment, or the rate on file locked at first
            // post) and the home value that gives. All null on a
            // home-currency payment; the last two null until a rate is set.
            'currency_code' => $this->getAttribute('currency_code'),
            'fx_rate' => Currency::normalizeRate($this->getAttribute('fx_rate')),
            'home_amount_cents' => $this->home_amount_cents !== null ? (int) $this->home_amount_cents : null,
            'memo' => $this->memo,
            'status' => $this->status?->value,
            'posted_at' => optional($this->posted_at)->toIso8601String(),
            'journal_entry_id' => $this->journal_entry_id,
            'applications' => $this->applications->map(fn ($app) => [
                'id' => $app->id,
                'bill_id' => $app->bill_id,
                'amount_cents' => (int) $app->amount_cents,
            ])->all(),
            ...$this->versionFields(),
        ];
    }
}
