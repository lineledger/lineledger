<?php

namespace App\Services\Banking\Import\Parsers;

use App\Enums\BankStatementFormat;
use App\Enums\StatementRowProblem;
use App\Services\Banking\Import\Contracts\StatementParser;
use App\Services\Banking\Import\DTO\ColumnMapping;
use App\Services\Banking\Import\DTO\ParsedStatement;
use App\Services\Banking\Import\DTO\ParsedTransaction;
use App\Services\Banking\Import\DTO\ParseOptions;
use App\Services\Banking\Import\DTO\StatementProbe;
use App\Services\Banking\Import\DTO\UnreadRow;
use App\Services\Banking\Import\Mapping\ColumnMappingDetector;
use App\Services\Banking\Import\Support\AmountParser;
use App\Services\Banking\Import\Support\DateFormatGuesser;
use App\Services\Banking\Import\Support\NumberFormatGuesser;
use App\Services\Banking\Import\Support\RawTabularReader;
use App\Services\Banking\Import\Support\RowAmounts;
use App\Services\Banking\Import\Support\RunningBalance;
use App\Services\Banking\Import\Support\StatementDateParser;
use App\Services\Banking\Import\Support\SummaryRow;
use Carbon\CarbonImmutable;

/**
 * Parses CSV and Excel statements. The layout varies per bank, so a {@see ColumnMapping}
 * (auto-detected, loaded from a saved profile, or confirmed in the wizard) drives a fully
 * deterministic pass over every row — the AI layer, when enabled, only ever supplies the
 * mapping, never transcribes data.
 *
 * A row whose date or amount can't be read is returned as an {@see UnreadRow}, never
 * imported as a guess. Only rows that can't be transactions (headings, blank notes,
 * balance and total lines) are skipped without one.
 */
final class TabularStatementParser implements StatementParser
{
    public function __construct(
        private readonly RawTabularReader $reader,
        private readonly ColumnMappingDetector $detector,
    ) {}

    public function supports(BankStatementFormat $format): bool
    {
        return $format === BankStatementFormat::Csv || $format === BankStatementFormat::Xlsx;
    }

    public function sniff(string $absolutePath, BankStatementFormat $format, ParseOptions $options = new ParseOptions): StatementProbe
    {
        ['headers' => $headers, 'rows' => $rows] = $this->reader->read($absolutePath, $format);

        $mapping = $headers === [] ? null : $this->detector->detect($headers, $rows, $options->dayFirst);

        return new StatementProbe(
            format: $format,
            needsMapping: $mapping === null,
            headerSignature: RawTabularReader::headerSignature($headers),
            headers: $headers,
            sampleRows: array_slice($rows, 0, 10),
            detectedMapping: $mapping,
            confidence: $mapping !== null ? $this->detector->confidence($headers, $mapping) : null,
        );
    }

