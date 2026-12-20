<?php

namespace App\Support\Reporting;

use Carbon\CarbonInterface;

/**
 * The bounds a report puts on a date column, as strings both databases read the
 * same way.
 *
 * A Carbon value is bound as '2026-03-01 00:00:00'. MySQL takes that for the
 * date; SQLite compares the text, where '2026-03-01' comes first, so the first
 * day of a period drops out of it (and into the opening balance before it). The
 * lower bound is therefore the plain date. The upper bound runs to the end of
 * the day, which also keeps a row SQLite stored with a time of '00:00:00'.
 */
final class DateBounds
{
    /**
     * Both days included: `whereBetween('entry_date', DateBounds::between($start, $end))`.
     *
     * @return array{0: string, 1: string}
     */
    public static function between(CarbonInterface $start, CarbonInterface $end): array
    {
        return [self::from($start), self::through($end)];
    }

    /**
     * For `>=` (that day and later) and `<` (before that day).
     */
    public static function from(CarbonInterface $date): string
    {
        return $date->toDateString();
    }

    /**
     * For `<=` (up to and including that day) and `>` (after that day).
     */
    public static function through(CarbonInterface $date): string
    {
        return $date->toDateString().' 23:59:59';
    }
}
