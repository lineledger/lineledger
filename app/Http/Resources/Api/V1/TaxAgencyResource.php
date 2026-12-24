<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Concerns\HasVersionFields;
use App\Models\TaxAgency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TaxAgency
 */
class TaxAgencyResource extends JsonResource
{
    use HasVersionFields;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'registration_number' => $this->registration_number,
            'payable_account_id' => $this->payable_account_id,
            // HMRC's Flat Rate Scheme (UK VAT): the rates oldest first and the
            // first day back under the normal rules, or null when the agency
            // is not on the scheme. The two accounts are where a filed return
            // posts the scheme's effect.
            'flat_rate_scheme' => $this->flatRateScheme()?->toArray(),
            'flat_rate_income_account_id' => $this->flat_rate_income_account_id !== null ? (int) $this->flat_rate_income_account_id : null,
            'flat_rate_expense_account_id' => $this->flat_rate_expense_account_id !== null ? (int) $this->flat_rate_expense_account_id : null,
            'is_active' => (bool) $this->is_active,
            ...$this->versionFields(),
        ];
    }
}
