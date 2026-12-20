<?php

namespace App\Services\Banking\Import\Support;

/**
 * Recognises the balance and total rows statements mix in with transactions.
 */
final class SummaryRow
{
    private const PATTERN = '/^(?:opening|closing|starting|beginning|ending|previous|new|final)\s+(?:balance|totals?)\b'
        .'|^balance(?:\s+(?:brought|carried))?\s+forward\b'
        .'|^(?:(?:statement|account|current)\s+)?balance$'
        .'|^(?:\p{L}+[\s-]+)?(?:sub[\s-]?)?totals?\s*:?$'
        .'|^(?:sub[\s-]?)?totals?\s+(?:of|for|in|out|debits?|credits?|deposits?|withdrawals?|payments?|purchases?|charges|fees|amounts?|balance|transactions?)\b'
        .'|^solde\b|^sous-total\b|^total\s+(?:des|du|de)\b/iu';

    public static function matches(?string $text): bool
    {
        return preg_match(self::PATTERN, trim((string) $text)) === 1;
    }
}