    public function parse(string $absolutePath, BankStatementFormat $format, ParseOptions $options): ParsedStatement
    {
        $file = $this->reader->read($absolutePath, $format);
        ['headers' => $headers, 'rows' => $rows] = $file;

        $mapping = $options->mapping
            ?? ($headers === [] ? null : $this->detector->detect($headers, $rows, $options->dayFirst));

        if ($mapping === null || ! $mapping->isComplete()) {
            throw new \RuntimeException(__('A column mapping is required to parse this statement.'));
        }

        // A few rows with an extra filled cell have a stray delimiter, so their
        // values sit under the wrong headings. When most have one, the file just
        // leaves a column without a heading.
        $strayCells = count(array_filter($file['tooWide'])) * 2 < count($rows);

        $amounts = new RowAmounts($mapping, $rows);
        $closing = $this->closingDate($rows, $mapping, $options->dayFirst);
        $transactions = [];
        $unread = [];
        $skipped = 0;

        foreach ($rows as $i => $row) {
            $read = $strayCells && $file['tooWide'][$i]
                ? StatementRowProblem::Columns
                : $this->readRow($row, $mapping, $amounts, $closing);

            if ($read instanceof ParsedTransaction) {
                $transactions[] = $read;
            } elseif ($read instanceof StatementRowProblem) {
                $unread[] = $this->unreadRow($read, $row, $file['numbers'][$i], $mapping);
            } else {
                $skipped++;
            }
        }

        if ($options->creditCard) {
            $transactions = $this->balancesAsBooked($transactions, $mapping);
        }

        [$beginDate, $endDate] = $this->period($transactions);

        $dates = DateFormatGuesser::guess($this->detector->values($rows, [$mapping->dateColumn]), $options->dayFirst);
        $numbers = NumberFormatGuesser::guess($this->detector->values($rows, [...$mapping->amountColumns(), $mapping->balanceColumn]));

        return new ParsedStatement(
            transactions: $transactions,
            beginDate: $beginDate,
            endDate: $endDate,
            endBalanceCents: $this->hasUnreadBalance($rows, $mapping) ? null : $this->closingBalance($transactions),
            meta: [
                'parser' => 'tabular',
                'format' => $format->value,
                'date_format' => $mapping->dateFormat,
                'decimal_separator' => $mapping->decimalSeparator,
                'amount_mode' => $mapping->amountMode,
                'flip_sign' => $mapping->flipSign,
                'direction_column' => $mapping->directionColumn,
                'rows_skipped' => $skipped,
                'ai_used' => false,
            ],
            unreadRows: $unread,
            dateOrderUnclear: $dates['ambiguous'],
            numberFormatUnclear: $numbers['ambiguous'],
            betterMapping: $this->betterMapping($mapping, $unread, $dates['format'], $numbers['decimalSeparator']),
            signUnclear: $this->detector->signIsUnclear($rows, $mapping),
            directionColumn: $this->detector->directionColumn($headers, $rows, $mapping),
            closingDateGuess: $closing === null ? $this->closingDateGuess($rows, $mapping) : null,
        );
    }

    /**
     * The statement's last day, which gives the dates without a year theirs: the one
     * the person entered, or the last full date in the file (a posting date beside
     * the transaction's, say). Null when it isn't needed or nothing tells.
     *
     * @param  list<array<string, ?string>>  $rows
     */
    private function closingDate(array $rows, ColumnMapping $mapping, bool $dayFirst): ?CarbonImmutable
    {
        if ($mapping->closingDate !== null) {
            return StatementDateParser::inFormat($mapping->closingDate, 'Y-m-d');
        }

        if (! $this->lacksYears($rows, $mapping)) {
            return null;
        }

        $last = null;

        foreach (array_keys($rows[0]) as $column) {
            $values = $this->detector->values($rows, [$column]);
            $format = DateFormatGuesser::guess($values, $dayFirst)['format'];
            $dates = array_filter(array_map(static fn (string $value): ?CarbonImmutable => StatementDateParser::parse($value, $format), $values));

            // A stray reference number may read like a date; a column of dates is one.
            if ($dates !== [] && ($column === $mapping->dateColumn || count($dates) * 2 > count($values))) {
                $last = max([...$dates, ...($last !== null ? [$last] : [])]);
            }
        }

        return $last;
    }

    /**
     * @param  list<array<string, ?string>>  $rows
     */
    private function lacksYears(array $rows, ColumnMapping $mapping): bool
    {
        return array_any(
            $this->detector->values($rows, [$mapping->dateColumn]),
            static fn (string $value): bool => StatementDateParser::dayWithoutYear($value) !== null,
        );
    }

    /**
     * The last day of the rows if the statement is the most recent one it can be, to
     * start the question from.
     *
     * @param  list<array<string, ?string>>  $rows
     */
    private function closingDateGuess(array $rows, ColumnMapping $mapping): ?CarbonImmutable
    {
        $today = CarbonImmutable::today();
        $dates = [];

        foreach ($this->detector->values($rows, [$mapping->dateColumn]) as $value) {
            $day = StatementDateParser::dayWithoutYear($value);
            $dates[] = $day !== null ? StatementDateParser::lastBefore($day['month'], $day['day'], $today) : null;
        }

        $dates = array_filter($dates);

        return $dates === [] ? null : max($dates);
    }

