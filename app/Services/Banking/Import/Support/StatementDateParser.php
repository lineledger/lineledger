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
    private const UNAMBIGUOUS = [
        'Y-m-d', 'Y/m/d', 'Y.m.d', 'Ymd', 'd M Y', 'd-M-Y', 'd M, Y', 'M d, Y', 'M d Y', 'M-d-Y', 'd M y', 'd-M-y',
    ];

    public static function parse(?string $value, string $format): ?CarbonImmutable
    {
        $text = self::withoutTime((string) $value);

        if ($text === '') {
            return null;
        }

        $formats = [
            self::formatWithoutTime($format),
            ...self::sameOrder($format),
            ...self::UNAMBIGUOUS,
        ];

        foreach ($formats as $candidate) {
            $date = self::read($text, $candidate);

            if ($date !== null) {
                return $date;
            }
        }

        return null;
    }

    /**
     * The date the value gives in exactly this format, ignoring a time after it.
     */
    public static function inFormat(string $value, string $format): ?CarbonImmutable
    {
        return self::read(self::withoutTime($value), $format);
    }

    /**
     * Whether the text is written like a date, possible or not: "31/02/2026".
     */
    public static function looksLikeDate(string $value): bool
    {
        return preg_match('/^\d{1,4}([\/.\- ])\d{1,2}\1\d{1,4}$|^\d{1,2}[ \-]\p{L}{3,}\.?,?[ \-]\d{2,4}$|^\p{L}{3,}\.? \d{1,2},? \d{4}$|^(?:19|20)\d{6}$/u', self::withoutTime($value)) === 1;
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
            '/(?:T|[\s,]+)\d{1,2}:\d{2}(?::\d{2}(?:[.,]\d+)?)?\s*(?:[AP]\.?M\.?)?\s*(?:Z|[+-]\d{2}:?\d{2}|[A-Z]{2,4})?$/i',
            '/^(?:mon|tue|wed|thu|fri|sat|sun)[a-z]*\.?,?\s+/i',
            '/(?<=\d)(?:st|nd|rd|th)\b/i',
            '/(?<=[a-z])\./i',
        ], [' ', '', '', '', ''], trim($value)));
    }

    private static function formatWithoutTime(string $format): string
    {
        return trim((string) preg_replace(['/[\s,\\\\T]*[gGhH]:i.*$/', '/^[Dl],?\s*/'], '', $format));
    }
}
