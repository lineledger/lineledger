<?php

namespace App\Services\Migration\Csv;

use App\Enums\AccountSubtype;
use Generator;
use RuntimeException;

/**
 * Streams a QuickBooks Desktop transaction export into normalised, balanced
 * transaction blocks — one block per source transaction — without loading the
 * whole file into memory.
 *
 * Two source formats are supported:
 *
 *  - 'csv': the QBD "Journal" report exported to CSV. Every detail row carries
 *    a transaction id ("Trans #"), Account, and Debit/Credit (or a signed
 *    Amount). A new transaction begins on each row that has a non-blank Trans #;
 *    continuation (split) rows have a blank Trans # and inherit the header.
 *
 *  - 'iif': the native Intuit Interchange Format. Transactions are !TRNS / !SPL
 *    blocks terminated by ENDTRNS, with signed AMOUNT (positive = debit).
 *
 * Each yielded block has the shape:
 *   array{
 *     key: string, type: ?string, num: ?string, date: ?string,
 *     name: ?string, memo: ?string,
 *     lines: list<array{account: string, debit_cents: int, credit_cents: int, name: ?string, memo: ?string}>,
 *     unreadable: list<string>
 *   }
 *
 * `unreadable` holds amounts that aren't numbers. They count as zero in the
 * lines, so a block with any must not be posted.
 */
class StreamingGeneralLedgerReader
{
    public const FORMAT_CSV = 'csv';

    public const FORMAT_IIF = 'iif';

