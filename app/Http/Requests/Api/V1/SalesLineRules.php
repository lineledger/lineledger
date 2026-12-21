<?php

namespace App\Http\Requests\Api\V1;

use App\Actions\Sales\SalesLineBuilder;
use App\Enums\ItemType;
use App\Models\Company;
use App\Models\Item;
use App\Support\Currency;
use App\Support\Sales\DocumentDiscount;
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
     * The largest tax amount a line can state, either sign: the size of the
     * largest unit price.
     */
    public const int MAX_TAX_CENTS = 999999999999;

    /**
     * The most one line's quantity × unit price can come to: as much as a unit
     * price itself. Past it the line maths leaves the integers it is done in.
     */
    public const int MAX_LINE_CENTS = 999999999999;

    /** The most a document can come to in the home currency at its own exchange rate. */
    private const string MAX_HOME_CENTS = '999999999999999';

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
            // On its own it is a fixed amount off, where the document takes one.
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
     * Rules for the tax a line states for each of its tax codes, in place of
     * the amount worked out from the rate: for a sale another system has
     * already taxed. Only the documents that post tax take them (invoices,
     * sales receipts, credit memos). Either sign, because a Discount line's
     * tax is negative; {@see SalesLineBuilder} checks the sign against the
     * line and that the tax code is there.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function statedTaxFields(): array
    {
        $amount = ['nullable', 'integer', 'min:-'.self::MAX_TAX_CENTS, 'max:'.self::MAX_TAX_CENTS];

        return [
            'lines.*.tax_override_cents' => $amount,
            'lines.*.secondary_tax_override_cents' => $amount,
        ];
    }

    /**
     * The rule for a document's `prices_include_tax`. Null is the same as
     * leaving it out: false on a new document, unchanged on an existing one.
     *
     * @return array<int, string>
     */
    public static function pricesIncludeTax(): array
    {
        return ['nullable', 'boolean'];
    }

    /**
     * The rules for an invoice's `document_discount_cents`. Zero or more, except where
     * prices include tax: the part of a discount that isn't tax can be negative there
     * ({@see DocumentDiscount}), and has to be accepted back as it was read.
     *
     * @return array<int, string>
     */
    public static function documentDiscountCents(bool $pricesIncludeTax): array
    {
        return ['nullable', 'integer', 'min:'.($pricesIncludeTax ? -self::MAX_ADJUSTMENT_CENTS : 0), 'max:'.self::MAX_ADJUSTMENT_CENTS];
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
     * The invoice, sales receipt and credit memo forms do keep a line's
     * discount sent as an amount (an online shop's coupon is one, and no
     * percentage reproduces it to the cent), so those documents pass
     * $amountDiscounts and a line discount with no percentage is saved as a
     * fixed amount off. A markup with no percentage is still refused.
     *
     * @param  array<int, mixed>  $lines
     * @param  bool  $amountDiscounts  the document keeps a line discount sent as an amount
     */
    public static function validatePercentages(Validator $validator, array $lines, bool $withMarkup = false, bool $amountDiscounts = false): void
    {
        foreach ($lines as $index => $line) {
            if (! is_array($line)) {
                continue;
            }

            if (! $amountDiscounts && self::amountWithoutPercentage($line, 'line_discount')) {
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
     * Refuse figures that each pass their own field's limits but can't be
     * worked out or stored together, so they are a 422 naming the field
     * instead of an error part-way through saving:
     *
     *  - a quantity × unit price beyond MAX_LINE_CENTS (the multiplication no
     *    longer fits an integer);
     *  - a discount or markup percentage that comes to more than the 4-byte
     *    column it is stored in holds (MySQL refuses it; SQLite does not).
     *
     * @param  array<int, mixed>  $lines
     */
    public static function validateAmountsFit(Validator $validator, array $lines, bool $withMarkup = false): void
    {
        // A malformed line already has its own field error.
        if ($validator->errors()->hasAny(['lines', 'lines.*'])) {
            return;
        }

        $defaultPrices = self::itemDefaultPrices($lines);

        foreach ($lines as $index => $line) {
            if (! is_array($line)) {
                continue;
            }

            $price = $line['unit_price_cents'] ?? $defaultPrices[(int) ($line['item_id'] ?? 0)] ?? 0;
            $gross = abs((float) ($line['quantity'] ?? 1) * (float) $price);

            if ($gross > self::MAX_LINE_CENTS) {
                $validator->errors()->add(
                    "lines.{$index}.quantity",
                    'The quantity times the unit price comes to more than 9,999,999,999.99, the most one line can be.',
                );

                continue;
            }

            $markup = $withMarkup && filled($line['line_markup_pct'] ?? null) ? $gross * (float) $line['line_markup_pct'] / 100 : 0.0;

            if ($markup > self::MAX_ADJUSTMENT_CENTS) {
                $validator->errors()->add(
                    "lines.{$index}.line_markup_pct",
                    'This markup comes to more than 21,474,836.47, the most a line\'s markup can be.',
                );
            }

            $discount = filled($line['line_discount_pct'] ?? null) ? ($gross + $markup) * (float) $line['line_discount_pct'] / 100 : 0.0;

            if ($discount > self::MAX_ADJUSTMENT_CENTS) {
                $validator->errors()->add(
                    "lines.{$index}.line_discount_pct",
                    'This discount comes to more than 21,474,836.47, the most a line\'s discount can be. For a larger amount off, add a Discount item line.',
                );
            }
        }
    }

    /**
     * Invoices: the same limit for the discount on the whole document, whose
     * column is 4 bytes too.
     *
     * @param  array<int, mixed>  $lines
     */
    public static function validateDocumentDiscountFits(Validator $validator, mixed $percentage, array $lines): void
    {
        if (blank($percentage) || $validator->errors()->hasAny(['document_discount_pct', 'lines', 'lines.*'])) {
            return;
        }

        if (InvoiceLineRules::subtotalCents($lines, withMarkup: true) * (float) $percentage / 100 > self::MAX_ADJUSTMENT_CENTS) {
            $validator->errors()->add(
                'document_discount_pct',
                'This discount comes to more than 21,474,836.47, the most an invoice\'s discount can be. For a larger amount off, add a Discount item line.',
            );
        }
    }

    /**
     * A document's own exchange rate has to give it a home value: at least one
     * cent, and no more than the ledger holds. A rate such as 0.00000001 passes
     * the field's own rule and then posts an entry of nothing.
     *
     * @param  array<int, mixed>  $lines
     */
    public static function validateExchangeRateGivesHomeValue(Validator $validator, mixed $rate, array $lines, bool $withMarkup = false): void
    {
        $rate = Currency::normalizeRate($rate);

        if ($rate === null || $validator->errors()->hasAny(['fx_rate', 'lines', 'lines.*'])) {
            return;
        }

        $subtotal = InvoiceLineRules::subtotalCents($lines, $withMarkup);

        if ($subtotal <= 0) {
            return;
        }

        $home = bcmul((string) $subtotal, $rate, 8);

        if (bccomp($home, '0.5', 8) === -1) {
            $validator->errors()->add('fx_rate', 'At this exchange rate the document comes to less than 0.01 in the home currency.');
        } elseif (bccomp($home, self::MAX_HOME_CENTS, 8) === 1) {
            $validator->errors()->add('fx_rate', 'At this exchange rate the document comes to more than 9,999,999,999,999.99 in the home currency.');
        }
    }

    /**
     * Credit memos and sales orders: a unit price is 0 or more, except on a
     * Discount item line. That line's amount off is returned as a negative
     * unit price, so it has to be accepted that way for the document to be
     * sent back as it was read (its sign is ignored: a Discount always comes
     * off). Anywhere else a negative price gets the message `min:0` gave.
     *
     * @param  array<int, mixed>  $lines
     */
    public static function validatePricesNotNegative(Validator $validator, array $lines): void
    {
        $negative = array_filter($lines, fn (mixed $line): bool => is_array($line)
            && is_numeric($line['unit_price_cents'] ?? null)
            && (float) $line['unit_price_cents'] < 0);

        if ($negative === []) {
            return;
        }

        $itemIds = array_values(array_filter(array_map(
            fn (array $line): ?int => is_numeric($line['item_id'] ?? null) ? (int) $line['item_id'] : null,
            $negative,
        )));

        // CompanyScope keeps the lookup to the key's organization.
        $discountItemIds = $itemIds === []
            ? []
            : Item::query()->whereIn('id', $itemIds)->where('type', ItemType::Discount->value)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        foreach ($negative as $index => $line) {
            if (in_array((int) ($line['item_id'] ?? 0), $discountItemIds, true)) {
                continue;
            }

            // Laravel's own message for min:0 (trans(), as it is not one of ours to translate).
            $validator->errors()->add("lines.{$index}.unit_price_cents", trans('validation.min.numeric', [
                'attribute' => str_replace('_', ' ', "lines.{$index}.unit_price_cents"),
                'min' => 0,
            ]));
        }
    }

    /**
     * The default price of each item a line names without a price of its own
     * (SalesLineBuilder fills it in), keyed by item id.
     *
     * @param  array<int, mixed>  $lines
     * @return array<int, int>
     */
    private static function itemDefaultPrices(array $lines): array
    {
        $ids = [];

        foreach ($lines as $line) {
            if (is_array($line) && ! isset($line['unit_price_cents']) && is_numeric($line['item_id'] ?? null)) {
                $ids[] = (int) $line['item_id'];
            }
        }

        if ($ids === []) {
            return [];
        }

        // CompanyScope keeps the lookup to the key's organization.
        return Item::query()->whereIn('id', array_unique($ids))->pluck('default_price_cents', 'id')
            ->map(fn ($cents): int => (int) $cents)->all();
    }

    /**
     * Whether "{$field}_cents" is an amount while "{$field}_pct" is absent.
     *
     * @param  array<array-key, mixed>  $values
     */
    public static function amountWithoutPercentage(array $values, string $field): bool
    {
        $cents = $values["{$field}_cents"] ?? null;

        return is_numeric($cents) && (int) $cents !== 0 && blank($values["{$field}_pct"] ?? null);
    }
}
