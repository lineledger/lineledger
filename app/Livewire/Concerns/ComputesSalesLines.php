<?php

namespace App\Livewire\Concerns;

use App\Enums\DocumentLineType;
use App\Http\Requests\Api\V1\SalesLineRules;
use App\Livewire\LineAmountCheck;
use App\Models\Item;
use App\Models\TaxCode;
use App\Rules\LineAmountFits;
use App\Services\Posting\TaxCalculator;
use App\Support\Accounting\KeptLineAmounts;
use App\Support\Money;
use App\Support\Sales\DocumentDiscount;
use App\Support\Sales\DocumentLineSequence;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Line maths for the sales forms (invoice, estimate, sales order, sales receipt,
 * credit memo, recurring, invoice template), including QuickBooks Desktop's
 * Subtotal, Discount and Payment lines.
 *
 * Every change re-works the whole line list through DocumentLineSequence, the
 * same code the Actions save with, because a Subtotal or a percentage Discount
 * depends on the lines above it.
 *
 * Each form line carries, besides its usual keys:
 *   line_type  'standard' | 'subtotal' | 'discount' | 'payment' (display only: the
 *              Action re-derives it from the item when saving)
 *   rate       a Discount's rate as typed: "10%" or an amount such as "25.00"
 *   rate_pct   the percentage parsed from rate ('' for a fixed amount)
 *   amount     the line's Amount column in cents, with tax like a standard line's
 *              total (a Subtotal's sum, a Discount's negative amount, a Payment's
 *              negative amount received)
 *
 * The invoice, sales receipt and credit memo forms (the documents that post tax)
 * also have an "Amounts include tax" checkbox, a public bool $prices_include_tax,
 * and their lines carry what the form has no input for, so that saving a document
 * made over the API keeps it (see statedLineDefaults()):
 *   discount_cents          a discount held as an amount, not a percentage
 *   tax_override            the tax stated for the first tax code, in cents, or null
 *   secondary_tax_override  the same for the second tax code
 *   tax_basis               what the stated tax was a tax on (statedTaxBasis())
 *
 * A stated tax lasts while the line it came with is untouched. Once the line's
 * quantity, price, discount, markup, tax codes or amount differ from tax_basis,
 * the tax is worked out again from the rate. Ticking or clearing the checkbox
 * is not such a change: the tax the shop charged is the same tax whichever way
 * the prices are meant, so it stays, and only what is left as net moves.
 *
 * @property array<int, array<string, mixed>> $lines
 */
trait ComputesSalesLines
{
    /**
     * Re-work every line. Kept under the name the forms already call after any
     * change to one line.
     */
    protected function recalcLine(int $i): void
    {
        $this->recalcSalesLines();
    }

    protected function recalcSalesLines(): void
    {
        foreach ($this->lines as $i => $line) {
            $this->lines[$i]['line_type'] ??= DocumentLineType::Standard->value;
            $this->lines[$i]['tax_code_ids'] = array_values(array_filter([$line['tax_code_id'] ?? null, $line['secondary_tax_code_id'] ?? null]));

            // A percentage typed over an amount discount replaces it.
            if (($line['discount_pct'] ?? '') !== '' && (int) ($line['discount_cents'] ?? 0) !== 0) {
                $this->lines[$i]['discount_cents'] = 0;
            }

            [$quantity, $cents] = self::salesLineFactors($line);
            LineAmountCheck::fits($this, $i, $quantity, $cents);
        }

        $inputs = $this->salesLineInputs($this->lines);
        $computed = DocumentLineSequence::compute($inputs, app(TaxCalculator::class), $this->salesPricesIncludeTax(), KeptLineAmounts::of($this->amountsComeFrom()), $this->documentDiscount());

        // A stated tax that no longer stands is dropped from the line for good.
        foreach (array_keys($this->lines) as $position => $i) {
            if (self::lineStatesTax($this->lines[$i]) && $inputs[$position]['tax_override_cents'] === null && $inputs[$position]['secondary_tax_override_cents'] === null) {
                $this->lines[$i]['tax_override'] = null;
                $this->lines[$i]['secondary_tax_override'] = null;
                $this->lines[$i]['tax_basis'] = '';
            }
        }

        // The form's Amount column shows each line with its tax, so a Subtotal here
        // adds up those taxed amounts and a Discount shows its own net of tax. (A
        // percentage still applies to the pre-tax amount, as it is saved.)
        $sinceSubtotal = 0;

        foreach (array_keys($this->lines) as $position => $i) {
            $result = $computed[$position];

            $this->lines[$i]['subtotal'] = $result['subtotal_cents'];
            $this->lines[$i]['tax'] = $result['tax_cents'];
            $this->lines[$i]['secondary_tax'] = $result['secondary_tax_cents'];
            $this->lines[$i]['total'] = $result['total_cents'];

            $this->lines[$i]['amount'] = match ($result['line_type']) {
                DocumentLineType::Subtotal => $sinceSubtotal,
                DocumentLineType::Payment => $result['amount_cents'],
                default => $result['total_cents'],
            };

            if ($result['line_type'] === DocumentLineType::Subtotal) {
                $sinceSubtotal = 0;
            } elseif ($result['line_type']->postsIncome()) {
                $sinceSubtotal += $result['total_cents'];
            }
        }
    }

