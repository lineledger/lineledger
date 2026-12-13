<?php

namespace App\Livewire\Concerns;

use App\Enums\DocumentLineType;
use App\Models\Item;
use App\Models\TaxCode;
use App\Services\Posting\TaxCalculator;
use App\Support\Money;
use App\Support\Sales\DocumentLineSequence;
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
        $ids = TaxCode::idsOnLines($this->lines);
        $codes = $ids === [] ? collect() : TaxCode::query()->whereIn('id', $ids)->get()->keyBy('id');

        $inputs = [];

        foreach ($this->lines as $i => $line) {
            $this->lines[$i]['line_type'] ??= DocumentLineType::Standard->value;
            $this->lines[$i]['tax_code_ids'] = array_values(array_filter([$line['tax_code_id'] ?? null, $line['secondary_tax_code_id'] ?? null]));

            $quantity = (string) ($line['quantity'] ?? '');

            $inputs[] = [
                'line_type' => $this->lines[$i]['line_type'],
                'quantity' => $quantity === '' ? '0' : $quantity,
                'unit_price_cents' => self::salesLineCents($line['unit_price'] ?? ''),
                'rate_pct' => ($line['rate_pct'] ?? '') === '' ? null : (string) $line['rate_pct'],
                'tax_code' => ($line['tax_code_id'] ?? null) ? $codes->get((int) $line['tax_code_id']) : null,
                'secondary_tax_code' => ($line['secondary_tax_code_id'] ?? null) ? $codes->get((int) $line['secondary_tax_code_id']) : null,
                'line_discount_pct' => $line['discount_pct'] ?? null,
                'line_markup_pct' => $line['markup_pct'] ?? null,
            ];
        }

        $computed = DocumentLineSequence::compute($inputs, app(TaxCalculator::class));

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