    /**
     * The row as a transaction, why it can't be read, or null when it isn't a
     * transaction at all.
     *
     * @param  array<string, ?string>  $row
     */
    private function readRow(array $row, ColumnMapping $mapping, RowAmounts $amounts, ?CarbonImmutable $closing): ParsedTransaction|StatementRowProblem|null
    {
        $dateText = trim((string) ($row[$mapping->dateColumn ?? ''] ?? ''));
        $date = StatementDateParser::parse($dateText, $mapping->dateFormat, $closing);
        $hasAmount = $this->amountText($row, $mapping) !== '';
        $looksDated = $date !== null || StatementDateParser::looksLikeDate($dateText);

        if (! $hasAmount || ! $looksDated) {
            $isNoTransaction = match (true) {
                ! $hasAmount && ! $looksDated => true,
                $dateText === $mapping->dateColumn => true, // the headings again, on a new page
                default => SummaryRow::matches($dateText) || SummaryRow::matches($this->rowDescription($row, $mapping)),
            };

            if ($isNoTransaction) {
                return null;
            }
        }

        $description = $this->rowDescription($row, $mapping);

        if (SummaryRow::isOnlyBalance($description)) {
            return null;
        }

        if ($date === null) {
            return $dateText === '' ? StatementRowProblem::MissingDate : StatementRowProblem::Date;
        }

        if (! $hasAmount) {
            return StatementRowProblem::MissingAmount;
        }

        $amount = $amounts->read($row);

        if ($amount instanceof StatementRowProblem) {
            return $amount;
        }

        $check = $mapping->checkNumberColumn !== null ? ($row[$mapping->checkNumberColumn] ?? null) : null;
        $balance = $mapping->balanceColumn !== null
            ? AmountParser::toCents($row[$mapping->balanceColumn] ?? null, $mapping->decimalSeparator)
            : null;

        // "Total" is a filling station as well: a running balance of its own makes
        // the row a transaction.
        if ($balance === null && SummaryRow::mayBeTotal($description)) {
            return StatementRowProblem::MaybeTotal;
        }

        return new ParsedTransaction(
            date: $date,
            amountCents: $amount,
            description: $description,
            checkNumber: $check !== null ? trim($check) : null,
            balanceCents: $balance,
            raw: $row,
        );
    }

    /**
     * What the file says in the amount column or columns, '' when nothing.
     *
     * @param  array<string, ?string>  $row
     */
    private function amountText(array $row, ColumnMapping $mapping): string
    {
        $texts = array_filter(
            array_map(static fn (string $column): string => trim((string) ($row[$column] ?? '')), $mapping->amountColumns()),
            static fn (string $text): bool => ! AmountParser::isBlank($text),
        );

        return implode(' / ', $texts);
    }

    /**
     * @param  array<string, ?string>  $row
     */
    private function rowDescription(array $row, ColumnMapping $mapping): string
    {
        $parts = [];
        foreach ($mapping->descriptionColumns as $column) {
            $value = $row[$column] ?? null;
            if ($value !== null && trim($value) !== '') {
                $parts[] = trim($value);
            }
        }

        return implode(' — ', $parts);
    }

    /**
     * @param  array<string, ?string>  $row
     */
    private function unreadRow(StatementRowProblem $problem, array $row, int $number, ColumnMapping $mapping): UnreadRow
    {
        return new UnreadRow(
            problem: $problem,
            row: $number,
            date: trim((string) ($row[$mapping->dateColumn ?? ''] ?? '')),
            description: $this->rowDescription($row, $mapping),
            amount: $this->amountText($row, $mapping),
        );
    }

