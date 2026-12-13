<?php

namespace App\Actions\Sales;

use App\Enums\DocumentLineType;
use App\Enums\SalesDocumentKind;
use App\Models\Item;
use App\Models\TaxCode;
use App\Services\Posting\TaxCalculator;
use App\Support\Sales\DocumentLineSequence;
use Carbon\CarbonImmutable;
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
 */
final class SalesLineBuilder
{
    public function __construct(protected TaxCalculator $taxCalculator) {}

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @param  list<string>  $passthrough  extra line keys the document stores as given (e.g. fund_id)
     * @return list<array<string, mixed>>
     */
    public function build(array $lines, SalesDocumentKind $kind, bool $withMarkup = false, array $passthrough = []): array
    {
        $company = app('current_company');
        $lines = array_values($lines);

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

            $inputs[] = $input;
        }

        $computed = DocumentLineSequence::compute($inputs, $this->taxCalculator);

        $rows = [];

        foreach ($lines as $index => $line) {
            $input = $inputs[$index];
            $result = $computed[$index];
            $type = $result['line_type'];
            $standard = $type === DocumentLineType::Standard;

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

            foreach ($passthrough as $key) {
                $row[$key] = $line[$key] ?? null;
            }

            $rows[] = $row;
        }

        return $rows;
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
}
