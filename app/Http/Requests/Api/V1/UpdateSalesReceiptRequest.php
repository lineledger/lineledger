<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Company;
use App\Models\SalesReceipt;
use App\Rules\PaymentDepositAccount;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSalesReceiptRequest extends FormRequest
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
            // Optional: a walk-in or guest-checkout sale has no customer.
            'contact_id' => [
                'nullable',
                'integer',
                Rule::exists('contacts', 'id')
                    ->where('company_id', $company->id)
                    ->where('is_customer', true),
            ],
            'receipt_date' => ['required', 'date'],
            'deposit_to_account_id' => ['required', 'integer', $inCompany('accounts'), new PaymentDepositAccount($this->route('salesReceipt')?->deposit_to_account_id)],
            'payment_method_id' => ['nullable', 'integer', $inCompany('payment_methods')],
            'reference' => ['nullable', 'string', 'max:100'],
            'memo' => ['nullable', 'string'],
            // A receipt keeps its currency: sending the one it has back is
            // fine, another is refused below.
            'currency_code' => ['nullable', 'string'],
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
            fn (Validator $validator) => $this->validateCurrencyUnchanged($validator),
            fn (Validator $validator) => SalesLineRules::validatePercentages($validator, (array) $this->input('lines', []), amountDiscounts: true),
            fn (Validator $validator) => SalesLineRules::validateAmountsFit($validator, (array) $this->input('lines', [])),
            fn (Validator $validator) => SalesLineRules::validateExchangeRateGivesHomeValue($validator, $this->input('fx_rate'), (array) $this->input('lines', [])),
            fn (Validator $validator) => InvoiceLineRules::validatePricesKnown($validator, (array) $this->input('lines', [])),
            fn (Validator $validator) => SalesReceiptLineRules::validateTotalNotBelowZero(
                $validator,
                (array) $this->input('lines', []),
                (bool) ($this->input('prices_include_tax') ?? $this->route('salesReceipt')?->prices_include_tax),
            ),
        ];
    }

    private function validateCurrencyUnchanged(Validator $validator): void
    {
        $receipt = $this->route('salesReceipt');
        $sent = $this->input('currency_code');

        if (! $receipt instanceof SalesReceipt || ! is_string($sent) || $sent === '') {
            return;
        }

        $company = app('current_company');
        assert($company instanceof Company);

        $current = mb_strtoupper((string) ($receipt->currency_code ?? $company->currency_code));

        if ($sent !== $current) {
            $validator->errors()->add('currency_code', "A sales receipt keeps the currency it was created in ({$current}).");
        }
    }
}
