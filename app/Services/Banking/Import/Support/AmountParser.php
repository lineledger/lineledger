<?php

namespace App\Services\Banking\Import\Support;

/**
 * Parses the wild variety of money strings found in bank exports into integer
 * cents: "1,234.56", "1.234,56" (EU), "$1 234.56", "(45.00)" (parens = negative),
 * "45.00 CR" / "45.00DR" (suffix sign, with or without a space). Two-decimal
 * currencies only.
 *
 * Strict on purpose: text that isn't clearly one amount in the given number
 * format comes back null, so the caller reports the row instead of importing a
 * guess ("45,00" read the English way would be 4,500.00).
 */
final class AmountParser
{
    /** Money out of the account, or an overdrawn balance (OD). */
    private const DEBIT_MARKER = '/(?<![a-z])(?:dr|debit|o\/?d|d)(?![a-z])\.?/i';

    private const CREDIT_MARKER = '/(?<![a-z])(?:cr|credit|c)(?![a-z])\.?/i';

    /** "CAD", "US$" and the like: which currency, never part of the number. */
    private const CURRENCY = '/(?<![\p{L}])(?:[A-Z]{3}|US|CA|AU|NZ|HK|SG|[AC](?=\p{Sc})|R|[Kk]r|zł|Kč)(?![\p{L}])|\p{Sc}/u';

    /**
     * @return int|null integer cents, or null when the value is blank / unparseable
     */
    public static function toCents(?string $value, string $decimalSeparator = '.'): ?int
    {
        $text = self::withoutCurrency($value);

        $negative = preg_match(self::DEBIT_MARKER, $text) === 1;
        $text = (string) preg_replace([self::DEBIT_MARKER, self::CREDIT_MARKER], '', $text);

        // A space (or a Swiss apostrophe) between digits is a thousands separator
        // only in front of exactly three digits.
        $text = (string) preg_replace('/(?<=\d)[ \'](?=\d{3}(?!\d))/', '', $text);

        if (preg_match('/\d[ \']+\d/', $text) === 1) {
            return null;
        }

        $text = (string) preg_replace('/[\s"\'*=+]/', '', $text);

        if (preg_match('/^-?\(?-?([0-9.,]*\d[0-9.,]*)-?\)?-?$/', $text, $m) !== 1) {
            return null;
        }

        $cents = self::unsignedCents($m[1], $decimalSeparator);

        if ($cents === null) {
            return null;
        }

        // Parentheses or a minus sign on either side denote a negative amount.
        return $negative || strpbrk($text, '-(') !== false ? -$cents : $cents;
    }

    /**
     * Whether the value says itself which way the money went ("45.00CR"), whatever
     * the sign of the plain numbers around it means.
     */
    public static function isMarked(?string $value): bool
    {
        $text = self::withoutCurrency($value);

        return preg_match(self::DEBIT_MARKER, $text) === 1 || preg_match(self::CREDIT_MARKER, $text) === 1;
    }

    /**
     * Whether a cell holds no amount at all: empty, or the dash or "n/a" some
     * exports write in an unused debit or credit column.
     */
    public static function isBlank(?string $value): bool
    {
        return preg_match('/^(?:[\s\-]|\p{Sc})*$|^\s*n\/?a\s*$/iu', self::normalise($value)) === 1;
    }

    /**
     * The decimal separator the value itself gives away: the mark in front of its
     * one or two last digits, or the last of the two marks. Null when it has no
     * mark, or only one that could be either ("1.250").
     */
    public static function decimalSeparatorIn(?string $value): ?string
    {
        $number = trim((string) preg_replace('/[^0-9.,]/', '', self::normalise($value)), '.,');

        if (preg_match('/([.,])\d*$/', $number, $m) !== 1) {
            return null;
        }

        $last = $m[1];
        $other = $last === '.' ? ',' : '.';

        if (str_contains($number, $other)) {
            return $last;
        }

        // "1.234.567": a mark that repeats groups thousands.
        if (substr_count($number, $last) > 1) {
            return $other;
        }

        return self::couldBeEither($number) ? null : $last;
    }

    /**
     * Whether the value's only mark could group thousands or mark decimals:
     * "1.250" is 1,250 in one country and 1.25 in another.
     */
    public static function couldBeEither(?string $value): bool
    {
        $number = (string) preg_replace('/[^0-9.,]/', '', self::normalise($value));

        return preg_match('/^[1-9]\d{0,2}[.,]\d{3}$/', $number) === 1;
    }

    private static function unsignedCents(string $number, string $decimalSeparator): ?int
    {
        [$point, $group] = $decimalSeparator === ',' ? [',', '\.'] : ['\.', ','];

        // Digits, grouped in threes or not at all, then optional decimals.
        $pattern = '/^(\d*|\d{1,3}(?:'.$group.'\d{2,3})*'.$group.'\d{3})(?:'.$point.'(\d*))?$/';

        if (preg_match($pattern, $number, $m) !== 1) {
            return null;
        }

        $whole = (string) preg_replace('/\D/', '', $m[1]);

        // Longer than any amount: an account or reference number.
        if (strlen(ltrim($whole, '0')) > 13) {
            return null;
        }

        $decimals = str_pad($m[2] ?? '', 3, '0');

        return (int) $whole * 100 + (int) substr($decimals, 0, 2) + ((int) $decimals[2] >= 5 ? 1 : 0);
    }

    private static function withoutCurrency(?string $value): string
    {
        return (string) preg_replace(self::CURRENCY, '', self::normalise($value));
    }

    /**
     * One kind of space, minus sign and apostrophe, whatever the export typed.
     */
    private static function normalise(?string $value): string
    {
        return trim(strtr((string) $value, [
            "\u{00A0}" => ' ',
            "\u{202F}" => ' ',
            "\u{2009}" => ' ',
            "\u{2019}" => "'",
            "\u{2212}" => '-',
            "\u{2013}" => '-',
            "\u{2014}" => '-',
        ]));
    }
}
