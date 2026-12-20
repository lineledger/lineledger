<?php

namespace App\Http\Requests\Api\V1;

use App\Actions\Purchasing\SaveBill;
use App\Models\Company;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Arr;

/**
 * Rules for the fields a bill line carries besides its quantity, price, account,
 * item and tax codes: the ones the web form saves, which a client has to be able to
 * send back as it read them or a full update would clear them and change what the
 * bill comes to. They have the names and the limits of a sales line's
 * ({@see SalesLineRules}). {@see SaveBill} stores them.
 */
final class BillLineRules
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function optionalFields(Company $company): array
    {
        // Zero or more, as a bill's prices are.
        $tax = ['nullable', 'integer', 'min:0', 'max:'.SalesLineRules::MAX_TAX_CENTS];

        return [
            // A bill line has no service date.
            ...Arr::except(SalesLineRules::optionalFields($company), ['lines.*.service_date']),
            'lines.*.tax_override_cents' => $tax,
            'lines.*.secondary_tax_override_cents' => $tax,
        ];
    }

    /**
     * Refuse what SaveBill would drop or could not store, so nothing the client sent
     * is lost without a word:
     *
     *  - a discount sent as an amount only. The web form holds the percentage, so it
     *    could neither show the amount nor keep it;
     *  - a discount that comes to more than its 4-byte column holds;
     *  - a tax amount with no tax code beside it, which has no agency to post to. 0
     *    there states nothing.
     *
     * A tax amount on a line of 0.00 is fine, unlike on a sale: a customs broker bills
     * the tax alone.
     *
     * @param  array<int, mixed>  $lines
     */
    public static function validate(Validator $validator, array $lines): void
    {
        // A malformed line already has its own field error.
        if ($validator->errors()->hasAny(['lines', 'lines.*'])) {
            return;
        }

        foreach ($lines as $index => $line) {
            if (! is_array($line)) {
                continue;
            }

            if (SalesLineRules::amountWithoutPercentage($line, 'line_discount')) {
                $validator->errors()->add("lines.{$index}.line_discount_cents", 'A line\'s discount is a percentage: send line_discount_pct.');
            }

            if ((float) ($line['quantity'] ?? 0) * (float) ($line['unit_price_cents'] ?? 0) * (float) ($line['line_discount_pct'] ?? 0) / 100 > SalesLineRules::MAX_ADJUSTMENT_CENTS) {
                $validator->errors()->add("lines.{$index}.line_discount_pct", 'This discount comes to more than 21,474,836.47, the most a line\'s discount can be.');
            }

            foreach (['tax_override_cents' => 'tax_code_id', 'secondary_tax_override_cents' => 'secondary_tax_code_id'] as $tax => $code) {
                if ((int) ($line[$tax] ?? 0) !== 0 && blank($line[$code] ?? null)) {
                    $validator->errors()->add("lines.{$index}.{$tax}", 'A tax amount needs its tax code on the same line: without one there is no tax agency to post it to.');
                }
            }
        }
    }
}
