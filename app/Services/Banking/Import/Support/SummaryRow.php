<?php

namespace App\Services\Banking\Import\Support;

/**
 * Recognises the balance and total rows statements mix in with transactions, in
 * English and French.
 */
final class SummaryRow
{
    /** What follows a balance's name when it still is one: "Opening balance on January 1", "($)". */
    private const TAIL = '(?=\s*(?:$|[:,($=\-–]|(?:as|on|at|for|from|du|au|le|en)\b))';

    private const OPENING = '(?:your\s+)?(?:opening|starting|beginning|previous|prior)\s+balance\b'
        .'|balance\s+(?:(?:brought|carried)\s+)?forward\b'
        .'|(?:votre\s+)?solde\s+(?:d.ouverture|de\s+d[ée](?:but|part)|initial|pr[ée]c[ée]dent|ant[ée]rieur|report[ée])(?!\p{L})'
        .'|ancien\s+solde\b|report\s+d[eu]\s+solde\b';

    private const CLOSING = '(?:your\s+)?(?:closing|ending)\s+balance\b'
        .'|(?:your\s+)?(?:new|final)\s+balance'.self::TAIL
        .'|(?:votre\s+)?solde\s+(?:de\s+(?:cl[ôo]ture|fermeture|fin)|final)(?!\p{L})'
        .'|nouveau\s+solde\b';

    private const OTHER = '(?:opening|closing|starting|beginning|ending|previous)\s+totals?\b'
        .'|(?:new|final)\s+totals?'.self::TAIL
        .'|(?:(?:statement|account|current)\s+)?balance$'
        .'|(?:\p{L}+[\s-]+)?(?:sub[\s-]?)?totals?\s*:?$'
        .'|(?:sub[\s-]?)?totals?\s+(?:of|for|in|out|debits?|credits?|deposits?|withdrawals?|payments?|purchases?|charges|fees|amounts?|balance|transactions?)\b'
        .'|solde\b|sous-total\b|total\s+(?:des|du|de)\b';

    public static function matches(?string $text): bool
    {
        return self::is(self::OPENING.'|'.self::CLOSING.'|'.self::OTHER, $text);
    }

    /**
     * Whether the text names the balance the rows after it start from.
     */
    public static function isOpeningBalance(?string $text): bool
    {
        return self::is(self::OPENING, $text);
    }

    /**
     * Whether the text names the balance the rows before it lead to. "New Balance"
     * is a shop as well, so something else after it makes it a payee.
     */
    public static function isClosingBalance(?string $text): bool
    {
        return self::is(self::CLOSING, $text);
    }

    /**
     * Whether the closing balance is named anywhere in a line.
     */
    public static function mentionsClosingBalance(string $line): bool
    {
        return preg_match('/(?<!\p{L})(?:'.self::CLOSING.')/iu', $line) === 1;
    }

    private static function is(string $pattern, ?string $text): bool
    {
        return preg_match('/^(?:'.$pattern.')/iu', trim((string) $text)) === 1;
    }
}
