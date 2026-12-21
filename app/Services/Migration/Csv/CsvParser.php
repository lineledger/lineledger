<?php

namespace App\Services\Migration\Csv;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Parses uploaded CSV files into header-keyed row arrays.
 * Trims values, normalises empty strings to null, and validates required headers.
 *
 * Also the one place that knows how the text and the numbers in an uploaded
 * file are written ({@see open()}, {@see toUtf8()}, {@see parseCents()},
 * {@see parseDecimal()}); importers that read a QuickBooks export row by row
 * use these too. Dates are read by {@see CsvDates}.
 */
class CsvParser
{
    /** Spaces and dashes a spreadsheet writes in a number, as plain ones. */
    private const PLAIN_CHARACTERS = [
        "\u{00A0}" => ' ',
        "\u{2007}" => ' ',
        "\u{2009}" => ' ',
        "\u{202F}" => ' ',
        "\u{2212}" => '-',
        "\u{2013}" => '-',
    ];

    /**
     * Rows are keyed so that `$key + 2` is the row a spreadsheet shows, also when
     * the file has blank rows (which are left out).
     *
     * @param  list<string>  $requiredHeaders  Columns that must be present in the CSV header.
     * @param  list<string>  $optionalHeaders  Extra columns the importer knows about — included as null when absent. Avoids "undefined key" lookups.
     * @return array<int, array<string, ?string>>
     */
    public function parse(string $path, array $requiredHeaders, array $optionalHeaders = []): array
    {
        $handle = self::open($path);

        try {
            $headerRow = fgetcsv($handle, escape: '');

            if ($headerRow === false) {
                throw new RuntimeException(__('CSV file is empty.'));
            }

            $headers = array_map(fn ($h) => strtolower(trim(self::toUtf8((string) $h))), $headerRow);

            $missing = array_diff(
                array_map(fn ($h) => strtolower($h), $requiredHeaders),
                $headers,
            );

            if ($missing !== []) {
                throw new RuntimeException(__('CSV is missing required column(s): :columns', ['columns' => implode(', ', $missing)]));
            }

            $allExpected = array_unique(array_merge(
                array_map(fn ($h) => strtolower($h), $requiredHeaders),
                array_map(fn ($h) => strtolower($h), $optionalHeaders),
            ));

            $rows = [];

            for ($key = 0; ($cells = fgetcsv($handle, escape: '')) !== false; $key++) {
                if ($cells === [null]) {
                    continue;
                }

                $row = array_fill_keys($allExpected, null);

                foreach ($headers as $i => $header) {
                    $row[$header] = self::cell($cells[$i] ?? null);
                }

                $isEmpty = true;
                foreach ($row as $v) {
                    if ($v !== null) {
                        $isEmpty = false;
                        break;
                    }
                }

                if (! $isEmpty) {
                    $rows[$key] = $row;
                }
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Open an uploaded file past the byte-order mark Excel's "CSV UTF-8" starts
     * with, which would otherwise glue itself to the first header.
     *
     * @return resource
     */
    public static function open(string $path)
    {
        $handle = @fopen($path, 'r');

        if ($handle === false) {
            throw new RuntimeException(__('Cannot open CSV file at: :path', ['path' => $path]));
        }

        if (fread($handle, 3) !== "\u{FEFF}") {
            rewind($handle);
        }

        return $handle;
    }

    /**
     * A cell as valid UTF-8. Excel's plain "CSV" and QuickBooks Desktop's exports
     * are Windows-1252 on Windows (accented names, smart quotes, em-dashes, "·"),
     * which would match no name in the books and break JSON encoding of a preview.
     */
    public static function toUtf8(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8')
            ? $value
            : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    /**
     * A cell trimmed and as valid UTF-8, null when there is nothing in it but
     * spaces (a spreadsheet's non-breaking ones too).
     */
    public static function cell(?string $value): ?string
    {
        $value = trim(self::toUtf8((string) $value));

        return self::isBlank($value) ? null : $value;
    }

    public static function isBlank(?string $value): bool
    {
        return $value === null || preg_match('/^\s*$/Du', $value) === 1;
    }

    /**
     * Read a written amount as integer cents: "1,234.56", "1234,56", "1.234,56",
     * "1 234,56", "$1,234.56", "(1,234.56)", "-1,234.56" and "1,234.56-" all work,
     * and a lone "-" is the zero an accounting format shows. Further decimals are
     * rounded. Null when it is blank or can't be read, so a caller has to tell the
     * two apart ({@see unreadable()}) and never take the second for zero.
     *
     * "1,234" could be either: $decimalMark says which mark the file writes its
     * decimals with ({@see decimalMark()}).
     */
    public static function parseCents(?string $value, string $decimalMark = '.'): ?int
    {
        // How QuickBooks and most spreadsheets write it. The long way round gives
        // the same answer, but a transaction history has millions of these.
        if ($value !== null && preg_match('/^(-?)(?|(\d{1,14})(?:\.(\d\d))?|([1-9]\d{0,2}(?:,\d{3}){1,4})\.(\d\d))$/D', $value, $m) === 1) {
            $cents = (int) (str_replace(',', '', $m[2]).($m[3] ?? '00'));

            return $m[1] === '' ? $cents : -$cents;
        }

        $number = self::readNumber($value, $decimalMark);

        return $number === null ? null : self::scaled($number, 2);
    }

    /**
     * Read a written quantity, rate or percentage the way {@see parseCents()} reads
     * an amount, as a plain decimal string ("1200.0000") with $places decimals.
     */
    public static function parseDecimal(?string $value, int $places = 4, string $decimalMark = '.'): ?string
    {
        $number = self::readNumber($value, $decimalMark);

        if ($number === null) {
            return null;
        }

        $scaled = self::scaled($number, $places);
        $digits = str_pad((string) abs($scaled), $places + 1, '0', STR_PAD_LEFT);

        return ($scaled < 0 ? '-' : '')
            .substr($digits, 0, strlen($digits) - $places)
            .($places > 0 ? '.'.substr($digits, -$places) : '');
    }

    /**
     * The mark these figures write their decimals with. "1,234" doesn't say, but
     * the "56,78" next to it does. A point when they don't settle it.
     *
     * @param  iterable<?string>  $values
     */
    public static function decimalMark(iterable $values): string
    {
        $seen = [];

        foreach ($values as $value) {
            $mark = self::shownDecimalMark($value);

            if ($mark !== null) {
                $seen[$mark] = true;
            }
        }

        return array_keys($seen) === [','] ? ',' : '.';
    }

    /**
     * The decimal mark one figure shows beyond doubt, or null ("1234", "1,234").
     */
    public static function shownDecimalMark(?string $value): ?string
    {
        return self::readNumber($value, '.')['mark'] ?? null;
    }

    /**
     * The cells of some columns, for {@see decimalMark()} to look through.
     *
     * @param  iterable<array<string, ?string>>  $rows
     * @param  list<string>  $columns
     * @return iterable<?string>
     */
    public static function cells(iterable $rows, array $columns): iterable
    {
        foreach ($rows as $row) {
            foreach ($columns as $column) {
                yield $row[$column] ?? null;
            }
        }
    }

    /**
     * The error for the first of these cells that holds something its reader made
     * nothing of, or null when each was read or is blank.
     *
     * @param  array<string, ?string>  $row
     * @param  array<string, int|string|null>  $read  What the reader returned, by column.
     */
    public static function unreadable(array $row, array $read): ?string
    {
        foreach ($read as $column => $value) {
            if ($value === null && ($row[$column] ?? null) !== null) {
                return __("Could not read :column ':value' as a number.", [
                    'column' => $column,
                    'value' => Str::limit($row[$column], 40),
                ]);
            }
        }

        return null;
    }

    public static function parseBool(?string $value): bool
    {
        if ($value === null) {
            return false;
        }

        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'y', 't'], true);
    }

    /**
     * Render integer cents as a "1,234.56" string for preview tables.
     */
    public static function centsLabel(int $cents): string
    {
        $negative = $cents < 0;
        $abs = abs($cents);
        $whole = number_format(intdiv($abs, 100));
        $frac = str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);

        return ($negative ? '-' : '').$whole.'.'.$frac;
    }

    /**
     * Take a written number apart. `mark` is the decimal mark it shows beyond
     * doubt, null when it doesn't ("1234", "1,234").
     *
     * @return array{negative: bool, whole: string, fraction: string, mark: ?string}|null
     */
    private static function readNumber(?string $value, string $decimalMark): ?array
    {
        $value = trim(strtr((string) $value, self::PLAIN_CHARACTERS));

        // The nothing an accounting format shows for zero: "-" or "$ -".
        if (preg_match('/^[$£€]? *- *[$£€]?$/Du', $value) === 1) {
            return ['negative' => false, 'whole' => '0', 'fraction' => '', 'mark' => null];
        }

        // One sign (in front, behind, or brackets) and one currency symbol, outside
        // or inside the sign, around a figure.
        if (preg_match('/^([-+(]?) *([$£€]?) *([-+(]?) *([\d.,][\d., ]*?) *([$£€]?) *([-)]?) *([$£€]?)$/Du', $value, $m) !== 1) {
            return null;
        }

        $signs = $m[1].$m[3].$m[6];

        if (mb_strlen($m[2].$m[5].$m[7]) > 1 || ! in_array($signs, ['', '-', '+', '()'], true)) {
            return null;
        }

        $number = self::splitFigure($m[4], $decimalMark);

        return $number === null ? null : ['negative' => $signs === '-' || $signs === '()', ...$number];
    }

    /**
     * @return array{whole: string, fraction: string, mark: ?string}|null
     */
    private static function splitFigure(string $figure, string $decimalMark): ?array
    {
        if (preg_match('/^([1-9]\d{0,2})([.,])(\d{3})$/D', $figure, $m) === 1) {
            // "1,234": one thousand two hundred and thirty-four, or 1.234?
            $number = $m[2] === $decimalMark ? [$m[1], $m[3], null] : [$m[1].$m[3], '', null];
        } elseif (preg_match('/^([1-9]\d{0,2}(?:([., ])\d{3})(?:\2\d{3})*)(?:(?!\2)([.,])(\d*))?$/D', $figure, $m) === 1) {
            // Grouped in thousands. Two groups with the same mark ("1,234,567")
            // settle the other one as the decimal mark; a space settles nothing.
            $mark = ($m[3] ?? '') !== '' ? $m[3] : match ($m[2]) {
                ',' => '.',
                '.' => ',',
                default => null,
            };
            $number = [str_replace($m[2], '', $m[1]), $m[4] ?? '', $mark];
        } elseif (preg_match('/^(\d*)(?:([.,])(\d*))?$/D', $figure, $m) === 1 && $figure !== '.' && $figure !== ',') {
            $number = [$m[1], $m[3] ?? '', ($m[3] ?? '') === '' ? null : $m[2]];
        } else {
            return null;
        }

        // Past this the figure stops fitting an integer once it is scaled.
        return strlen($number[0]) > 14 ? null : ['whole' => $number[0], 'fraction' => $number[1], 'mark' => $number[2]];
    }

    /**
     * The number times ten to the $places, rounded half away from zero.
     *
     * @param  array{negative: bool, whole: string, fraction: string, mark: ?string}  $number
     */
    private static function scaled(array $number, int $places): int
    {
        $digits = $number['whole'].str_pad(substr($number['fraction'], 0, $places), $places, '0');
        $scaled = (int) $digits + (($number['fraction'][$places] ?? '0') >= '5' ? 1 : 0);

        return $number['negative'] ? -$scaled : $scaled;
    }
}
