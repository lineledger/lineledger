<?php

namespace App\Services\Banking\Import\Support;

use App\Enums\BankStatementFormat;
use DateTimeInterface;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;

/**
 * Reads a CSV or Excel file into a header row plus header-keyed data rows, without
 * needing to know the columns up front (bank exports vary wildly). CSV delimiters
 * are sniffed (comma / semicolon / tab / pipe) and its encoding is brought to UTF-8;
 * Excel is read via openspout. Each row comes with its number in the file, and the
 * rows with more filled cells than headers are named: something in them is out of place.
 *
 * Some banks (TD, for one) export no headings at all. Their columns get generated
 * names, and the first line is a row like any other.
 */
final class RawTabularReader
{
    /**
     * @return array{headers: list<string>, rows: list<array<string, ?string>>, numbers: list<int>, tooWide: list<bool>}
     */
    public function read(string $path, BankStatementFormat $format): array
    {
        $matrix = $format === BankStatementFormat::Xlsx
            ? $this->readXlsx($path)
            : $this->readCsv($path);

        if ($matrix === []) {
            return ['headers' => [], 'rows' => [], 'numbers' => [], 'tooWide' => []];
        }

        $headerRow = array_key_first($matrix);

        if ($this->isTransaction($matrix[$headerRow])) {
            $headers = $this->normaliseHeaders(array_fill(0, $this->usualWidth($matrix), ''));
        } else {
            $headers = $this->normaliseHeaders($matrix[$headerRow]);
            unset($matrix[$headerRow]);
        }

        $rows = [];
        $numbers = [];
        $tooWide = [];
        foreach ($matrix as $number => $cells) {
            $row = [];
            foreach ($headers as $i => $header) {
                $value = $cells[$i] ?? null;
                $row[$header] = ($value === null || $value === '') ? null : $value;
            }

            $rows[] = $row;
            $numbers[] = $number;
            $tooWide[] = $this->hasContent(array_slice($cells, count($headers)));
        }

        return ['headers' => $headers, 'rows' => $rows, 'numbers' => $numbers, 'tooWide' => $tooWide];
    }

    /**
     * Whether the cells are a transaction rather than headings: a date, and an
     * amount beside it.
     *
     * @param  list<string>  $cells
     */
    private function isTransaction(array $cells): bool
    {
        $others = array_filter($cells, static fn (string $cell): bool => ! StatementDateParser::looksLikeDate($cell));

        return count($others) < count($cells) && array_any(
            $others,
            static fn (string $cell): bool => AmountParser::toCents($cell) !== null || AmountParser::toCents($cell, ',') !== null,
        );
    }

    /**
     * The number of cells most rows have.
     *
     * @param  non-empty-array<int, list<string>>  $matrix
     */
    private function usualWidth(array $matrix): int
    {
        $widths = array_count_values(array_map(count(...), $matrix));
        arsort($widths);

        return array_key_first($widths);
    }

    /**
     * @param  list<string>  $cells
     */
    private function hasContent(array $cells): bool
    {
        return array_any($cells, static fn (string $cell): bool => $cell !== '');
    }

    /**
     * A stable signature of a file's columns, used to auto-match a saved profile.
     *
     * @param  list<string>  $headers
     */
    public static function headerSignature(array $headers): string
    {
        $normalized = array_map(static fn (string $h) => strtolower(trim($h)), $headers);

        return sha1(implode('|', $normalized));
    }

    /**
     * Give empty/duplicate header cells a stable synthetic name so every column is
     * addressable and assoc keys never collide.
     *
     * @param  list<string>  $cells
     * @return list<string>
     */
    private function normaliseHeaders(array $cells): array
    {
        $headers = [];
        $seen = [];

        foreach ($cells as $i => $cell) {
            $label = trim((string) $cell);

            if ($label === '') {
                $label = 'column_'.($i + 1);
            }

            if (isset($seen[$label])) {
                $seen[$label]++;
                $label .= ' ('.$seen[$label].')';
            } else {
                $seen[$label] = 1;
            }

            $headers[] = $label;
        }

        return $headers;
    }

    /**
     * @return array<int, list<string>> the rows with content, keyed by their number in the file
     */
    private function readCsv(string $path): array
    {
        $content = @file_get_contents($path);

        if ($content === false) {
            throw new RuntimeException(__('Cannot open file at: :path', ['path' => $path]));
        }

        $text = TextEncoding::toUtf8($content);
        $options = new CsvOptions(SHOULD_PRESERVE_EMPTY_ROWS: true, FIELD_DELIMITER: $this->sniffDelimiter($text));

        if ($text === $content) {
            return $this->collect(new CsvReader($options), $path);
        }

        $converted = (string) tempnam(sys_get_temp_dir(), 'statement');

        try {
            file_put_contents($converted, $text);

            return $this->collect(new CsvReader($options), $converted);
        } finally {
            @unlink($converted);
        }
    }

    /**
     * @return array<int, list<string>> the rows with content, keyed by their number in the file
     */
    private function readXlsx(string $path): array
    {
        return $this->collect(new XlsxReader(new XlsxOptions(SHOULD_PRESERVE_EMPTY_ROWS: true)), $path);
    }

    /**
     * The first sheet's rows (a CSV has one). Blank rows are read, so that the
     * others keep their number, and left out.
     *
     * @return array<int, list<string>>
     */
    private function collect(CsvReader|XlsxReader $reader, string $path): array
    {
        $reader->open($path);

        $matrix = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $number => $row) {
                    $cells = array_map($this->stringifyCell(...), $row->toArray());

                    if ($this->hasContent($cells)) {
                        $matrix[$number] = $cells;
                    }
                }

                break;
            }
        } finally {
            $reader->close();
        }

        return $matrix;
    }

    /**
     * openspout hands back native types (DateTime, float, int, bool). Flatten them to
     * the string forms our amount/date parsers expect, keeping money to 4 dp so cents
     * survive while ISO dates stay parseable.
     */
    private function stringifyCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return rtrim(rtrim(sprintf('%.4f', $value), '0'), '.');
        }

        return trim((string) $value);
    }

    /**
     * Pick the delimiter that yields the most columns on the first non-empty line.
     */
    private function sniffDelimiter(string $text): string
    {
        $line = (string) strtok(ltrim($text), "\r\n");

        $best = ',';
        $bestCount = 0;
        foreach ([',', ';', "\t", '|'] as $delimiter) {
            $count = substr_count($line, $delimiter);
            if ($count > $bestCount) {
                $bestCount = $count;
                $best = $delimiter;
            }
        }

        return $best;
    }
}