    /**
     * The form's lines as DocumentLineSequence takes them: each with its amount
     * discount (only without a percentage, which wins) and whatever stated tax
     * still stands. Reads the lines it is given and changes nothing, so a form
     * also calls it on its validated lines when it saves.
     *
     * A stated tax stands while tax_basis still describes the line. The amount
     * it is a tax on comes from working the lines out without any stated tax
     * (a stated tax never changes that amount), which is what lets a percentage
     * Discount lose its tax when the line above it changes.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    protected function salesLineInputs(array $lines): array
    {
        $lines = array_values($lines);
        $ids = TaxCode::idsOnLines($lines);
        $codes = $ids === [] ? collect() : TaxCode::query()->whereIn('id', $ids)->get()->keyBy('id');
        $includeTax = $this->salesPricesIncludeTax();

        $inputs = [];
        $stated = [];

        foreach ($lines as $position => $line) {
            $type = DocumentLineType::fromLine($line['line_type'] ?? null);
            [$quantity, $cents] = self::salesLineFactors($line);

            // Too large to work out: the line comes to nothing, and says why.
            if (LineAmountFits::problem($quantity, $cents) !== null) {
                [$quantity, $cents] = ['0', 0];
            }

            $inputs[] = [
                'line_type' => $type->value,
                'quantity' => $quantity,
                'unit_price_cents' => $cents,
                'rate_pct' => ($line['rate_pct'] ?? '') === '' ? null : (string) $line['rate_pct'],
                'tax_code' => ($line['tax_code_id'] ?? null) ? $codes->get((int) $line['tax_code_id']) : null,
                'secondary_tax_code' => ($line['secondary_tax_code_id'] ?? null) ? $codes->get((int) $line['secondary_tax_code_id']) : null,
                'line_discount_pct' => $line['discount_pct'] ?? null,
                'line_discount_cents' => $type === DocumentLineType::Standard && ($line['discount_pct'] ?? '') === '' ? max(0, (int) ($line['discount_cents'] ?? 0)) : 0,
                'line_markup_pct' => $line['markup_pct'] ?? null,
                'order_line_id' => $line['sales_order_line_id'] ?? null,
                'tax_override_cents' => null,
                'secondary_tax_override_cents' => null,
            ];

            if (self::lineStatesTax($line)) {
                $stated[] = $position;
            }
        }

        if ($stated === []) {
            return $inputs;
        }

        $plain = DocumentLineSequence::compute($inputs, app(TaxCalculator::class), $includeTax, KeptLineAmounts::of($this->amountsComeFrom()));

        foreach ($stated as $position) {
            $line = $lines[$position];
            $basis = (string) ($line['tax_basis'] ?? '');

            if ($basis === '' || $basis !== $this->statedTaxBasis($line, (int) $plain[$position][$includeTax ? 'total_cents' : 'subtotal_cents'])) {
                continue;
            }

            if ($inputs[$position]['tax_code'] !== null) {
                $inputs[$position]['tax_override_cents'] = self::statedCents($line['tax_override'] ?? null);
            }

            if ($inputs[$position]['secondary_tax_code'] !== null) {
                $inputs[$position]['secondary_tax_override_cents'] = self::statedCents($line['secondary_tax_override'] ?? null);
            }
        }

        return $inputs;
    }

    /**
     * The saved document whose line amounts the form keeps where nothing about
     * them changed, as its Save action does ({@see KeptLineAmounts}): the one
     * being edited, or the one a new document is made from.
     */
    protected function amountsComeFrom(): ?Model
    {
        return null;
    }

