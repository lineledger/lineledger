<?php

namespace App\Support\Sales;

use App\Enums\DocumentLineType;
use Closure;

/**
 * How a saved sales line shows its quantity and rate on a printed document or a
 * show page, so Subtotal, Discount and Payment lines read the way QuickBooks
 * prints them: a Subtotal and a Payment have no quantity or rate, a percentage
 * Discount shows its percentage, a fixed one its (negative) amount.
 */
final class LineDisplay
{
    public static function isSpecial(object $line): bool
    {
        return DocumentLineType::fromLine($line->line_type ?? null)->isSpecial();
    }

    public static function isSubtotal(object $line): bool
    {
        return DocumentLineType::fromLine($line->line_type ?? null) === DocumentLineType::Subtotal;
    }

    /**
     * The quantity to print, or '' for a special line.
     *
     * @param  Closure(mixed): string  $format
     */
    public static function quantity(object $line, Closure $format): string
    {
        return self::isSpecial($line) ? '' : $format($line->quantity);
    }

    /**
     * The rate to print: the unit price, a Discount's "10%" or amount, or ''.
     *
     * @param  Closure(int): string  $format  formats cents
     */
    public static function rate(object $line, Closure $format): string
    {
        return match (DocumentLineType::fromLine($line->line_type ?? null)) {
            DocumentLineType::Standard => $format((int) $line->unit_price_cents),
            DocumentLineType::Discount => $line->rate_pct !== null
                ? self::percent((string) $line->rate_pct)
                : $format((int) $line->unit_price_cents),
            default => '',
        };
    }

    public static function percent(string $pct): string
    {
        $trimmed = str_contains($pct, '.') ? rtrim(rtrim($pct, '0'), '.') : $pct;

        return '-'.$trimmed.'%';
    }
}
