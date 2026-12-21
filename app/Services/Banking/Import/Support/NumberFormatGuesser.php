<?php

namespace App\Services\Banking\Import\Support;

/**
 * Infers how a column writes its amounts ("1,234.56" or "1.234,56") from its
 * values: each one that gives its decimal separator away counts as a vote.
 */
final class NumberFormatGuesser
{
    /**
     * @param  list<string>  $samples
     * @return array{decimalSeparator: string, ambiguous: bool}
     */
    public static function guess(array $samples): array
    {
        $votes = ['.' => 0, ',' => 0];
        $unclear = false;

        foreach ($samples as $sample) {
            $separator = AmountParser::decimalSeparatorIn($sample);

            if ($separator !== null) {
                $votes[$separator]++;
            } elseif (AmountParser::couldBeEither($sample) && str_contains($sample, '.')) {
                // "1.250" is 1,250 or 1.25. Its mirror "1,250" isn't in doubt:
                // money has two decimals, and English is the default here.
                $unclear = true;
            }
        }

        return [
            'decimalSeparator' => $votes[','] > $votes['.'] ? ',' : '.',
            'ambiguous' => $unclear && $votes['.'] === 0 && $votes[','] === 0,
        ];
    }
}
