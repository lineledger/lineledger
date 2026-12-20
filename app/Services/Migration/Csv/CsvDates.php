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
 * when one of them can't be (25/03/2026). Otherwise it is read the way the
 * organization's country writes dates with slashes, and day first with dashes or
 * points, and {@see warnings()} says so. A date that doesn't exist, or that doesn't
 * fit the order of the rest of the file, is null and belongs in an error on its row.
 */
final class CsvDates
{
    private const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

    /** A time of day some exports add, which is dropped. */
    private const TIME = '(?:[ T]+\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)? ?(?:[AP]M)?(?:Z|[+-]\d{2}:?\d{2})?)?';

    private bool $looked = false;

    /** Whether the file writes the day first; null when its dates don't settle it. */
    private ?bool $dayFirst = null;

    /** Whether the file's dates contradict month first without fitting day first, so only an unmistakable one is read. */
    private bool $unclear = false;

    /** @var array<int, array{date: string, read: string}> The first date read on an assumption, by whether that was day first. */
    private array $assumed = [];

    /**
     * @param  iterable<?string>  $values  The file's dates. Looked through once, only when one needs settling, up to the first that does ({@see settle()}).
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
     * What to tell the person when a date could be another one, followed by what to
     * do about it: by default, what helps as long as nothing is imported.
     *
     * @return list<string>
     */
    public function warnings(?string $remedy = null): array
    {
        $remedy ??= __('If that is wrong, write the dates as YYYY-MM-DD and upload the file again.');
        $warnings = [];

        foreach ($this->assumed as $dayFirst => $example) {
            $warnings[] = ($dayFirst
                ? __('Dates such as :date can be read two ways. They were read day first: :read.', $example)
                : __('Dates such as :date can be read two ways. They were read month first: :read.', $example)).' '.$remedy;
        }

        return $warnings;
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

    /**
     * Look through the file's dates for the order they are written in. Reading one
     * that needs it does this too; call it for the warning of a date not read here.
     *
     * A date with a part only a day can be settles it, and the search stops there.
     * With a short year, 25/03/24 may start with the year, so all it proves is that
     * the month doesn't come first. The file is then read day first, with a
     * warning, if every date fits that and the years come out closer together than
     * they would year first. If not, its order stays unclear.
     */
    public function settle(): void
    {
        if ($this->looked) {
            return;
        }

        $this->looked = true;
        $examples = [];
        $swapped = null;
        $notMonthFirst = false;
        $fitsDayFirst = true;
        $firsts = $years = [];

        foreach ($this->values as $value) {
            $value = trim((string) $value);
            $date = $this->swappable($value);

            if ($date === null) {
                continue;
            }

            [$first, $second, $year] = [$date['first'], $date['second'], $date['year']];

            if ($second > 12 && $first <= 12) {
                $this->dayFirst = $notMonthFirst ? null : false;
                $this->unclear = $notMonthFirst;

                return;
            }

            if ($first > 12 && $second <= 12 && ! $date['yearMayComeFirst']) {
                $this->dayFirst = true;

                return;
            }

            if ($date['yearMayComeFirst']) {
                $notMonthFirst = $notMonthFirst || $first > 12 || $first === 0;
                $fitsDayFirst = $fitsDayFirst && $this->date($year, $second, $first) !== null;
                $firsts[$first] = $years[$year] = true;
            }

            if ($first !== $second && $this->date($year, $second, $first) !== null) {
                $swapped ??= [$value, $date];
                $examples[(int) $this->assumesDayFirst($date)] ??= [$value, $date];
            }
        }

        if ($notMonthFirst) {
            $this->dayFirst = $fitsDayFirst && count($years) <= count($firsts) ? true : null;
            $this->unclear = $this->dayFirst === null;
            $examples = $this->unclear || $swapped === null ? [] : [1 => $swapped];
        }

        ksort($examples);

        foreach ($examples as $dayFirst => [$value, $date]) {
            $this->assumed[$dayFirst] = ['date' => $value, 'read' => self::label($this->inOrder($date, (bool) $dayFirst))];
        }
    }

    private function readSwappable(string $value): ?CarbonImmutable
    {
        $date = $this->swappable($value);

        if ($date === null) {
            return null;
        }

        $this->settle();

        if (! $this->unclear) {
            return $this->inOrder($date, $this->dayFirst ?? $this->assumesDayFirst($date));
        }

        $dayFirst = $date['first'] > 12;

        return $dayFirst === $date['second'] > 12 || ($dayFirst && $date['yearMayComeFirst'])
            ? null
            : $this->inOrder($date, $dayFirst);
    }

    /**
     * The parts of a date written 05/03/2026, whose day and month can be swapped.
     *
     * @return array{first: int, second: int, year: int, slashes: bool, yearMayComeFirst: bool}|null
     */
    private function swappable(string $value): ?array
    {
        if (preg_match('/^(\d{1,2})([-\/.])(\d{1,2})\2(\d{4})'.self::TIME.'$/Di', $value, $m) === 1) {
            return ['first' => (int) $m[1], 'second' => (int) $m[3], 'year' => (int) $m[4], 'slashes' => $m[2] === '/', 'yearMayComeFirst' => false];
        }

        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{2})'.self::TIME.'$/Di', $value, $m) === 1) {
            // Only a country that writes the day first can be sure of 25/03/24.
            return ['first' => (int) $m[1], 'second' => (int) $m[2], 'year' => $this->year($m[3]), 'slashes' => true, 'yearMayComeFirst' => ! $this->country->writesDayFirst()];
        }

        return null;
    }

    /**
     * How a date is read when nothing in the file settles it. Dashes and points are
     * written day first wherever the year comes last (PHP reads them so too).
     *
     * @param  array{slashes: bool, ...}  $date
     */
    private function assumesDayFirst(array $date): bool
    {
        return ! $date['slashes'] || $this->country->writesDayFirst();
    }

    /**
     * @param  array{first: int, second: int, year: int, ...}  $date
     */
    private function inOrder(array $date, bool $dayFirst): ?CarbonImmutable
    {
        return $dayFirst
            ? $this->date($date['year'], $date['second'], $date['first'])
            : $this->date($date['year'], $date['first'], $date['second']);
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