    /**
     * The mapping with the date and number format that fit the file, when the
     * mapping's own (a saved profile's, say) left rows unread. Null when there is
     * nothing better to offer.
     *
     * @param  list<UnreadRow>  $unread
     */
    private function betterMapping(ColumnMapping $mapping, array $unread, string $dateFormat, string $decimalSeparator): ?ColumnMapping
    {
        $datesFit = array_any($unread, static fn (UnreadRow $row): bool => $row->problem === StatementRowProblem::Date
            && StatementDateParser::parse($row->date, $dateFormat) !== null);
        $amountsFit = array_any($unread, static fn (UnreadRow $row): bool => $row->problem === StatementRowProblem::Amount
            && AmountParser::toCents($row->amount, $decimalSeparator) !== null);

        return $datesFit || $amountsFit
            ? $mapping->withFormats(
                $datesFit ? $dateFormat : $mapping->dateFormat,
                $amountsFit ? $decimalSeparator : $mapping->decimalSeparator,
            )
            : null;
    }

    /**
     * A card's running balance is usually what is owed, which rises with each
     * charge. The books carry it the other way round (owed is negative), as the
     * reconciliation does, so it is turned when the amounts show it is needed. One
     * with a DR or CR marker already says which side it is on.
     *
     * @param  list<ParsedTransaction>  $transactions
     * @return list<ParsedTransaction>
     */
    private function balancesAsBooked(array $transactions, ColumnMapping $mapping): array
    {
        $isPlain = static fn (ParsedTransaction $txn): bool => $txn->balanceCents !== null
            && ! AmountParser::isMarked($txn->raw[$mapping->balanceColumn] ?? null);

        $pairs = array_map(
            static fn (ParsedTransaction $txn): array => ['amount' => $txn->amountCents, 'balance' => (int) $txn->balanceCents],
            array_values(array_filter($transactions, $isPlain)),
        );

        if (RunningBalance::direction($pairs, $this->newestFirst($transactions)) !== RunningBalance::AGAINST_AMOUNTS) {
            return $transactions;
        }

        return array_map(
            static fn (ParsedTransaction $txn): ParsedTransaction => $isPlain($txn) ? $txn->withBalance(-(int) $txn->balanceCents) : $txn,
            $transactions,
        );
    }

    /**
     * @param  list<ParsedTransaction>  $transactions
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function period(array $transactions): array
    {
        $begin = null;
        $end = null;

        foreach ($transactions as $txn) {
            $begin = $begin === null || $txn->date->lessThan($begin) ? $txn->date : $begin;
            $end = $end === null || $txn->date->greaterThan($end) ? $txn->date : $end;
        }

        return [$begin, $end];
    }

    /**
     * Whether a balance in the file can't be read: the closing balance is then
     * left for the person to enter rather than taken from an earlier row.
     *
     * @param  list<array<string, ?string>>  $rows
     */
    private function hasUnreadBalance(array $rows, ColumnMapping $mapping): bool
    {
        return array_any(
            $this->detector->values($rows, [$mapping->balanceColumn]),
            static fn (string $value): bool => ! AmountParser::isBlank($value)
                && AmountParser::toCents($value, $mapping->decimalSeparator) === null,
        );
    }

    /**
     * The balance after the latest transaction. Rows of the same day keep the
     * file's order, oldest or newest first.
     *
     * @param  list<ParsedTransaction>  $transactions
     */
    private function closingBalance(array $transactions): ?int
    {
        $latest = null;
        $balance = null;

        foreach ($this->newestFirst($transactions) === true ? array_reverse($transactions) : $transactions as $txn) {
            if ($latest === null || $txn->date->greaterThanOrEqualTo($latest)) {
                $latest = $txn->date;
                $balance = $txn->balanceCents ?? $balance;
            }
        }

        return $balance;
    }

    /**
     * @param  list<ParsedTransaction>  $transactions
     */
    private function newestFirst(array $transactions): ?bool
    {
        if ($transactions === []) {
            return null;
        }

        $first = $transactions[0]->date;
        $last = $transactions[count($transactions) - 1]->date;

        return $first->equalTo($last) ? null : $first->greaterThan($last);
    }
}