    /**
     * Yield normalised transaction blocks from the given file.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function read(string $path, string $format): Generator
    {
        return match ($format) {
            self::FORMAT_CSV => $this->readCsv($path),
            self::FORMAT_IIF => $this->readIif($path),
            default => throw new RuntimeException(__('Unsupported source format \':format\'.', ['format' => $format])),
        };
    }

    /**
     * The written values of some columns ('date', 'debit', …), top to bottom, for a
     * caller that only wants to see how the file writes them and can stop early.
     *
     * @param  list<string>  $columns
     * @return Generator<int, ?string>
     */
    public function values(string $path, string $format, array $columns): Generator
    {
        $handle = $this->open($path);

        try {
            if ($format === self::FORMAT_CSV) {
                $cols = $this->findCsvColumns($handle);

                while (($cells = fgetcsv($handle, escape: '')) !== false) {
                    foreach ($columns as $column) {
                        yield $this->csvValue($cells, $cols, $column);
                    }
                }

                return;
            }

            $positions = [];

            while (($line = fgets($handle)) !== false) {
                $cells = $this->iifCells($line);

                match ($cells[0] ?? null) {
                    '!TRNS', '!SPL' => $positions[substr($cells[0], 1)] = $this->columnPositions($cells),
                    default => null,
                };

                foreach (isset($positions[$cells[0] ?? '']) ? $columns : [] as $column) {
                    yield $this->cell($cells, $positions[$cells[0]], strtoupper($column));
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Parse IIF !ACCNT records into a [lowercased account name => AccountSubtype] map,
     * used to give auto-created accounts a sensible type. CSV exports carry no type info.
     *
     * @return array<string, AccountSubtype>
     */
    public function accountTypes(string $path, string $format): array
    {
        if ($format !== self::FORMAT_IIF) {
            return [];
        }

        $handle = $this->open($path);
        $columns = null;
        $map = [];

        try {
            while (($line = fgets($handle)) !== false) {
                $cells = $this->iifCells($line);

                if ($cells === []) {
                    continue;
                }

                $tag = $cells[0];

                if ($tag === '!ACCNT') {
                    $columns = $this->columnPositions($cells);

                    continue;
                }

                if ($tag === 'ACCNT' && $columns !== null) {
                    $name = $this->cell($cells, $columns, 'NAME');
                    $type = $this->cell($cells, $columns, 'ACCNTTYPE');

                    if ($name !== null && $type !== null) {
                        $map[mb_strtolower($name)] = self::subtypeForIifType($type);
                    }
                }
            }
        } finally {
            fclose($handle);
        }

        return $map;
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    protected function readCsv(string $path): Generator
    {
        $handle = $this->open($path);

        try {
            $cols = $this->findCsvColumns($handle);
            $mark = $this->decimalMark($path, self::FORMAT_CSV, ['debit', 'credit', 'amount']);

            $hasDebitCredit = isset($cols['debit']) && isset($cols['credit']);
            $hasTrans = isset($cols['trans']);

            $current = null;

            while (($cells = fgetcsv($handle, escape: '')) !== false) {
                if ($cells === [null] || $cells === false) {
                    continue;
                }

                $get = fn (string $key): ?string => $this->csvValue($cells, $cols, $key);

                $transNo = $get('trans');
                $type = $get('type');
                $date = $get('date');
                $account = $get('account');

                // A new transaction begins on a row carrying a Trans # (preferred), or — when
                // the report has no Trans # column — on the first row of a block, which carries
                // the Type/Date while split rows beneath it leave those blank.
                $startsTransaction = $hasTrans
                    ? ($transNo !== null && $transNo !== '')
                    : ($type !== null || $date !== null);

                if ($startsTransaction) {
                    if ($current !== null) {
                        yield $this->finalizeBlock($current);
                    }

                    $current = [
                        'key' => $transNo ?? '',
                        'type' => $type,
                        'num' => $get('num'),
                        'date' => $date,
                        'name' => $get('name'),
                        'memo' => $get('memo'),
                        'lines' => [],
                        'unreadable' => [],
                    ];
                }

                if ($current === null) {
                    // Stray continuation row before any transaction header — skip defensively.
                    continue;
                }

                if ($account === null || $account === '') {
                    continue;
                }

                [$debit, $credit] = $hasDebitCredit
                    ? [$this->cents($get('debit'), $mark, $current), $this->cents($get('credit'), $mark, $current)]
                    : $this->splitSignedAmount($this->cents($get('amount'), $mark, $current));

                $current['lines'][] = [
                    'account' => $account,
                    'debit_cents' => $debit,
                    'credit_cents' => $credit,
                    'name' => $get('name'),
                    'memo' => $get('memo'),
                ];
            }

            if ($current !== null) {
                yield $this->finalizeBlock($current);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    protected function readIif(string $path): Generator
    {
        $handle = $this->open($path);
        $mark = $this->decimalMark($path, self::FORMAT_IIF, ['amount']);
        $trnsCols = null;
        $splCols = null;
        $current = null;

        try {
            while (($line = fgets($handle)) !== false) {
                $cells = $this->iifCells($line);

                if ($cells === []) {
                    continue;
                }

                switch ($cells[0]) {
                    case '!TRNS':
                        $trnsCols = $this->columnPositions($cells);
                        break;
                    case '!SPL':
                        $splCols = $this->columnPositions($cells);
                        break;
                    case 'TRNS':
                        if ($trnsCols === null) {
                            throw new RuntimeException(__('IIF file has a TRNS row before its !TRNS header.'));
                        }
                        $current = [
                            'key' => $this->cell($cells, $trnsCols, 'TRNSID') ?? '',
                            'type' => $this->cell($cells, $trnsCols, 'TRNSTYPE'),
                            'num' => $this->cell($cells, $trnsCols, 'DOCNUM'),
                            'date' => $this->cell($cells, $trnsCols, 'DATE'),
                            'name' => $this->cell($cells, $trnsCols, 'NAME'),
                            'memo' => $this->cell($cells, $trnsCols, 'MEMO'),
                            'lines' => [],
                            'unreadable' => [],
                        ];
                        $this->appendIifLine($current, $cells, $trnsCols, $mark);
                        break;
                    case 'SPL':
                        if ($current !== null && $splCols !== null) {
                            $this->appendIifLine($current, $cells, $splCols, $mark);
                        }
                        break;
                    case 'ENDTRNS':
                        if ($current !== null) {
                            yield $this->finalizeBlock($current);
                            $current = null;
                        }
                        break;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  list<string>  $cells
     * @param  array<string, int>  $cols
     */
    protected function appendIifLine(array &$block, array $cells, array $cols, string $mark): void
    {
        $account = $this->cell($cells, $cols, 'ACCNT');

        if ($account === null || $account === '') {
            return;
        }

        [$debit, $credit] = $this->splitSignedAmount($this->cents($this->cell($cells, $cols, 'AMOUNT'), $mark, $block));

        $block['lines'][] = [
            'account' => $account,
            'debit_cents' => $debit,
            'credit_cents' => $credit,
            'name' => $this->cell($cells, $cols, 'NAME'),
            'memo' => $this->cell($cells, $cols, 'MEMO'),
        ];
    }

    /**
     * Normalise an empty key to a stable fallback so grouping/idempotency still work.
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    protected function finalizeBlock(array $block): array
    {
        if ($block['key'] === '' || $block['key'] === null) {
            $block['key'] = self::unnumberedKey($block, $block['date']);
        }

        return $block;
    }

    /**
     * Whether a block has a transaction number of its own.
     *
     * @param  array<string, mixed>  $block  From {@see read()}.
     */
    public static function isNumbered(array $block): bool
    {
        return $block['key'] !== self::unnumberedKey($block, $block['date']);
    }

    /**
     * What stands in for the transaction number when the file has none.
     *
     * @param  array<string, mixed>  $block
     */
    public static function unnumberedKey(array $block, ?string $date): string
    {
        return ($block['type'] ?? 'TXN').'|'.($block['num'] ?? '').'|'.($date ?? '');
    }

    /**
     * An amount in cents, zero when blank. One that can't be read is noted on the
     * block, so nobody takes it for zero.
     *
     * @param  array<string, mixed>  $block
     */
    protected function cents(?string $value, string $mark, array &$block): int
    {
        $cents = CsvParser::parseCents($value, $mark);

        if ($cents === null && ! CsvParser::isBlank($value)) {
            $block['unreadable'][] = $value;
        }

        return $cents ?? 0;
    }

    /**
     * The mark the file writes its decimals with. QuickBooks always prints the
     * cents, so the first amount settles it.
     *
     * @param  list<string>  $columns
     */
    protected function decimalMark(string $path, string $format, array $columns): string
    {
        foreach ($this->values($path, $format, $columns) as $value) {
            $mark = CsvParser::shownDecimalMark($value);

            if ($mark !== null) {
                return $mark;
            }
        }

        return '.';
    }

    /**
     * Positive cents become a debit, negative a credit (QBD/IIF signed-amount convention).
     *
     * @return array{0:int, 1:int}
     */
    protected function splitSignedAmount(int $cents): array
    {
        return $cents >= 0 ? [$cents, 0] : [0, abs($cents)];
    }

    /**
     * Read up to and including the column header, and map its columns. QuickBooks
     * prefixes exports with title rows (report name, basis, date range), so this is
     * the first row that names an Account column and a Debit/Credit or Amount column.
     *
     * @param  resource  $handle
     * @return array<string, int>
     */
    protected function findCsvColumns($handle): array
    {
        while (($row = fgetcsv($handle, escape: '')) !== false) {
            $cols = $this->csvColumnMap(array_map(fn ($h) => mb_strtolower($this->normalize($h) ?? ''), $row));

            if (isset($cols['account']) && (isset($cols['debit']) || isset($cols['credit']) || isset($cols['amount']))) {
                return $cols;
            }
        }

        throw new RuntimeException(__('Could not find a column header row. Export the QuickBooks "Journal" report to CSV — it has Account and Debit/Credit columns. (The General Ledger report is organised by account and cannot be imported directly.)'));
    }

    /**
     * Map normalised CSV headers to their column index for the fields we understand.
     *
     * @param  list<string>  $headers
     * @return array<string, int>
     */
    protected function csvColumnMap(array $headers): array
    {
        $cols = [];

        foreach ($headers as $i => $header) {
            $key = match (true) {
                str_contains($header, 'trans') && (str_contains($header, '#') || str_contains($header, 'no') || str_contains($header, 'num')) => 'trans',
                $header === 'type' => 'type',
                $header === 'date' => 'date',
                $header === 'num' || $header === 'number' || $header === 'doc num' => 'num',
                $header === 'name' => 'name',
                $header === 'memo' || $header === 'description' || $header === 'memo/description' => 'memo',
                $header === 'account' => 'account',
                $header === 'debit' => 'debit',
                $header === 'credit' => 'credit',
                $header === 'amount' => 'amount',
                default => null,
            };

            if ($key !== null && ! isset($cols[$key])) {
                $cols[$key] = $i;
            }
        }

        return $cols;
    }

    /**
     * @param  list<?string>  $cells
     * @param  array<string, int>  $cols
     */
    protected function csvValue(array $cells, array $cols, string $key): ?string
    {
        if (! isset($cols[$key])) {
            return null;
        }

        return $this->normalize($cells[$cols[$key]] ?? null);
    }

    /**
     * @param  list<string>  $cells
     * @return array<string, int>
     */
    protected function columnPositions(array $cells): array
    {
        $cols = [];

        // cells[0] is the record tag (e.g. !TRNS); columns follow.
        foreach ($cells as $i => $cell) {
            if ($i === 0) {
                continue;
            }
            $cols[strtoupper(trim($cell))] = $i;
        }

        return $cols;
    }

    /**
     * @param  list<string>  $cells
     * @param  array<string, int>  $cols
     */
    protected function cell(array $cells, array $cols, string $key): ?string
    {
        if (! isset($cols[$key])) {
            return null;
        }

        return $this->normalize($cells[$cols[$key]] ?? null);
    }

    /**
     * Trim a cell and make it valid UTF-8 ({@see CsvParser::toUtf8()}). Returns
     * null when empty.
     */
    protected function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim(CsvParser::toUtf8($value));

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Split a tab-delimited IIF line into trimmed-of-quotes cells.
     *
     * @return list<string>
     */
    protected function iifCells(string $line): array
    {
        $line = rtrim($line, "\r\n");

        if ($line === '') {
            return [];
        }

        return array_map(
            fn (string $cell): string => trim($cell, '"'),
            explode("\t", $line),
        );
    }

    /**
     * @return resource
     */
    protected function open(string $path)
    {
        return CsvParser::open($path);
    }

    /**
     * Map an IIF ACCNTTYPE token to the closest LineLedger account subtype.
     */
    public static function subtypeForIifType(string $type): AccountSubtype
    {
        return AccountSubtype::fromQuickBooksType($type);
    }
}
