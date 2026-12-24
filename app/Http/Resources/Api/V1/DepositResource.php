<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Concerns\HasVersionFields;
use App\Models\Deposit;
use App\Support\Currency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Deposit
 */
class DepositResource extends JsonResource
{
    use HasVersionFields;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $currency = $this->foreignCurrency();

        return [
            'id' => $this->id,
            'deposit_no' => $this->deposit_no,
            'bank_account_id' => $this->bank_account_id,
            'deposit_date' => optional($this->deposit_date)->toDateString(),
            'memo' => $this->memo,
            'amount_cents' => (int) $this->amount_cents,
            // Set only when the bank account is in a foreign currency.
            'currency_code' => $currency,
            'fx_rate' => $currency !== null ? Currency::normalizeRate($this->getAttribute('fx_rate')) : null,
            'home_amount_cents' => $currency !== null && $this->getAttribute('home_amount_cents') !== null ? (int) $this->getAttribute('home_amount_cents') : null,
            'status' => $this->status?->value,
            'posted_at' => optional($this->posted_at)->toIso8601String(),
            'journal_entry_id' => $this->journal_entry_id,
            'lines' => $this->lines->map(fn ($line) => [
                'id' => $line->id,
                // A line deposits a payment (customer_receipt_id) or a sales
                // receipt (sales_receipt_id) out of Undeposited Funds, or else
                // credits account_id.
                'customer_receipt_id' => $line->customer_receipt_id,
                'sales_receipt_id' => $line->sales_receipt_id,
                'account_id' => $line->account_id,
                'contact_id' => $line->contact_id,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
                'description' => $line->description,
                'amount_cents' => (int) $line->amount_cents,
            ])->all(),
            ...$this->versionFields(),
        ];
    }

    /**
     * The deposit's currency: its bank account's, when that is a foreign one.
     */
    private function foreignCurrency(): ?string
    {
        $code = $this->bankAccount?->currency_code;
        $company = app()->bound('current_company') ? app('current_company') : $this->company;

        if ($code === null || $company === null || $company->isHomeCurrency($code)) {
            return null;
        }

        return mb_strtoupper((string) $code);
    }
}
