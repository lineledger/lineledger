<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Company;
use App\Models\CreditMemo;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCreditMemoRequest extends FormRequest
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
            'credit_memo_date' => ['required', 'date'],
            'memo' => ['nullable', 'string'],
            // A foreign-currency credit memo's own exchange rate (see SaveCreditMemo).
            'fx_rate' => ['nullable', 'numeric', 'decimal:0,8', 'gt:0', 'max:9999999999'],
            // The lines' prices are gross, with the tax taken out of them.
            'prices_include_tax' => SalesLineRules::pricesIncludeTax(),

            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'lines.*.description' => ['nullable', 'string', 'max:1000'],
            // Negative allowed (a re-charge inside the credit), zero refused.
            'lines.*.quantity' => CreditMemoLineRules::quantity(),
            // 0 or more, except on a Discount item line, which is returned with a
            // negative price (SalesLineRules::validatePricesNotNegative()), and on
            // the credit memo of a sales receipt's refund (after() below).
            'lines.*.unit_price_cents' => ['required_without:lines.*.item_id', 'nullable', 'integer', 'min:-999999999999', 'max:999999999999'],
            'lines.*.account_id' => ['required_without:lines.*.item_id', 'nullable', 'integer', $inCompany('accounts')],
            'lines.*.item_id' => ['nullable', 'integer', $inCompany('items')],
            'lines.*.rate_pct' => ['nullable', 'numeric', 'between:0,100'],
            'lines.*.tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
            'lines.*.secondary_tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
            ...SalesLineRules::optionalFields($company),
            ...SalesLineRules::statedTaxFields(),
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        $creditMemo = $this->route('creditMemo');
        // The credit memo of a sales receipt's refund has that receipt's lines,
        // and a coupon or a gift card on one is a line with a negative price. It
        // has to be accepted back as it was read.
        $refundsSale = $creditMemo instanceof CreditMemo && $creditMemo->sales_receipt_id !== null;

        return [
            function (Validator $validator) use ($refundsSale): void {
                if (! $refundsSale) {
                    SalesLineRules::validatePricesNotNegative($validator, (array) $this->input('lines', []));
                }
            },
            fn (Validator $validator) => SalesLineRules::validatePercentages($validator, (array) $this->input('lines', []), amountDiscounts: true),
            fn (Validator $validator) => SalesLineRules::validateAmountsFit($validator, (array) $this->input('lines', [])),
            fn (Validator $validator) => SalesLineRules::validateExchangeRateGivesHomeValue($validator, $this->input('fx_rate'), (array) $this->input('lines', [])),
            fn (Validator $validator) => CreditMemoLineRules::validatePositiveTotal(
                $validator,
                (array) $this->input('lines', []),
                // Where prices include tax, the prices already count it.
                withStatedTax: ! ($this->input('prices_include_tax') ?? ($creditMemo instanceof CreditMemo && $creditMemo->prices_include_tax)),
            ),
        ];
    }
}
