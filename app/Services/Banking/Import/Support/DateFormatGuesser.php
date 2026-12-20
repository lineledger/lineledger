<?php

namespace App\Services\Banking\Import\Support;

/**
 * Infers the date format used by a column from its values. The day-first vs
 * month-first ambiguity (e.g. 03/04/2026) is genuinely unresolvable from values
 * alone when every day is ≤ 12: the caller's preference (the organization's
 * country) decides then, and it is reported for the user to confirm.
 */
final class DateFormatGuesser
{
    /** Formats that can only be read one way, most specific first. */
    private const CANDIDATES = [
        'Y-m-d', 'Y/m/d', 'd M Y', 'd-M-Y', 'd M, Y', 'M d, Y', 'M d Y', 'Y.m.d', 'Ymd', 'd M y', 'd-M-y',
    ];

    /**
     * @param  list<string>  $samples
     * @return array{format: string, ambiguous: bool}
     */
    public static function guess(array $samples, bool $dayFirst = false): array
    {
        $samples = array_values(array_unique(array_filter(
            array_map(static fn ($sample): string => is_string($sample) ? trim($sample) : '', $samples),
            static fn (string $sample): bool => $sample !== '',
        )));

        $best = 'Y-m-d';
        $bestHits = 0;

        foreach ([...self::CANDIDATES, ...self::numericCandidates($dayFirst)] as $format) {
            $hits = self::hits($samples, $format);

            if ($hits > $bestHits) {
                $bestHits = $hits;
                $best = $format;
            }
        }

        return ['format' => $best, 'ambiguous' => $bestHits > 0 && self::readsBothWays($samples, $best, $bestHits)];
    }

    /**
     * The same format with day and month swapped, or null for one that can only
     * be read one way.
     */
    public static function swapped(string $format): ?string
    {
        return StatementDateParser::numericOrder($format) === null
            ? null
            : strtr($format, ['d' => 'm', 'm' => 'd', 'j' => 'n', 'n' => 'j']);
    }

    /**
     * Whether the swapped format reads just as many samples, and some of them as
     * a different day (05/05/2026 is the same date either way).
     *
     * @param  list<string>  $samples
     */
    private static function readsBothWays(array $samples, string $format, int $hits): bool
    {
        $swapped = self::swapped($format);

        if ($swapped === null || self::hits($samples, $swapped) !== $hits) {
            return false;
        }

        return array_any(
            $samples,
            static fn (string $sample): bool => StatementDateParser::inFormat($sample, $format)?->toDateString()
                !== StatementDateParser::inFormat($sample, $swapped)?->toDateString(),
        );
    }

    /**
     * @param  list<string>  $samples
     */
    private static function hits(array $samples, string $format): int
    {
        return count(array_filter(
            $samples,
            static fn (string $sample): bool => StatementDateParser::inFormat($sample, $format) !== null,
        ));
    }

    /**
     * @return list<string>
     */
    private static function numericCandidates(bool $dayFirst): array
    {
        $formats = [];

        foreach (['/', '-', '.'] as $separator) {
            foreach (['Y', 'y'] as $year) {
                $monthFirst = implode($separator, ['m', 'd', $year]);
                $formats[] = $dayFirst ? (string) self::swapped($monthFirst) : $monthFirst;
                $formats[] = $dayFirst ? $monthFirst : (string) self::swapped($monthFirst);
            }
        }

        return $formats;
    }
}
