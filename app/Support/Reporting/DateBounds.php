<?php

namespace App\Support\Reporting;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * The bounds a report puts on a date column, as strings both databases read the
 * same way.
 *
 * MySQL's date columns hold a date and nothing else. SQLite's hold the text they
 * were given: '2026-03-01' from a form, '2026-03-01 00:00:00' from a date object,
 * as imports and posted entries have stored it. And SQLite compares text, where
 * the plain date comes first. So the lower bound is the plain date, or the first
 * day of a period drops out of it (and into the opening balance before it), and
 * the upper bound runs to the end of the day, or the last day does.
 *
 * Dates are given as date objects or as 'Y-m-d' strings.
 */
final class DateBounds
{
    /**
     * Both days included: `whereBetween('entry_date', DateBounds::between($start, $end))`.
     *
     * @return array{0: string, 1: string}
     */
    public static function between(CarbonInterface|string $start, CarbonInterface|string $end): array
    {
        return [self::from($start), self::through($end)];
    }

    /**
     * For `>=` (that day and later) and `<` (before that day).
     */
    public static function from(CarbonInterface|string $date): string
    {
        return is_string($date) ? substr($date, 0, 10) : $date->toDateString();
    }

    /**
     * For `<=` (up to and including that day) and `>` (after that day).
     */
    public static function through(CarbonInterface|string $date): string
    {
        return self::from($date).' 23:59:59';
    }

    /**
     * A date column to order by when the order within a day matters, as it does
     * for paging on (date, id): the day alone, whichever way it was stored.
     */
    public static function day(string $column): Expression|string
    {
        return DB::getDriverName() === 'sqlite' ? DB::raw("substr({$column}, 1, 10)") : $column;
    }
}
