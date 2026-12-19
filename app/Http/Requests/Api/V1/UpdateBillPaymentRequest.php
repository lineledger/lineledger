<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Models\Bill;
use App\Models\Company;
use App\Rules\BillPaymentSource;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBillPaymentRequest extends FormRequest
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

        $inCompany = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $company->id);

        $payment = $this->route('billPayment');
        $type = $payment?->payment_type ?? BillType::Vendor;
        $contactRole = $type === BillType::Reimbursement ? 'is_employee' : 'is_vendor';

        return [
            'contact_id' => [
                'required',
                'integer',
                Rule::exists('contacts', 'id')
                    ->where('company_id', $company->id)
                    ->where($contactRole, true),
            ],
            'payment_date' => ['required', 'date'],
            'paid_from_account_id' => ['required', 'integer', $inCompany('accounts'), new BillPaymentSource($payment?->paid_from_account_id)],
            'payment_method_id' => ['nullable', 'integer', $inCompany('payment_methods')],
            'reference' => ['nullable', 'string', 'max:100'],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:999999999999'],
            // The rate the bank used, for a payment in a foreign currency. The
            // Action refuses one sent for a home-currency payment.
            'fx_rate' => ['nullable', 'numeric', 'decimal:0,8', 'gt:0', 'max:9999999999'],
            'memo' => ['nullable', 'string'],

            'applications' => ['nullable', 'array', 'max:1000'],
            'applications.*.bill_id' => ['required', 'integer', $inCompany('bills')],
            'applications.*.amount_cents' => ['required', 'integer', 'min:1', 'max:999999999999'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            $applied = collect($this->input('applications', []))->sum('amount_cents');
            $total = (int) $this->input('amount_cents', 0);

            if ($applied > $total) {
                $v->errors()->add('applications', 'Sum of application amounts cannot exceed the payment amount.');
            }

            $payment = $this->route('billPayment');
            $type = ($payment?->payment_type ?? BillType::Vendor)->value;
            $contactId = (int) $this->input('contact_id', 0);

            foreach ((array) $this->input('applications', []) as $i => $app) {
                $billId = $app['bill_id'] ?? null;
                if (! $billId) {
                    continue;
                }

                $exists = Bill::query()
                    ->where('id', $billId)
                    ->where('contact_id', $contactId)
                    ->where('bill_type', $type)
                    ->whereIn('status', [BillStatus::Posted->value, BillStatus::Partial->value, BillStatus::Paid->value])
                    ->exists();

                if (! $exists) {
                    $v->errors()->add("applications.$i.bill_id", 'Bill does not belong to the same contact.');
                }
            }
        });
    }
}
