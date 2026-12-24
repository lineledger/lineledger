<?php

namespace App\Actions\Sales;

use App\Enums\DocumentLineType;
use App\Enums\SalesDocumentKind;
use App\Models\Item;
use App\Models\TaxCode;
use App\Services\Posting\TaxCalculator;
use App\Support\Accounting\KeptLineAmounts;
use App\Support\Sales\DocumentDiscount;
use App\Support\Sales\DocumentLineSequence;
use App\Support\Sales\InvoiceCreditLines;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Turns the line arrays a sales Action receives into the rows it stores, for
 * invoices, estimates, sales orders, sales receipts and credit memos alike.
 *
 * Each line's type comes from its item (never from the request): a Subtotal,
 * Discount or Payment item makes that kind of line, anything else a Standard one.
 * The lines are then worked out in order by DocumentLineSequence, so a subtotal
 * adds up what's above it and a percentage discount applies to the line above.
 *
 *  - Subtotal: no account and no tax codes.
 *  - Discount: the line's account, else the item's; a rate_pct sent with the line
 *    (or, when the key is absent, the item's default percentage) makes it a
 *    percentage discount, otherwise unit_price_cents (or the item's default amount)
 *    is the amount off.
 *  - Payment: always the item's deposit account; unit_price_cents is the amount
 *    received. Only an invoice accepts one.
 *
 * On the documents that post tax (invoices, sales receipts, credit memos) a line
 * can state its own tax, and the prices can already include tax:
 *
 *  - tax_override_cents / secondary_tax_override_cents is the tax for the line's
 *    first / second tax code, used and stored in place of the computed amount, so
 *    a repost or an edit of another line keeps it. One with no tax code beside it
 *    is refused, and so is one whose tax code has no tax agency: either way there
 *    is no payable account to post the tax to. (Computed tax on such a code is
 *    refused when the document posts.) A stated 0 with no tax code
 *    states nothing and is dropped (a connector that always sends the shop's
 *    per-line tax sends 0 for an untaxed line). Its sign must agree with the
 *    line's amount.
 *  - $pricesIncludeTax makes every price a gross one. The amounts stored are the
 *    same as ever: line_subtotal_cents is the net, the two tax columns the tax and
 *    line_total_cents the gross, so nothing that reads a saved line has to know.
 */
final class SalesLineBuilder
{
    public function __construct(protected TaxCalculator $taxCalculator) {}

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @param  list<string>  $passthrough  extra line keys the document stores as given (e.g. fund_id)
     * @param  bool  $pricesIncludeTax  the document's prices are gross; only a document that posts tax may set it
     * @param  ?KeptLineAmounts  $kept  what a document being saved again, or made from another one, keeps of its amounts
     * @param  ?DocumentDiscount  $discount  an invoice's discount on the whole document, which the lines' tax is worked out after
     * @param  array<string, true>  $chargedTaxes  taxes a credit memo gives back as charged, whatever is left of their line ({@see InvoiceCreditLines::chargedTaxes()})
     * @return list<array<string, mixed>>
     */
    public function build(array $lines, SalesDocumentKind $kind, bool $withMarkup = false, array $passthrough = [], bool $pricesIncludeTax = false, ?KeptLineAmounts $kept = null, ?DocumentDiscount $discount = null, array $chargedTaxes = []): array
    {
        $company = app('current_company');
        $lines = array_values($lines);
        $asCharged = $kind->recordsTaxAsCharged();
        $pricesIncludeTax = $pricesIncludeTax && $asCharged;

        $items = $this->items($lines, (int) $company->id);
        $taxCodes = $this->taxCodes($lines, (int) $company->id);

        $inputs = [];

        foreach ($lines as $index => $line) {
            $item = isset($line['item_id']) ? $items->get((int) $line['item_id']) : null;
            $type = DocumentLineType::forItem($item);

            if ($item !== null && ! $item->type->allowedOn($kind)) {
                throw ValidationException::withMessages([
                    "lines.{$index}.item_id" => __('A :type item can only be used on an invoice.', ['type' => $item->type->label()]),
                ]);
            }

            $input = [
                'line_type' => $type,
                'quantity' => (string) ($line['quantity'] ?? '1'),
                'unit_price_cents' => (int) ($line['unit_price_cents'] ?? 0),
                'tax_code' => $taxCodes->get((int) ($line['tax_code_id'] ?? 0)),
                'secondary_tax_code' => $taxCodes->get((int) ($line['secondary_tax_code_id'] ?? 0)),
                'line_discount_cents' => (int) ($line['line_discount_cents'] ?? 0),
                'line_discount_pct' => $line['line_discount_pct'] ?? null,
                'line_markup_cents' => $withMarkup ? (int) ($line['line_markup_cents'] ?? 0) : 0,
                'line_markup_pct' => $withMarkup ? ($line['line_markup_pct'] ?? null) : null,
                'account_id' => $line['account_id'] ?? null,
                'order_line_id' => $line['sales_order_line_id'] ?? null,
                'tax_override_cents' => $asCharged ? self::intOrNull($line['tax_override_cents'] ?? null) : null,
                'secondary_tax_override_cents' => $asCharged ? self::intOrNull($line['secondary_tax_override_cents'] ?? null) : null,
            ];

            switch ($type) {
                case DocumentLineType::Subtotal:
                    $input['account_id'] = null;
                    $input['tax_code'] = null;
                    $input['secondary_tax_code'] = null;
                    break;

                case DocumentLineType::Discount:
                    $input['account_id'] ??= $item?->income_account_id;
                    $pct = array_key_exists('rate_pct', $line)
                        ? $line['rate_pct']
                        : (($line['unit_price_cents'] ?? null) === null ? $item?->default_rate_pct : null);
                    $input['rate_pct'] = $pct === '' ? null : $pct;

                    if ($input['rate_pct'] !== null && ((float) $input['rate_pct'] < 0 || (float) $input['rate_pct'] > 100)) {
                        throw ValidationException::withMessages([
                            "lines.{$index}.rate_pct" => __('A discount percentage must be between 0 and 100.'),
                        ]);
                    }

                    if ($input['rate_pct'] === null && ($line['unit_price_cents'] ?? null) === null) {
                        $input['unit_price_cents'] = (int) $item?->default_price_cents;
                    }
                    break;

                case DocumentLineType::Payment:
                    $input['account_id'] = $item?->deposit_account_id;
                    $input['tax_code'] = null;
                    $input['secondary_tax_code'] = null;
                    break;

                default:
                    // An item line sent without an account or price (the API allows
                    // it) takes the item's, as picking the item on a form does.
                    $input['account_id'] ??= $item?->income_account_id;
                    if ($item !== null && ($line['unit_price_cents'] ?? null) === null) {
                        $input['unit_price_cents'] = (int) $item->default_price_cents;
                    }
            }

            if ($type !== DocumentLineType::Subtotal && empty($input['account_id'])) {
                throw ValidationException::withMessages([
                    "lines.{$index}.account_id" => $type === DocumentLineType::Payment
                        ? __('The payment item :name has no deposit account.', ['name' => $item?->name])
                        : __('Each line needs an account.'),
                ]);
            }

            // After the switch, which takes the tax codes off a Subtotal or
            // Payment line: a tax amount on either has no code to belong to.
            foreach (['tax_override_cents' => 'tax_code', 'secondary_tax_override_cents' => 'secondary_tax_code'] as $key => $code) {
                // No tax, on a line with no tax code: nothing was stated.
                if ($input[$key] === 0 && $input[$code] === null) {
                    $input[$key] = null;
                }

                if ($input[$key] === null) {
                    continue;
                }

                if ($input[$code] === null) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.{$key}" => __('A tax amount needs its tax code on the same line: without one there is no tax agency to post it to.'),
                    ]);
                }

                // The posters credit a line's tax to its tax code's agency and
                // refuse a code with none. A stated tax can be refused here,
                // before a draft is saved that could never post.
                if ($input[$key] !== 0 && $input[$code]->agency_id === null) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.{$key}" => __('Tax code :code has no tax agency, so a tax amount on it has nowhere to post. Give the tax code a tax agency first.', ['code' => $input[$code]->code]),
                    ]);
                }
            }

            $inputs[] = $input;
        }

        $computed = DocumentLineSequence::compute($inputs, $this->taxCalculator, $pricesIncludeTax, $kept, $discount);

        $rows = [];

        foreach ($lines as $index => $line) {
            $input = $inputs[$index];
            $result = $computed[$index];
            $type = $result['line_type'];
            $standard = $type === DocumentLineType::Standard;

            $this->assertStatedTaxFitsLine($index, $input, $result, $pricesIncludeTax, $chargedTaxes);

            $row = [
                'line_type' => $type,
                'rate_pct' => $result['rate_pct'],
                'description' => $line['description'] ?? null,
                'service_date' => ! empty($line['service_date'])
                    ? CarbonImmutable::parse($line['service_date'])->toDateString()
                    : null,
                'quantity' => $standard ? ($line['quantity'] ?? '1') : $result['quantity'],
                'unit_price_cents' => $result['unit_price_cents'],
                'line_discount_cents' => $result['discount_cents'],
                'line_discount_pct' => $standard ? ($line['line_discount_pct'] ?? null) : null,
                'account_id' => $input['account_id'],
                'item_id' => $line['item_id'] ?? null,
                'tax_code_id' => $input['tax_code']?->id,
                'secondary_tax_code_id' => $input['secondary_tax_code']?->id,
                'line_subtotal_cents' => $result['subtotal_cents'],
                'line_tax_cents' => $result['tax_cents'],
                'secondary_tax_cents' => $result['secondary_tax_cents'],
                'line_total_cents' => $result['total_cents'],
                'line_order' => $index,
                'class_id' => $line['class_id'] ?? null,
                'location_id' => $line['location_id'] ?? null,
            ];

            if ($withMarkup) {
                $row['line_markup_cents'] = $result['markup_cents'];
                $row['line_markup_pct'] = $standard ? ($line['line_markup_pct'] ?? null) : null;
            }

            // Only these documents have the columns.
            if ($asCharged) {
                $row['tax_override_cents'] = $input['tax_override_cents'];
                $row['secondary_tax_override_cents'] = $input['secondary_tax_override_cents'];
            }

            foreach ($passthrough as $key) {
                $row[$key] = $line[$key] ?? null;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The lines of a saved invoice, sales receipt or credit memo as build()
     * takes them, for a document made from another one: a credit memo that
     * gives back a sale. Built with the same prices_include_tax as the source
     * (and in its currency), the copy comes to the source's amounts to the
     * cent, because it carries everything those amounts depend on: quantity,
     * price, the line's discount (its percentage, or the amount when there is
     * none), each tax code and the tax stated for it, and a Discount line's
     * percentage. Give build() the source's KeptLineAmounts too, so a source
     * saved before 1.6.0 keeps the fraction of a cent it dropped.
     *
     * That holds for lines copied whole and in order. A stated tax and an
     * amount discount belong to the whole line, so a caller that copies part
     * of one (some of its quantity) must drop or share them out itself. A
     * Subtotal or percentage Discount works on the lines above it, so it only
     * matches when those are copied too. A Payment line is left out: it
     * belongs to its invoice alone. And a markup only copies to an invoice;
     * no other document has one.
     *
     * Hand the copy to the Save action, not to an API request's rules. A
     * Discount item line is stored with a negative price, which the credit
     * memo and sales order rules accept back; but a plain line with a negative
     * price (a coupon or gift card kept as its own line on an invoice or sales
     * receipt) is one they refuse, and SaveCreditMemo takes.
     *
     * @param  iterable<int, Model>  $lines  saved lines, in line order
     * @param  list<string>  $passthrough  extra columns to carry as they are (e.g. fund_id)
     * @return list<array<string, mixed>>
     */
    public function copyLines(iterable $lines, array $passthrough = []): array
    {
        $copies = [];

        foreach ($lines as $line) {
            if (DocumentLineType::fromLine($line->getAttribute('line_type')) === DocumentLineType::Payment) {
                continue;
            }

            $serviceDate = $line->getAttribute('service_date');
            $override = fn (string $key): ?int => $line->getAttribute($key) !== null ? (int) $line->getAttribute($key) : null;

            $copy = [
                'item_id' => $line->getAttribute('item_id'),
                'account_id' => $line->getAttribute('account_id'),
                'description' => $line->getAttribute('description'),
                'service_date' => $serviceDate instanceof CarbonInterface ? $serviceDate->toDateString() : $serviceDate,
                'quantity' => (string) $line->getAttribute('quantity'),
                'unit_price_cents' => (int) $line->getAttribute('unit_price_cents'),
                // Always sent, null included: a Discount line with no key
                // would take its item's default percentage instead.
                'rate_pct' => $line->getAttribute('rate_pct'),
                'line_discount_pct' => $line->getAttribute('line_discount_pct'),
                'line_discount_cents' => (int) $line->getAttribute('line_discount_cents'),
                'line_markup_pct' => $line->getAttribute('line_markup_pct'),
                'line_markup_cents' => (int) $line->getAttribute('line_markup_cents'),
                'tax_code_id' => $line->getAttribute('tax_code_id'),
                'secondary_tax_code_id' => $line->getAttribute('secondary_tax_code_id'),
                'tax_override_cents' => $override('tax_override_cents'),
                'secondary_tax_override_cents' => $override('secondary_tax_override_cents'),
                'class_id' => $line->getAttribute('class_id'),
                'location_id' => $line->getAttribute('location_id'),
            ];

            foreach ($passthrough as $key) {
                $copy[$key] = $line->getAttribute($key);
            }

            $copies[] = $copy;
        }

        return $copies;
    }

    /**
     * Whether a document being saved has prices that include tax: what the
     * request says, or, when it says nothing, what the document already has
     * (false for a new one). A client or form that predates the field leaves
     * it out, and must not flip a saved document and change every amount on it.
     *
     * @param  array<string, mixed>  $data
     */
    public function pricesIncludeTax(array $data, ?Model $existing): bool
    {
        return isset($data['prices_include_tax'])
            ? (bool) $data['prices_include_tax']
            : (bool) $existing?->getAttribute('prices_include_tax');
    }

    /**
     * A stated tax amount has to make sense for the line it is on: the sign of
     * the line's amount (a Discount line, a negative price or a credit memo's
     * re-charge is negative, and so is its tax), or zero. On a line that comes
     * to nothing it can only be zero. And where prices include tax, the two
     * taxes together can't be more than the gross amount they are taken out of,
     * or the net would change sign. The exception is a tax its invoice did charge on
     * what is left of the line ($chargedTaxes): a credit memo gives that back.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $result
     * @param  array<string, true>  $chargedTaxes
     */
    protected function assertStatedTaxFitsLine(int $index, array $input, array $result, bool $pricesIncludeTax, array $chargedTaxes): void
    {
        if ($input['tax_override_cents'] === null && $input['secondary_tax_override_cents'] === null) {
            return;
        }

        // What the tax is a tax on: the gross amount when prices include tax.
        $amount = (int) ($pricesIncludeTax ? $result['total_cents'] : $result['subtotal_cents']);

        if (isset($chargedTaxes[InvoiceCreditLines::taxKey($input['tax_code']?->id, $input['tax_override_cents'], $input['secondary_tax_code']?->id, $input['secondary_tax_override_cents'], $amount)])) {
            return;
        }

        foreach (['tax_override_cents', 'secondary_tax_override_cents'] as $key) {
            $stated = $input[$key];

            if ($stated !== null && $stated !== 0 && ($stated <=> 0) !== ($amount <=> 0)) {
                throw ValidationException::withMessages([
                    "lines.{$index}.{$key}" => match ($amount <=> 0) {
                        1 => __('This line\'s amount is positive, so its tax can\'t be negative.'),
                        -1 => __('This line\'s amount is negative, so its tax can\'t be positive.'),
                        default => __('This line comes to zero, so its tax must be zero too.'),
                    },
                ]);
            }
        }

        if ($pricesIncludeTax && $amount !== 0 && ((int) $result['subtotal_cents'] <=> 0) === -($amount <=> 0)) {
            throw ValidationException::withMessages([
                "lines.{$index}.".($input['tax_override_cents'] !== null ? 'tax_override_cents' : 'secondary_tax_override_cents') => __('The tax on this line is more than the line\'s amount, which already includes it.'),
            ]);
        }
    }

    /**
     * Each line's type, from its item, for documents that store their lines
     * without working them out (recurring documents, invoice templates): those
     * are worked out when the document they produce is saved. Refuses an item
     * the document can't hold. A null $kind means a purchase document (a bill,
     * purchase order, vendor credit or recurring bill), which takes no special item.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<DocumentLineType>
     */
    public function lineTypes(array $lines, ?SalesDocumentKind $kind): array
    {
        $purchase = $kind === null;
        $lines = array_values($lines);
        $items = $this->items($lines, (int) app('current_company')->id);
        $types = [];

        foreach ($lines as $index => $line) {
            $item = isset($line['item_id']) ? $items->get((int) $line['item_id']) : null;

            if ($item !== null && ($purchase ? ! $item->type->purchasable() : ! $item->type->allowedOn($kind))) {
                throw ValidationException::withMessages([
                    "lines.{$index}.item_id" => $purchase
                        ? __('A :type item can only be used on a sales form.', ['type' => $item->type->label()])
                        : __('A :type item can only be used on an invoice.', ['type' => $item->type->label()]),
                ]);
            }

            $types[] = DocumentLineType::forItem($item);
        }

        return $types;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return Collection<int, Item>
     */
    protected function items(array $lines, int $companyId): Collection
    {
        $ids = array_values(array_unique(array_filter(array_map(
            fn (array $line) => isset($line['item_id']) ? (int) $line['item_id'] : null,
            $lines,
        ))));

        if ($ids === []) {
            return collect();
        }

        return Item::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return Collection<int, TaxCode>
     */
    protected function taxCodes(array $lines, int $companyId): Collection
    {
        $ids = [];

        foreach ($lines as $line) {
            foreach (['tax_code_id', 'secondary_tax_code_id'] as $key) {
                if (isset($line[$key])) {
                    $ids[] = (int) $line[$key];
                }
            }
        }

        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return collect();
        }

        return TaxCode::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
    }

    private static function intOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }
}
