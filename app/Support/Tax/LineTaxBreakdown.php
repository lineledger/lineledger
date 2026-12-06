<?php

namespace App\Support\Tax;

use App\Models\TaxCode;
use App\Support\DocumentNumbers;

/**
 * Builds the per-tax-code summary rows for a document — one row per distinct tax
 * code applied across its lines, summing each line's primary and secondary tax.
 *
 * GST and PST never combine into one rate: each is computed on the line subtotal
 * independently and remitted to its own agency, so they surface as separate rows
 * (e.g. "GST 5.00% … 5.00" and "PST 7.00% … 7.00") rather than a single "Tax".
 */
final class LineTaxBreakdown
{
    /**
     * Format a tax rate percentage for display. Whole and standard rates use two
     * decimal places (e.g. 5.00%), while rates carrying fractional hundredths
     * (such as Quebec QST at 9.975%) preserve up to four decimals without rounding.
     */
    public static function formatRate(float|int|string|null $rate): string
    {
        return TaxCode::formatRate($rate);
    }

    /**
     * A tax row's label with its rate: "PST 7.00%". Seeded names already carry
     * the rate ("GST (5%)", "TVQ (9,975 %)"), so it is added only when the name
     * doesn't show this rate. A name left showing an old rate still gets the
     * real one beside it, so a document never states the wrong rate on its own.
     */
    public static function labelWithRate(string $label, float|int|string|null $rate): string
    {
        preg_match_all('/(\d+(?:[.,]\d+)?)[\s\x{00A0}\x{202F}]*%/u', $label, $matches);

        foreach ($matches[1] as $shown) {
            if (abs((float) str_replace(',', '.', $shown) - (float) $rate) < 0.00001) {
                return $label;
            }
        }

        return trim($label.' '.DocumentNumbers::percent(self::formatRate($rate)));
    }

    /**
     * Group document lines by tax code, summing the primary and secondary tax on
     * each. Lines must expose `taxCode` and `secondaryTaxCode`/`secondary_tax_cents`,
     * plus the primary tax as `line_tax_cents` (invoice, bill, … lines) or
     * `tax_cents` (cheque and expense lines). Null codes and zero amounts are
     * skipped, so a single-tax line yields one row.
     *
     * @param  iterable<int, object{taxCode: ?TaxCode, line_tax_cents?: ?int, tax_cents?: ?int, secondaryTaxCode: ?TaxCode, secondary_tax_cents: int}>  $lines
     * @return array<int, array{label: string, rate: float, formatted_rate: string, tax_cents: int}>
     */
    public static function forLines(iterable $lines): array
    {
        $rows = [];

        foreach ($lines as $line) {
            foreach ([
                [$line->taxCode, (int) ($line->line_tax_cents ?? $line->tax_cents ?? 0)],
                [$line->secondaryTaxCode, (int) $line->secondary_tax_cents],
            ] as [$code, $cents]) {
                if (! $code || $cents === 0) {
                    continue;
                }

                $rows[$code->id] ??= [
                    'label' => $code->displayName(),
                    'rate' => $code->ratePercent(),
                    'formatted_rate' => $code->formattedRate(),
                    'tax_cents' => 0,
                ];
                $rows[$code->id]['tax_cents'] += $cents;
            }
        }

        return array_values($rows);
    }
}
