<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Company;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTaxAgencyRequest extends FormRequest
{
    use AcceptsMetadata;

    public function authorize(): bool
    {
        return app()->bound('current_api_key');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $company = app('current_company');
        assert($company instanceof Company);

        return [
            'name' => ['required', 'string', 'max:255'],
            'registration_number' => ['nullable', 'string', 'max:50'],
            'payable_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $company->id)],
            'is_active' => ['sometimes', 'boolean'],
            // HMRC's Flat Rate Scheme, for a UK VAT agency. Each of the three
            // keys is optional: leave one out and what is saved stays as it
            // is; a null scheme turns it off. Only the shape is checked here
            // (a scheme with no `rates` key is a mistake, not "off").
            // SaveTaxAgency owns the rules: who may use the scheme, the range
            // and order of the rates, and which accounts qualify.
            'flat_rate_scheme' => ['sometimes', 'nullable', 'array'],
            'flat_rate_scheme.rates' => ['required_with:flat_rate_scheme', 'array', 'max:1000'],
            'flat_rate_scheme.rates.*.from' => ['required', 'date_format:Y-m-d'],
            'flat_rate_scheme.rates.*.basis_points' => ['required', 'integer'],
            'flat_rate_scheme.left_on' => ['nullable', 'date_format:Y-m-d'],
            'flat_rate_income_account_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('accounts', 'id')->where('company_id', $company->id),
            ],
            'flat_rate_expense_account_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('accounts', 'id')->where('company_id', $company->id),
            ],
        ];
    }
}
