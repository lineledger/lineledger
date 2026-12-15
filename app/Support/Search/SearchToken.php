<?php

namespace App\Support\Search;

use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * One word of a search, read every way it could be meant: always as text
 * (matched with LIKE), and also as an amount or a date when it looks like one.
 */
final readonly class SearchToken
{
    /** Longest whole-dollar part read as an amount: keeps cents within an int. */
    private const int MAX_AMOUNT_DIGITS = 13;

    /**
     * @param  array{0: int, 1: int}|null  $amountRange  inclusive cents range
     * @param  array{0: string, 1: string}|null  $dateRange  inclusive Y-m-d range
     */
    public function __construct(
        public string $text,
        public ?array $amountRange = null,
        public bool $exactAmount = false,
        public ?array $dateRange = null,
    ) {}

    public static function parse(string $word): self
    {
        [$amountRange, $exact] = self::amount($word);

        return new self(
            text: $word,
            amountRange: $amountRange,
            exactAmount: $exact,
            dateRange: self::date($word),
        );
    }

    /**
     * "4405.44", "$4,405.44" and "-4405.44" match exactly that many cents;
     * a whole number ("4405", "$4,405") matches the whole dollar, 4,405.00 to
     * 4,405.99, so a cheque can be found without its cents.
     *
     * @return array{0: array{0: int, 1: int}|null, 1: bool}
     */
    private static function amount(string $word): array
    {
        $clean = ltrim(str_replace(['$', '£', '€'], '', $word), '-');
        $clean = rtrim($clean, '.');

        if (! preg_match('/^[\d,]*\.?\d*$/', $clean) || ! preg_match('/\d/', $clean)) {
            return [null, false];
        }

        $whole = explode('.', str_replace(',', '', $clean), 2)[0];

        if (strlen(ltrim($whole, '0')) > self::MAX_AMOUNT_DIGITS) {
            return [null, false];
        }

        $money = Money::tryFromString($clean);

        if ($money === null) {
            return [null, false];
        }

        $cents = abs($money->cents);

        return str_contains($clean, '.')
            ? [[$cents, $cents], true]
            : [[$cents, $cents + 99], false];
    }

    /**
     * "2026-10-27" matches that day; "2026-10" or "2026/10" that month.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function date(string $word): ?array
    {
        if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})$/', $word, $m)) {
            if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return null;
            }

            $day = CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3])->toDateString();

            return [$day, $day];
        }

        if (preg_match('/^(\d{4})[-\/](\d{1,2})$/', $word, $m)) {
            $month = (int) $m[2];

            if ($month < 1 || $month > 12) {
                return null;
            }

            $start = CarbonImmutable::create((int) $m[1], $month, 1);

            return [$start->toDateString(), $start->endOfMonth()->toDateString()];
        }

        return null;
    }
}
