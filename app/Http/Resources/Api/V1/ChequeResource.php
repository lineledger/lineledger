<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Concerns\HasVersionFields;
use App\Models\Cheque;
use App\Support\Currency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Cheque
 */
class ChequeResource extends JsonResource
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
            'cheque_no' => $this->cheque_no,
            'bank_account_id' => $this->bank_account_id,
            'cheque_date' => optional($this->cheque_date)->toDateString(),
            'payee_contact_id' => $this->payee_contact_id,
            'payee_name' => $this->payee_name,
            'credit_memo_id' => $this->credit_memo_id,
            'refunded_receipt_id' => $this->refunded_receipt_id,
            'from_invoice_id' => $this->from_invoice_id,
            'memo' => $this->memo,
            'amount_cents' => (int) $this->amount_cents,
            // Set only when the bank account is in a foreign currency.
            'currency_code' => $currency,
            'fx_rate' => $currency !== null ? Currency::normalizeRate($this->getAttribute('fx_rate')) : null,
            'home_amount_cents' => $currency !== null && $this->getAttribute('home_amount_cents') !== null ? (int) $this->getAttribute('home_amount_cents') : null,
            'status' => $this->status?->value,
            'posted_at' => optional($this->posted_at)->toIso8601String(),
            'journal_entry_id' => $this->journal_entry_id,
            'payee_address' => [
                'line1' => $this->payee_line1,
                'line2' => $this->payee_line2,
                'city' => $this->payee_city,
                'region' => $this->payee_region,
                'postal_code' => $this->payee_postal_code,
                'country' => $this->payee_country,
            ],
            'lines' => $this->lines->map(fn ($line) => [
                'id' => $line->id,
                'account_id' => $line->account_id,
                'contact_id' => $line->contact_id,
                'description' => $line->description,
                'amount_cents' => (int) $line->amount_cents,
                'tax_code_id' => $line->tax_code_id,
                'secondary_tax_code_id' => $line->secondary_tax_code_id,
                'tax_cents' => (int) $line->tax_cents,
                'secondary_tax_cents' => (int) $line->secondary_tax_cents,
                // Mixed-use expense: the share booked, and the receipt's amount it came from.
                'business_use_percent' => $line->business_use_percent,
                'full_amount_cents' => $line->full_amount_cents !== null ? (int) $line->full_amount_cents : null,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
            ])->all(),
            ...$this->versionFields(),
        ];
    }

    /**
     * The cheque's currency: its bank account's, when that is a foreign one.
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
