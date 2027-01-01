<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\AccountSubtype;
use App\Models\Cheque;
use App\Models\Company;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateChequeRequest extends FormRequest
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

        return [
            'bank_account_id' => [
                'required',
                'integer',
                Rule::exists('accounts', 'id')
                    ->where('company_id', $company->id)
                    ->where('subtype', AccountSubtype::Bank->value),
            ],
            'cheque_no' => ['required', 'string', 'max:40'],
            'cheque_date' => ['required', 'date'],
            'payee_contact_id' => ['nullable', 'integer', $inCompany('contacts')],
            'payee_name' => ['required_without:payee_contact_id', 'nullable', 'string', 'max:255'],
            'memo' => ['nullable', 'string'],
            // The cheque's own exchange rate, when its bank account is in a
            // foreign currency (see SaveCheque).
            'fx_rate' => ['nullable', 'numeric', 'decimal:0,8', 'gt:0', 'max:9999999999'],

            // Snapshotted onto the cheque; omit it and the payee contact's
            // billing address is used.
            'payee_address' => ['sometimes', 'array'],
            'payee_address.line1' => ['nullable', 'string', 'max:255'],
            'payee_address.line2' => ['nullable', 'string', 'max:255'],
            'payee_address.city' => ['nullable', 'string', 'max:255'],
            'payee_address.region' => ['nullable', 'string', 'max:255'],
            'payee_address.postal_code' => ['nullable', 'string', 'max:255'],
            'payee_address.country' => ['nullable', 'string', 'size:2'],

            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'lines.*.account_id' => ['required', 'integer', $inCompany('accounts')],
            'lines.*.contact_id' => ['nullable', 'integer', $inCompany('contacts')],
            'lines.*.description' => ['nullable', 'string', 'max:1000'],
            'lines.*.amount_cents' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'lines.*.tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
            'lines.*.secondary_tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
            // Mixed-use expense: the business share of the line's receipt (Expense accounts only).
            'lines.*.business_use_percent' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            // What the line is tracked under. An update rewrites the lines, so
            // a tag that is not accepted here is a tag it would clear.
            'lines.*.class_id' => ['nullable', 'integer', $inCompany('classifications')],
            'lines.*.location_id' => ['nullable', 'integer', $inCompany('locations')],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        // A PATCH on a draft leaves it a draft — nothing reaches the ledger, so
        // the Accounts Receivable / Payable contact is only demanded once the
        // cheque is posted (this edit reposts it).
        $cheque = $this->route('cheque');

        if (! $cheque instanceof Cheque || $cheque->journal_entry_id === null) {
            return;
        }

        $validator->after(function (Validator $validator): void {
            ControlAccountLineRules::validateContacts(
                $validator,
                (array) $this->input('lines', []),
                ControlAccountLineRules::hasAmount(...),
            );
        });
    }
}