    /**
     * The discount on the whole document, which the lines' tax is worked out
     * after. Only an invoice has one.
     */
    protected function documentDiscount(): ?DocumentDiscount
    {
        return null;
    }

    /**
     * Whether the form's prices include tax. Only the forms of documents that
     * post tax have the checkbox; the others always add tax on top.
     */
    protected function salesPricesIncludeTax(): bool
    {
        return property_exists($this, 'prices_include_tax') && (bool) $this->prices_include_tax;
    }

    /**
     * The keys a form adds to a fresh line for an amount discount and stated tax.
     *
     * @return array{discount_cents: int, tax_override: null, secondary_tax_override: null, tax_basis: string}
     */
    protected function statedLineDefaults(): array
    {
        return ['discount_cents' => 0, 'tax_override' => null, 'secondary_tax_override' => null, 'tax_basis' => ''];
    }

    /**
     * Those keys for a saved line, when a form loads a document: a discount
     * saved without a percentage is an amount, and a stated tax comes with the
     * line. Call stampStatedTaxBasis() once the lines are on the form.
     *
     * @return array{discount_cents: int, tax_override: ?int, secondary_tax_override: ?int, tax_basis: string}
     */
    protected function statedLineState(object $line): array
    {
        $type = DocumentLineType::fromLine($line->line_type ?? null);

        return [
            'discount_cents' => $type === DocumentLineType::Standard && ($line->line_discount_pct ?? null) === null ? (int) ($line->line_discount_cents ?? 0) : 0,
            'tax_override' => ($line->tax_override_cents ?? null) !== null ? (int) $line->tax_override_cents : null,
            'secondary_tax_override' => ($line->secondary_tax_override_cents ?? null) !== null ? (int) $line->secondary_tax_override_cents : null,
            'tax_basis' => '',
        ];
    }

    /**
     * Record, on each loaded line that came with a stated tax, what that tax
     * is a tax on, so a later change to the line can be told from none. The
     * lines must already hold their saved subtotal and total.
     */
    protected function stampStatedTaxBasis(): void
    {
        $includeTax = $this->salesPricesIncludeTax();

        foreach ($this->lines as $i => $line) {
            $this->lines[$i]['tax_basis'] = self::lineStatesTax($line)
                ? $this->statedTaxBasis($line, (int) ($line[$includeTax ? 'total' : 'subtotal'] ?? 0))
                : '';
        }
    }

    /**
     * Everything a line's stated tax depends on, as one comparable string: its
     * type, quantity, price, discount, markup and tax codes, and the amount
     * the tax is a tax on (the line's amount after markup and discount: its
     * pre-tax amount, or its gross amount where prices include tax). That
     * amount is the same number either way, so whether prices include tax is
     * deliberately not part of it. Values are normalised, so "1" and "1.0" are
     * the same quantity.
     *
     * @param  array<string, mixed>  $line
     */
    protected function statedTaxBasis(array $line, int $amountCents): string
    {
        $number = fn (mixed $value): string => is_numeric($value) ? number_format(((float) $value) * 10000, 0, '', '') : '';

        return implode('|', [
            DocumentLineType::fromLine($line['line_type'] ?? null)->value,
            $number($line['quantity'] ?? ''),
            (string) self::salesLineCents($line['unit_price'] ?? ''),
            $number($line['rate_pct'] ?? ''),
            $number($line['discount_pct'] ?? ''),
            (string) (int) ($line['discount_cents'] ?? 0),
            $number($line['markup_pct'] ?? ''),
            (string) (int) ($line['tax_code_id'] ?? 0),
            (string) (int) ($line['secondary_tax_code_id'] ?? 0),
            (string) $amountCents,
        ]);
    }

    /**
     * What each line carries without an input, in the Action's terms and in
     * line order, for the form's save.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array{line_discount_cents: int, tax_override_cents: ?int, secondary_tax_override_cents: ?int}>
     */
    protected function statedLineFields(array $lines): array
    {
        return array_map(fn (array $input): array => [
            'line_discount_cents' => (int) $input['line_discount_cents'],
            'tax_override_cents' => $input['tax_override_cents'],
            'secondary_tax_override_cents' => $input['secondary_tax_override_cents'],
        ], $this->salesLineInputs($lines));
    }

