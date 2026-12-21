<?php

namespace App\Services\Banking\Import\Support;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Throwable;

/**
 * Reads one date cell in a given PHP date format, or not at all. PHP rolls an
 * impossible date over (15/03 read month first becomes March of the next year);
 * here that is no date, so the row is reported instead of moved.
 */
final class StatementDateParser
{
    /** Formats that can only be read one way, accepted whatever the file's own format. */
    public const UNAMBIGUOUS = [
        'Y-m-d', 'Y/m/d', 'd M Y', 'd-M-Y', 'd M, Y', 'M d, Y', 'M d Y', 'Y.m.d', 'Ymd', 'M-d-Y', 'd/M/Y', 'Y-M-d', 'Y M d',
        'd M y', 'd-M-y', 'd/M/y', 'M d, y', 'M d y', 'M d/y', 'M-d-y',
    ];

    /** A day and a month without a year: the statement's last day gives it. */
    public const WITHOUT_YEAR = ['d M', 'M d', 'd-M', 'M-d'];

    /**
     * @param  CarbonImmutable|null  $closing  the statement's last day, for dates without a year
     */
    public static function parse(?string $value, string $format, ?CarbonImmutable $closing = null): ?CarbonImmutable
    {
        $text = self::withoutTime((string) $value);

        if ($text === '') {
            return null;
        }

        $formats = [
            ...(in_array($format, self::WITHOUT_YEAR, true) ? [] : [self::formatWithoutTime($format)]),
            ...self::sameOrder($format),
            ...self::UNAMBIGUOUS,
        ];

        foreach ($formats as $candidate) {
            $date = self::read($text, $candidate);

            if ($date !== null) {
                return $date;
            }
        }

        $day = $closing !== null ? self::dayWithoutYear($text) : null;

        return $day !== null ? self::inStatement($day['month'], $day['day'], $closing) : null;
    }

    /**
     * The day and month of a date written without its year ("15 Jan"), or null.
     *
     * @return array{month: int, day: int}|null
     */
    public static function dayWithoutYear(string $value): ?array
    {
        $text = self::withoutTime($value);

        foreach (self::WITHOUT_YEAR as $format) {
            // Read in a leap year: 29 February exists in some.
            $date = self::read('2000 '.$text, 'Y '.$format);

            if ($date !== null) {
                return ['month' => (int) $date->month, 'day' => (int) $date->day];
            }
        }

        return null;
    }

    /**
     * The day in the year that puts it in a statement ending on the given day: on one
     * that closes in January, December is the year before.
     */
    public static function inStatement(int $month, int $day, CarbonImmutable $closing): ?CarbonImmutable
    {
        return self::read(sprintf('%d-%d-%d', $closing->year - ($month > $closing->month + 1 ? 1 : 0), $month, $day), 'Y-m-d');
    }

    /**
     * The last time this day came round, up to the given one.
     */
    public static function lastBefore(int $month, int $day, CarbonImmutable $latest): ?CarbonImmutable
    {
        $date = self::read(sprintf('%d-%d-%d', $latest->year, $month, $day), 'Y-m-d');

        return $date !== null && $date->lessThanOrEqualTo($latest)
            ? $date
            : self::read(sprintf('%d-%d-%d', $latest->year - 1, $month, $day), 'Y-m-d');
    }

    /**
     * Whether the value is written in exactly this format.
     */
    public static function fits(string $value, string $format): bool
    {
        return in_array($format, self::WITHOUT_YEAR, true)
            ? self::read('2000 '.self::withoutTime($value), 'Y '.$format) !== null
            : self::inFormat($value, $format) !== null;
    }

    /**
     * The date the value gives in exactly this format, ignoring a time after it.
     */
    public static function inFormat(string $value, string $format): ?CarbonImmutable
    {
        return in_array($format, self::WITHOUT_YEAR, true) ? null : self::read(self::withoutTime($value), $format);
    }

    /**
     * Whether the text is written like a date, possible or not: "31/02/2026".
     */
    public static function looksLikeDate(string $value): bool
    {
        return preg_match('/^\d{1,4}([\/.\- ])\d{1,2}\1\d{1,4}$|^\d{1,4}[ \-\/]?\p{L}{3,}\.?,?(?:[ \-\/]?\d{1,4})?$|^\p{L}{3,}\.?[ \-]\d{1,2}(?:,?[ \-\/]\d{2,4})?$|^(?:19|20)\d{6}$/u', self::withoutTime($value)) === 1;
    }

    /**
     * 'dmy' or 'mdy' for an all-digit format, whose order the digits don't show;
     * null for any other.
     */
    public static function numericOrder(string $format): ?string
    {
        $order = strtolower(strtr((string) preg_replace('/[^a-zA-Z]/', '', self::formatWithoutTime($format)), ['j' => 'd', 'n' => 'm', 'M' => '-', 'F' => '-']));

        return in_array($order, ['dmy', 'mdy'], true) ? $order : null;
    }

    private static function read(string $text, string $format): ?CarbonImmutable
    {
        try {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $text);
        } catch (Throwable) {
            return null;
        }

        // PHP reports a rolled-over date as a warning only.
        if ($date === false || DateTimeImmutable::getLastErrors() !== false) {
            return null;
        }

        $year = (int) $date->format('Y');

        return $year >= 1950 && $year <= 2100 ? CarbonImmutable::instance($date) : null;
    }

    /**
     * The same day and month order with another separator or a two-digit year, so
     * one saved format reads 05/03/2026, 05-03-2026 and 05/03/26 alike.
     *
     * @return list<string>
     */
    private static function sameOrder(string $format): array
    {
        $order = self::numericOrder($format);

        if ($order === null) {
            return [];
        }

        $formats = [];

        foreach (['/', '-', '.', ' '] as $separator) {
            foreach (['Y', 'y'] as $year) {
                $formats[] = implode($separator, [...($order === 'dmy' ? ['d', 'm'] : ['m', 'd']), $year]);
            }
        }

        return $formats;
    }

    private static function withoutTime(string $value): string
    {
        return trim((string) preg_replace([
            '/\s+/u',
            '/^((?:19|20)\d{6})(?:\d{4}|\d{6})(?:\.\d+)?(?:\[.*\])?$/',
            '/^(\d{4}-\d{2}-\d{2})(?:Z|[+-]\d{2}:\d{2})$/i',
            '/(?:T|[\s,]+)\d{1,2}:\d{2}(?::\d{2}(?:[.,]\d+)?)?\s*(?:[AP]\.?M\.?)?\s*(?:Z|[+-]\d{2}:?\d{2}|[A-Z]{2,4})?$/i',
            '/^(?:mon|tue|wed|thu|fri|sat|sun)[a-z]*\.?,?\s+/i',
            '/(?<=\d)(?:st|nd|rd|th)\b/i',
            '/(?<=[a-z])\./i',
        ], [' ', '$1', '$1', '', '', '', ''], trim($value)));
    }

    private static function formatWithoutTime(string $format): string
    {
        return trim((string) preg_replace(['/[\s,\\\\T]*[gGhH]:i.*$/', '/^[Dl],?\s*/'], '', $format));
    }
}
