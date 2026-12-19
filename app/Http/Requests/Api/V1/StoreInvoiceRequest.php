<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Company;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInvoiceRequest extends FormRequest
{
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
            'post' => ['sometimes', 'boolean'],
            'invoice_no' => ['nullable', 'string', 'max:40', Rule::unique('invoices', 'invoice_no')->where('company_id', $company->id)],
            'contact_id' => [
                'required',
                'integer',
                Rule::exists('contacts', 'id')
                    ->where('company_id', $company->id)
                    ->where('is_customer', true),
            ],
            'sales_rep_id' => [
                'nullable',
                'integer',
                Rule::exists('contacts', 'id')
                    ->where('company_id', $company->id)
                    ->where('is_employee', true),
            ],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:invoice_date'],
            'terms_id' => ['nullable', 'integer', $inCompany('payment_terms')],
            'form_style_id' => ['nullable', 'integer', $inCompany('form_styles')],
            'memo' => ['nullable', 'string'],
            // The customer's purchase-order number, the invoice's "Customer PO #".
            'customer_po' => ['nullable', 'string', 'max:100'],
            'contract_contact' => ['nullable', 'string', 'max:100'],
            // A foreign-currency invoice's own exchange rate (see SaveInvoice).
            'fx_rate' => ['nullable', 'numeric', 'decimal:0,8', 'gt:0', 'max:9999999999'],

            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'lines.*.description' => ['nullable', 'string', 'max:1000'],
            'lines.*.quantity' => ['required_without:lines.*.item_id', 'nullable', 'numeric', 'gt:0', 'max:1000000'],
            'lines.*.unit_price_cents' => ['required_without:lines.*.item_id', 'nullable', 'integer', 'min:-999999999999', 'max:999999999999'],
            'lines.*.account_id' => ['required_without:lines.*.item_id', 'nullable', 'integer', $inCompany('accounts')],
            'lines.*.item_id' => ['nullable', 'integer', $inCompany('items')],
            'lines.*.rate_pct' => ['nullable', 'numeric', 'between:0,100'],
            'lines.*.tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
            'lines.*.secondary_tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => InvoiceLineRules::validatePositiveTotal(
                $validator,
                (array) $this->input('lines', []),
            ),
        ];
    }
}