    /**
     * Validation rules for the carried keys, so they reach the form's save.
     *
     * @return array<string, array<int, string>>
     */
    protected function statedLineRules(): array
    {
        // The limits the API puts on the same amounts.
        $tax = ['nullable', 'integer', 'min:-'.SalesLineRules::MAX_TAX_CENTS, 'max:'.SalesLineRules::MAX_TAX_CENTS];

        return [
            'lines.*.discount_cents' => ['nullable', 'integer', 'min:0', 'max:'.SalesLineRules::MAX_ADJUSTMENT_CENTS],
            'lines.*.tax_override' => $tax,
            'lines.*.secondary_tax_override' => $tax,
            'lines.*.tax_basis' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private static function lineStatesTax(array $line): bool
    {
        return self::statedCents($line['tax_override'] ?? null) !== null
            || self::statedCents($line['secondary_tax_override'] ?? null) !== null;
    }

    /**
     * A carried tax amount in cents; null when there is none (the key is
     * client-writable, so anything that is not a whole number counts as none).
     */
    private static function statedCents(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) ? (int) $value : null;
    }

    /**
     * Fill each loaded line's Amount from its saved figures, without re-working
     * them (a saved document keeps the tax it was saved with until it's edited).
     */
    protected function fillSalesLineAmounts(): void
    {
        $sinceSubtotal = 0;

        foreach ($this->lines as $i => $line) {
            $type = DocumentLineType::fromLine($line['line_type'] ?? null);
            $total = (int) ($line['total'] ?? 0);

            $this->lines[$i]['amount'] = match ($type) {
                DocumentLineType::Subtotal => $sinceSubtotal,
                DocumentLineType::Payment => -abs(self::salesLineCents($line['unit_price'] ?? '')),
                default => $total,
            };

            if ($type === DocumentLineType::Subtotal) {
                $sinceSubtotal = 0;
            } elseif ($type->postsIncome()) {
                $sinceSubtotal += $total;
            }
        }
    }

    /**
     * Prefill a line from a Subtotal, Discount or Payment item. Returns false for
     * any other item (the form's own prefill runs then), after turning a line that
     * was special back into a standard one.
     */
    protected function applySpecialSalesItem(int $i, ?Item $item): bool
    {
        $type = DocumentLineType::forItem($item);

        if ($type === DocumentLineType::Standard || $item === null) {
            if (($this->lines[$i]['line_type'] ?? 'standard') !== DocumentLineType::Standard->value) {
                $this->lines[$i]['line_type'] = DocumentLineType::Standard->value;
                $this->lines[$i]['rate'] = '';
                $this->lines[$i]['rate_pct'] = '';
                $this->lines[$i]['quantity'] = '1';
                $this->lines[$i]['description'] = '';
            }

            return false;
        }

        $this->lines[$i]['line_type'] = $type->value;
        $this->lines[$i]['description'] = $item->description ?? $item->name;
        $this->lines[$i]['quantity'] = '1';
        $this->lines[$i]['discount_pct'] = '';
        if (array_key_exists('markup_pct', $this->lines[$i])) {
            $this->lines[$i]['markup_pct'] = '';
        }
        $this->lines[$i]['tax_code_id'] = null;
        $this->lines[$i]['secondary_tax_code_id'] = null;
        $this->lines[$i]['rate'] = '';
        $this->lines[$i]['rate_pct'] = '';

        switch ($type) {
            case DocumentLineType::Subtotal:
                $this->lines[$i]['account_id'] = null;
                $this->lines[$i]['unit_price'] = '0.00';
                break;

            case DocumentLineType::Discount:
                $this->lines[$i]['account_id'] = $item->income_account_id;
                [$this->lines[$i]['tax_code_id'], $this->lines[$i]['secondary_tax_code_id']] = TaxCode::defaultsForSales($item->default_tax_code_id, $item->default_secondary_tax_code_id);

                if ($item->default_rate_pct !== null) {
                    $pct = self::trimDecimal((string) $item->default_rate_pct);
                    $this->lines[$i]['rate'] = $pct.'%';
                    $this->lines[$i]['rate_pct'] = $pct;
                    $this->lines[$i]['unit_price'] = '0.00';
                } else {
                    $amount = Money::fromCents((int) $item->default_price_cents)->toDecimalString();
                    $this->lines[$i]['rate'] = $amount;
                    $this->lines[$i]['unit_price'] = $amount;
                }
                break;

            case DocumentLineType::Payment:
                $this->lines[$i]['account_id'] = $item->deposit_account_id;
                $this->lines[$i]['unit_price'] = Money::fromCents((int) $item->default_price_cents)->toDecimalString();
                break;

            default:
        }

        $this->recalcSalesLines();

        return true;
    }

    /**
     * A Discount's Rate cell was edited: "10%" is a percentage of the line above,
     * anything else an amount off.
     */
    protected function applyDiscountRate(int $i): void
    {
        $raw = trim((string) ($this->lines[$i]['rate'] ?? ''));

        if (str_ends_with($raw, '%')) {
            $pct = trim(mb_substr($raw, 0, -1));
            $this->lines[$i]['rate_pct'] = is_numeric($pct) ? self::trimDecimal((string) max(0, min(100, (float) $pct))) : '';
            $this->lines[$i]['unit_price'] = '0.00';
        } else {
            $this->lines[$i]['rate_pct'] = '';
            $this->lines[$i]['unit_price'] = Money::fromCents(abs(self::salesLineCents($raw)))->toDecimalString();
        }

        $this->recalcSalesLines();
    }

    /**
     * Route an edit to a line's special fields. Returns true when handled.
     */
    protected function handleSalesLineUpdate(string $key): bool
    {
        if (str_ends_with($key, '.rate')) {
            $this->applyDiscountRate((int) explode('.', $key)[0]);

            return true;
        }

        return false;
    }

    /**
     * The keys a form adds to a fresh line for the special line types.
     *
     * @return array{line_type: string, rate: string, rate_pct: string, amount: int}
     */
    protected function specialLineDefaults(): array
    {
        return ['line_type' => DocumentLineType::Standard->value, 'rate' => '', 'rate_pct' => '', 'amount' => 0];
    }

    /**
     * The special-line keys for a saved line, when a form loads a document.
     *
     * @return array{line_type: string, rate: string, rate_pct: string, amount: int}
     */
    protected function specialLineState(object $line): array
    {
        $type = DocumentLineType::fromLine($line->line_type ?? null);
        $pct = ($line->rate_pct ?? null) !== null ? self::trimDecimal((string) $line->rate_pct) : '';

        $rate = '';
        if ($type === DocumentLineType::Discount) {
            $rate = $pct !== '' ? $pct.'%' : Money::fromCents(abs((int) $line->unit_price_cents))->toDecimalString();
        }

        return [
            'line_type' => $type->value,
            'rate' => $rate,
            'rate_pct' => $pct,
            'amount' => 0,
        ];
    }

    /**
     * The unit price a form stores for a line: a Discount saves its fixed amount
     * positive (the Action makes it negative) and a percentage saves none.
     *
     * @param  array<string, mixed>  $line
     * @return array{unit_price_cents: int, rate_pct: ?string}
     */
    protected function salesLinePriceFields(array $line): array
    {
        $type = DocumentLineType::fromLine($line['line_type'] ?? null);
        $cents = self::salesLineCents($line['unit_price'] ?? '');

        if ($type === DocumentLineType::Discount) {
            $pct = ($line['rate_pct'] ?? '') === '' ? null : (string) $line['rate_pct'];

            return ['unit_price_cents' => $pct === null ? abs($cents) : 0, 'rate_pct' => $pct];
        }

        return ['unit_price_cents' => $cents, 'rate_pct' => null];
    }

    /**
     * The total of the Payment lines on the form, positive.
     */
    protected function paymentLinesTotal(): int
    {
        $total = 0;

        foreach ($this->lines as $line) {
            if (($line['line_type'] ?? '') === DocumentLineType::Payment->value) {
                $total += abs(self::salesLineCents($line['unit_price'] ?? ''));
            }
        }

        return $total;
    }

    /**
     * The two numbers a line's amount is worked out from: its quantity (1 for a
     * Discount or a Payment, which have none) and its price in cents.
     *
     * @param  array<string, mixed>  $line
     * @return array{0: string, 1: int}
     */
    private static function salesLineFactors(array $line): array
    {
        $quantity = DocumentLineType::fromLine($line['line_type'] ?? null) === DocumentLineType::Standard ? (string) ($line['quantity'] ?? '') : '1';

        return [$quantity === '' ? '0' : $quantity, self::salesLineCents($line['unit_price'] ?? '')];
    }

    private static function salesLineCents(mixed $value): int
    {
        $value = trim((string) $value);

        if ($value === '') {
            return 0;
        }

        try {
            return Money::fromString($value)->cents;
        } catch (Throwable) {
            return 0;
        }
    }

    private static function trimDecimal(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
