<?php

namespace App\Http\Requests\Api\V1;

use App\Actions\Sales\SalesLineBuilder;
use App\Models\Company;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

/**
 * Rules for the fields a sales line carries besides its quantity, price,
 * account, item and tax codes: the ones the web forms save, which a client has
 * to be able to send back as it read them or a full update would clear them.
 * Shared by invoices, credit memos, sales orders and sales receipts, so the
 * four can't drift. {@see SalesLineBuilder} stores them.
 */
final class SalesLineRules
{
    /**
     * The most a line's discount or markup (and an invoice's document
     * discount) can be: those columns are 4-byte integers.
     */
    public const int MAX_ADJUSTMENT_CENTS = 2147483647;

    /**
     * @param  bool  $withMarkup  invoices only: the line's markup
     * @param  bool  $withFund  sales receipts only: the line's fund
     * @return array<string, array<int, mixed>>
     */
    public static function optionalFields(Company $company, bool $withMarkup = false, bool $withFund = false): array
    {
        $inCompany = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $company->id);

        $rules = [
            'lines.*.service_date' => ['nullable', 'date'],
            // A discount on the line itself, taken off before tax. It is a
            // percentage; the amount is what it works out to, accepted beside
            // the percentage so a line can be sent back as it was read
            // (see validatePercentages()).
            'lines.*.line_discount_cents' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_ADJUSTMENT_CENTS],
            'lines.*.line_discount_pct' => ['nullable', 'numeric', 'between:0,100', 'decimal:0,4'],
            'lines.*.class_id' => ['nullable', 'integer', $inCompany('classifications')],
            'lines.*.location_id' => ['nullable', 'integer', $inCompany('locations')],
        ];

        if ($withMarkup) {
            $rules['lines.*.line_markup_cents'] = ['nullable', 'integer', 'min:0', 'max:'.self::MAX_ADJUSTMENT_CENTS];
            $rules['lines.*.line_markup_pct'] = ['nullable', 'numeric', 'between:0,999.9999', 'decimal:0,4'];
        }

        if ($withFund) {
            $rules['lines.*.fund_id'] = ['nullable', 'integer', $inCompany('funds')];
        }

        return $rules;
    }

    /**
     * A discount or a markup is entered as a percentage, here as on the web
     * forms. Its *_cents field is the amount that works out to: returned on
     * every read, and accepted beside the percentage (which is what is used)
     * so a document can be sent back exactly as it was read.
     *
     * An amount sent with no percentage is refused, not saved. The web forms
     * hold only the percentage, so they could neither show an amount-only
     * discount nor keep it: saving the document there would drop it and change
     * the total. A fixed amount off belongs on a Discount item line.
     *
     * @param  array<int, mixed>  $lines
     */
    public static function validatePercentages(Validator $validator, array $lines, bool $withMarkup = false): void
    {
        foreach ($lines as $index => $line) {
            if (! is_array($line)) {
                continue;
            }

            if (self::amountWithoutPercentage($line, 'line_discount')) {
                $validator->errors()->add(
                    "lines.{$index}.line_discount_cents",
                    'A line\'s discount is a percentage: send line_discount_pct. For a fixed amount off, add a Discount item line.',
                );
            }

            if ($withMarkup && self::amountWithoutPercentage($line, 'line_markup')) {
                $validator->errors()->add(
                    "lines.{$index}.line_markup_cents",
                    'A line\'s markup is a percentage: send line_markup_pct.',
                );
            }
        }
    }

    /**
     * Whether "{$field}_cents" is above zero while "{$field}_pct" is absent.
     *
     * @param  array<array-key, mixed>  $values
     */
    public static function amountWithoutPercentage(array $values, string $field): bool
    {
        $cents = $values["{$field}_cents"] ?? null;

        return is_numeric($cents) && (int) $cents > 0 && blank($values["{$field}_pct"] ?? null);
    }
}
