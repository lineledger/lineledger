<?php

namespace App\Services\Posting\Concerns;

use App\Support\Tax\BusinessUseShare;

/**
 * The memo for a GL leg built from document lines. Posters fold lines that share
 * an account and dimensions into one leg, so a leg can stand for several lines;
 * its memo is their descriptions — trimmed, blanks dropped, each distinct one
 * once, in line order — joined with "; ", so the ledger says what the money was
 * for. Null when no line has one.
 */
trait JoinsLineDescriptions
{
    /**
     * @param  list<?string>  $descriptions
     */
    protected function descriptionMemo(array $descriptions): ?string
    {
        $distinct = array_values(array_unique(array_filter(
            array_map(fn (?string $description): string => trim((string) $description), $descriptions),
            fn (string $description): bool => $description !== '',
        )));

        return $distinct === [] ? null : implode('; ', $distinct);
    }

    /**
     * A purchase line's description as its leg's memo carries it: with the
     * business-use share noted ("Phone (60% business use)") when the line books
     * only part of its receipt, so the ledger shows the split too.
     */
    protected function lineDescription(object $line): ?string
    {
        $description = $line->description ?? null;
        $percent = $line->business_use_percent ?? null;

        if ($percent === null) {
            return $description;
        }

        $note = BusinessUseShare::label((string) $percent).'% business use';
        $description = trim((string) $description);

        return $description === '' ? '('.$note.')' : $description.' ('.$note.')';
    }
}
