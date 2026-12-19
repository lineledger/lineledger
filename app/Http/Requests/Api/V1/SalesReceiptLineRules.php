<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Company;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

/**
 * Line validation shared by the sales receipt create and update requests. A
 * sales receipt line has the invoice line's shape: its unit price may be
 * negative (a coupon or a fee taken off the sale as its own line) while the
 * quantity stays positive, and the lines as a whole must still net to money
 * received, because SalesReceiptPoster refuses a total of zero or less.
 */
final class SalesReceiptLineRules
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(Company $company): array
    {
        $inCompany = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $company->id);

        return [
            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'lines.*.description' => ['nullable', 'string', 'max:1000'],
            // A Subtotal or Discount item line needs no quantity, price or account.
            'lines.*.quantity' => ['required_without:lines.*.item_id', 'nullable', 'numeric', 'gt:0', 'max:1000000'],
            'lines.*.unit_price_cents' => ['required_without:lines.*.item_id', 'nullable', 'integer', 'min:-999999999999', 'max:999999999999'],
            'lines.*.account_id' => ['required_without:lines.*.item_id', 'nullable', 'integer', $inCompany('accounts')],
            'lines.*.item_id' => ['nullable', 'integer', $inCompany('items')],
            'lines.*.rate_pct' => ['nullable', 'numeric', 'between:0,100'],
            'lines.*.tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
            'lines.*.secondary_tax_code_id' => ['nullable', 'integer', $inCompany('tax_codes')],
            ...SalesLineRules::optionalFields($company, withFund: true),
            ...SalesLineRules::statedTaxFields(),
        ];
    }

    /**
     * Refuse lines that net to zero or to money owed back. Like
     * {@see InvoiceLineRules::validatePositiveTotal()} this checks the pre-tax
     * subtotal, so it needs no tax-code lookups.
     *
     * @param  array<int, mixed>  $lines
     */
    public static function validatePositiveTotal(Validator $validator, array $lines): void
    {
        // A malformed line already has a precise field error; don't stack a
        // misleading total error on top of it.
        if ($validator->errors()->hasAny(['lines', 'lines.*'])) {
            return;
        }

        if (InvoiceLineRules::subtotalCents($lines) <= 0) {
            $validator->errors()->add('lines', 'The sales receipt total must be greater than zero.');
        }
    }
}
