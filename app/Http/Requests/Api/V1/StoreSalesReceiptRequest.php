<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Company;
use App\Rules\PaymentDepositAccount;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSalesReceiptRequest extends FormRequest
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
            'post' => ['sometimes', 'boolean'],
            'sales_receipt_no' => ['nullable', 'string', 'max:40', Rule::unique('sales_receipts', 'sales_receipt_no')->where('company_id', $company->id)],
            // Optional: a walk-in or guest-checkout sale has no customer.
            'contact_id' => [
                'nullable',
                'integer',
                Rule::exists('contacts', 'id')
                    ->where('company_id', $company->id)
                    ->where('is_customer', true),
            ],
            'receipt_date' => ['required', 'date'],
            'deposit_to_account_id' => ['required', 'integer', $inCompany('accounts'), new PaymentDepositAccount],
            'payment_method_id' => ['nullable', 'integer', $inCompany('payment_methods')],
            'reference' => ['nullable', 'string', 'max:100'],
            'memo' => ['nullable', 'string'],
            // Fixed when the receipt is created. Left out, the customer's
            // currency applies, or the home currency without a customer.
            'currency_code' => ['nullable', 'string', Rule::in($this->currencyCodes($company))],
            // A foreign-currency receipt's own exchange rate (see SaveSalesReceipt).
            'fx_rate' => ['nullable', 'numeric', 'decimal:0,8', 'gt:0', 'max:9999999999'],
            // The lines' prices are gross, with the tax taken out of them.
            'prices_include_tax' => SalesLineRules::pricesIncludeTax(),

            ...SalesReceiptLineRules::rules($company),
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->currency_code)) {
            $this->merge(['currency_code' => mb_strtoupper(trim($this->currency_code))]);
        }
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => SalesLineRules::validatePercentages($validator, (array) $this->input('lines', []), amountDiscounts: true),
            fn (Validator $validator) => SalesLineRules::validateAmountsFit($validator, (array) $this->input('lines', [])),
            fn (Validator $validator) => SalesLineRules::validateExchangeRateGivesHomeValue($validator, $this->input('fx_rate'), (array) $this->input('lines', [])),
            fn (Validator $validator) => InvoiceLineRules::validatePricesKnown($validator, (array) $this->input('lines', [])),
            fn (Validator $validator) => SalesReceiptLineRules::validateTotalNotBelowZero(
                $validator,
                (array) $this->input('lines', []),
                (bool) $this->input('prices_include_tax'),
            ),
        ];
    }

    /**
     * The currencies a sales receipt can be in: the home currency and the
     * foreign ones the organization has turned on.
     *
     * @return list<string>
     */
    private function currencyCodes(Company $company): array
    {
        return [
            mb_strtoupper((string) $company->currency_code),
            ...$company->currencies()
                ->where('is_home', false)
                ->where('is_active', true)
                ->pluck('currency_code')
                ->map(fn ($code) => mb_strtoupper((string) $code))
                ->all(),
        ];
    }
}
