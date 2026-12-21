<?php

namespace App\Services\Banking\Import\Support;

use Illuminate\Support\Str;

/**
 * Reads the words some banks print in a column of their own instead of a minus
 * sign: "Debit", "CR", "DBIT", "Crédit".
 */
final class MoneyDirection
{
    public const IN = 1;

    public const OUT = -1;

    private const WORDS = [
        self::OUT => ['debit', 'dr', 'db', 'dbit', 'd', 'withdrawal', 'money out', 'retrait'],
        self::IN => ['credit', 'cr', 'crdt', 'c', 'deposit', 'money in', 'depot'],
    ];

    /** Headings of such a column: "Debit/Credit", "Transaction Type", "Credit Debit Indicator". */
    private const HEADING = '/\b(?:debit|credit|dr|cr|d c|c d|type|indicator|sens)\b/';

    /**
     * Which way the money went, or null when the text doesn't say.
     */
    public static function of(?string $text): ?int
    {
        $word = self::normalise($text);

        foreach (self::WORDS as $direction => $words) {
            if (in_array($word, $words, true)) {
                return $direction;
            }
        }

        return null;
    }

    /**
     * Whether a column with this heading is one that says debit or credit.
     */
    public static function isHeading(string $heading): bool
    {
        return preg_match(self::HEADING, self::normalise($heading)) === 1;
    }

    /**
     * Whether the text is a single letter, which could stand for anything.
     */
    public static function isLetter(?string $text): bool
    {
        return strlen(self::normalise($text)) === 1;
    }

    private static function normalise(?string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii((string) $text))));
    }
}
