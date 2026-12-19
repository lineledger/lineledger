<?php

namespace App\Http\Requests\Api\V1;

use App\Actions\Sales\RefundSalesReceipt;
use App\Models\Company;
use App\Rules\PaymentDepositAccount;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Refund of a sales receipt, whole (no `lines`) or in part (`lines`, shaped
 * like a sales receipt's): a posted credit memo paid back at once by a card
 * refund ({@see RefundSalesReceipt}, which checks the customer, the account
 * and how much of the sale is left to refund).
 */
class RefundSalesReceiptRequest extends FormRequest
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
            'refund_date' => ['required', 'date'],
            // Needed only for a receipt with no customer; otherwise the receipt's own.
            'contact_id' => [
                'nullable',
                'integer',
                Rule::exists('contacts', 'id')
                    ->where('company_id', $company->id)
                    ->where('is_customer', true),
            ],
            // Left out, the account the sale was received into.
            'deposit_to_account_id' => ['nullable', 'integer', $inCompany('accounts'), new PaymentDepositAccount],
            'payment_method_id' => ['nullable', 'integer', $inCompany('payment_methods')],
            'reference' => ['nullable', 'string', 'max:100'],
            'memo' => ['nullable', 'string'],
            // As long as the two columns hold.
            'credit_memo_no' => ['nullable', 'string', 'max:40', Rule::unique('credit_memos', 'credit_memo_no')->where('company_id', $company->id)],
            'receipt_no' => ['nullable', 'string', 'max:40', Rule::unique('customer_receipts', 'receipt_no')->where('company_id', $company->id)],

            // Only left out altogether is the whole receipt refunded: sent as
            // null, "" or [], they are refused rather than taken to mean it.
            ...SalesReceiptLineRules::rules($company),
            'lines' => ['sometimes', 'required', 'array', 'min:1', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.required' => __('Send at least one line to refund, or leave the lines out to refund the whole sales receipt.'),
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        $lines = (array) $this->input('lines', []);

        if ($lines === []) {
            return [];
        }

        return [
            fn (Validator $validator) => SalesLineRules::validatePercentages($validator, $lines, amountDiscounts: true),
            fn (Validator $validator) => SalesLineRules::validateAmountsFit($validator, $lines),
            function (Validator $validator) use ($lines): void {
                // A malformed line already has a precise field error.
                if ($validator->errors()->hasAny(['lines', 'lines.*'])) {
                    return;
                }

                if (InvoiceLineRules::subtotalCents($lines) <= 0) {
                    $validator->errors()->add('lines', 'The lines to refund must come to more than zero.');
                }
            },
        ];
    }
}
