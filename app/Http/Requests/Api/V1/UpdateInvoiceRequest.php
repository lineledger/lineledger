<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\SalesDocumentKind;
use App\Models\Company;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateInvoiceRequest extends FormRequest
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
            // Must be the currency the invoice was created in: see DocumentCurrencyGuard.
            'currency_code' => ['nullable', 'string'],
            // A foreign-currency invoice's own exchange rate (see SaveInvoice).
            'fx_rate' => ['nullable', 'numeric', 'decimal:0,8', 'gt:0', 'max:9999999999'],
            // A discount on the whole invoice, off the lines' subtotal. A
            // percentage, like a line's (see SalesLineRules::validatePercentages()).
            'document_discount_pct' => ['nullable', 'numeric', 'between:0,100', 'decimal:0,4'],
            'document_discount_cents' => SalesLineRules::documentDiscountCents((bool) ($this->input('prices_include_tax') ?? $this->route('invoice')?->prices_include_tax)),
            // True works the tax out after that discount on an invoice from
            // before 1.6.0, which charged it before (see DocumentDiscount).
            'document_discount_reduces_tax' => ['nullable', 'boolean'],
            // The lines' prices are gross, with the tax taken out of them.
            'prices_include_tax' => SalesLineRules::pricesIncludeTax(),

            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'lines.*.description' => ['nullable', 'string', 'max:1000'],
            'lines.*.quantity' => ['required_without:lines.*.item_id', 'nullable', 'numeric', 'gt:0', 'max:1000000'],
            'lines.*.unit_price_cents' => ['required_without:lines.*.item_id', 'nullable', 'integer', 'min:-999999999999', 'max:999999999999'],
            'lines.*.account_id' => ['required_without:lines.*.item_id', 'nullable', 'integer', $inCompany('accounts')],
            'lines.*.item_id' => ['nullable', 'integer', $inCompany('items')],
            'lines.*.rate_pct' => ['nullable', 'numeric', 'between:0,100'],
            'lines.*.tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
            'lines.*.secondary_tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
            ...SalesLineRules::optionalFields($company, withMarkup: true),
            ...SalesLineRules::statedTaxFields(),
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => SalesLineRules::validatePercentages($validator, (array) $this->input('lines', []), withMarkup: true, amountDiscounts: true),
            fn (Validator $validator) => SalesLineRules::validateAmountsFit($validator, (array) $this->input('lines', []), withMarkup: true),
            fn (Validator $validator) => SalesLineRules::validateDocumentDiscountFits($validator, $this->documentDiscountPct(), (array) $this->input('lines', [])),
            fn (Validator $validator) => SalesLineRules::validateExchangeRateGivesHomeValue($validator, $this->input('fx_rate'), (array) $this->input('lines', []), withMarkup: true),
            function (Validator $validator): void {
                if (SalesLineRules::amountWithoutPercentage($this->all(), 'document_discount')) {
                    $validator->errors()->add(
                        'document_discount_cents',
                        'An invoice\'s discount is a percentage: send document_discount_pct. For a fixed amount off, add a Discount item line.',
                    );
                }
            },
            fn (Validator $validator) => InvoiceLineRules::validateTotal(
                $validator,
                (array) $this->input('lines', []),
                SalesDocumentKind::Invoice,
                (bool) ($this->input('prices_include_tax') ?? $this->route('invoice')?->prices_include_tax),
                'The invoice total can\'t be below zero. Use a credit memo for a net credit.',
            ),
        ];
    }

    /** The percentage the invoice will have: left out, with its amount, the saved one stays. */
    private function documentDiscountPct(): mixed
    {
        return $this->hasAny(['document_discount_pct', 'document_discount_cents'])
            ? $this->input('document_discount_pct')
            : $this->route('invoice')?->document_discount_pct;
    }
}
