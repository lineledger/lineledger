<?php

namespace App\Services\Migration\Csv;

use App\Enums\Country;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Reads the dates in an uploaded file.
 *
 * Year first (2026-03-05) and a month in letters (5-Mar-2026) read one way. In
 * 05/03/2026 the day and month can be swapped: the file's other dates settle it
 * when one of them can't be (25/03/2026), otherwise it is read the way the
 * organization's country writes dates, and {@see warnings()} says so. A date that
 * doesn't exist, or that doesn't fit the order of the rest of the file, is null
 * and belongs in an error on its row.
 */
final class CsvDates
{
    private const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

    /** A time of day some exports add, which is dropped. */
    private const TIME = '(?:[ T]+\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)? ?(?:[AP]M)?(?:Z|[+-]\d{2}:?\d{2})?)?';

    private bool $looked = false;

    /** Whether the file writes the day first; null when its dates don't settle it. */
    private ?bool $dayFirst = null;

    /** @var array{date: string, read: string}|null The first date read the country's way because nothing settled it. */
    private ?array $assumed = null;

    /**
     * @param  iterable<?string>  $values  The file's dates. Looked through once, only when one needs settling, up to the first that does.
     */
    public function __construct(private readonly Country $country, private readonly iterable $values) {}

    /**
     * @param  iterable<array<string, ?string>>  $rows
     * @param  list<string>  $columns
     */
    public static function inRows(Country $country, iterable $rows, array $columns): self
    {
        return new self($country, CsvParser::cells($rows, $columns));
    }

    public function read(?string $value): ?CarbonImmutable
    {
        $value = trim((string) $value);

        if (preg_match('/^(\d{4})([-\/.])(\d{1,2})\2(\d{1,2})'.self::TIME.'$/Di', $value, $m) === 1) {
            return $this->date((int) $m[1], (int) $m[3], (int) $m[4]);
        }

        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/D', $value, $m) === 1) {
            return $this->date((int) $m[1], (int) $m[2], (int) $m[3]);
        }

        if (preg_match('/^(\d{1,2})[- ]([a-z]{3,9})\.?,?[- ](\d{4}|\d{2})$/Di', $value, $m) === 1) {
            return $this->date($this->year($m[3]), $this->month($m[2]), (int) $m[1]);
        }

        if (preg_match('/^([a-z]{3,9})\.? (\d{1,2}),? (\d{4})$/Di', $value, $m) === 1) {
            return $this->date((int) $m[3], $this->month($m[1]), (int) $m[2]);
        }

        return $this->readSwappable($value);
    }

    /**
     * What to tell the person before they import, when a date could be another one.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        if ($this->assumed === null) {
            return [];
        }

        return [$this->country->writesDayFirst()
            ? __('Dates such as :date can be read two ways. They were read day first: :read. If that is wrong, write the dates as YYYY-MM-DD and upload the file again.', $this->assumed)
            : __('Dates such as :date can be read two ways. They were read month first: :read. If that is wrong, write the dates as YYYY-MM-DD and upload the file again.', $this->assumed)];
    }

    /**
     * A date written out for a preview, so a swapped day and month shows:
     * "Mar 5, 2026" in English, "5 mars 2026" in French.
     */
    public static function label(?CarbonInterface $date): string
    {
        return $date === null ? '' : $date->locale(app()->getLocale())->isoFormat('ll');
    }

    public static function error(string $column, ?string $value): string
    {
        return __("Could not read :column ':value' as a date. Write it as YYYY-MM-DD.", ['column' => $column, 'value' => Str::limit(trim((string) $value), 40)]);
    }

    private function readSwappable(string $value): ?CarbonImmutable
    {
        $parts = $this->swappableParts($value);

        if ($parts === null) {
            return null;
        }

        [$first, $second, $year] = $parts;
        $settled = $this->dayFirst();

        $date = ($settled ?? $this->country->writesDayFirst())
            ? $this->date($year, $second, $first)
            : $this->date($year, $first, $second);

        if ($settled === null && $date !== null && $first !== $second) {
            $this->assumed ??= ['date' => $value, 'read' => self::label($date)];
        }

        return $date;
    }

    /**
     * Whether the file writes the day first, going by the first of its dates that
     * has a part only a day can be.
     */
    private function dayFirst(): ?bool
    {
        if (! $this->looked) {
            $this->looked = true;

            foreach ($this->values as $value) {
                [$first, $second] = $this->swappableParts(trim((string) $value)) ?? [0, 0];

                if (($first > 12) !== ($second > 12)) {
                    $this->dayFirst = $first > 12;

                    break;
                }
            }
        }

        return $this->dayFirst;
    }

    /**
     * The first part, the second part and the year of a date written 05/03/2026.
     *
     * @return array{0: int, 1: int, 2: int}|null
     */
    private function swappableParts(string $value): ?array
    {
        if (preg_match('/^(\d{1,2})([-\/.])(\d{1,2})\2(\d{4})'.self::TIME.'$/Di', $value, $m) === 1) {
            return [(int) $m[1], (int) $m[3], (int) $m[4]];
        }

        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{2})'.self::TIME.'$/Di', $value, $m) === 1) {
            // With a short year, 24/05/03 may well start with the year. Only a
            // country that writes the day first makes a day of it.
            return (int) $m[1] > 12 && ! $this->country->writesDayFirst()
                ? null
                : [(int) $m[1], (int) $m[2], $this->year($m[3])];
        }

        return null;
    }

    private function year(string $year): int
    {
        return match (true) {
            strlen($year) === 4 => (int) $year,
            (int) $year < 70 => 2000 + (int) $year,
            default => 1900 + (int) $year,
        };
    }

    private function month(string $name): int
    {
        foreach (self::MONTHS as $i => $month) {
            if (str_starts_with($month, strtolower($name))) {
                return $i + 1;
            }
        }

        return 0;
    }

    private function date(int $year, int $month, int $day): ?CarbonImmutable
    {
        return $year >= 1900 && checkdate($month, $day, $year)
            ? CarbonImmutable::create($year, $month, $day)->startOfDay()
            : null;
    }
}
