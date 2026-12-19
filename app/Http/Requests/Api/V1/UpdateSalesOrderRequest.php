<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Company;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSalesOrderRequest extends FormRequest
{
    use AcceptsMetadata;
    use KeepsLineOrder;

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

        $inCompany = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $company->id);

        return [
            'contact_id' => [
                'required',
                'integer',
                Rule::exists('contacts', 'id')
                    ->where('company_id', $company->id)
                    ->where('is_customer', true),
            ],
            'order_date' => ['required', 'date'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:order_date'],
            'terms_id' => ['nullable', 'integer', $inCompany('payment_terms')],
            'memo' => ['nullable', 'string'],
            'customer_message' => ['nullable', 'string'],

            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'lines.*.description' => ['nullable', 'string', 'max:1000'],
            'lines.*.quantity' => ['required_without:lines.*.item_id', 'nullable', 'numeric', 'gt:0', 'max:1000000'],
            // 0 or more, except on a Discount item line, which is returned with a
            // negative price (SalesLineRules::validatePricesNotNegative()).
            'lines.*.unit_price_cents' => ['required_without:lines.*.item_id', 'nullable', 'integer', 'min:-999999999999', 'max:999999999999'],
            'lines.*.account_id' => ['required_without:lines.*.item_id', 'nullable', 'integer', $inCompany('accounts')],
            'lines.*.item_id' => ['nullable', 'integer', $inCompany('items')],
            'lines.*.rate_pct' => ['nullable', 'numeric', 'between:0,100'],
            'lines.*.tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
            'lines.*.secondary_tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
            ...SalesLineRules::optionalFields($company),
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => SalesLineRules::validatePricesNotNegative($validator, (array) $this->input('lines', [])),
            fn (Validator $validator) => SalesLineRules::validatePercentages($validator, (array) $this->input('lines', [])),
            fn (Validator $validator) => SalesLineRules::validateAmountsFit($validator, (array) $this->input('lines', [])),
        ];
    }

    /**
     * An order read from the API reports each line's quantity as qty_ordered.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('lines')) {
            $this->merge(['lines' => SalesOrderLineRules::acceptQtyOrdered($this->input('lines'))]);
        }
    }
}
