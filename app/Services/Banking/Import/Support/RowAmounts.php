<?php

namespace App\Services\Banking\Import\Support;

use App\Enums\StatementRowProblem;
use App\Services\Banking\Import\DTO\ColumnMapping;

/**
 * Reads the signed amount of each row of a CSV or Excel statement, the way its
 * {@see ColumnMapping} says: positive is money into the account.
 */
final readonly class RowAmounts
{
    /**
     * How many of the amounts beside each direction are plain, and how many have a
     * minus. Empty when no column says debit or credit.
     *
     * @var array<int, array{1: int, -1: int}>
     */
    public array $signs;

    /**
     * @param  list<array<string, ?string>>  $rows  the whole file
     */
    public function __construct(private ColumnMapping $mapping, array $rows)
    {
        $this->signs = $mapping->directionColumn === null ? [] : $this->countSigns($rows);
    }

    /**
     * The amount, or why it can't be read.
     *
     * @param  array<string, ?string>  $row
     */
    public function read(array $row): int|StatementRowProblem
    {
        if ($this->mapping->amountMode === 'debit_credit') {
            $out = $this->side($row, $this->mapping->debitColumn);
            $in = $this->side($row, $this->mapping->creditColumn);

            // Reading one side when the other can't be read would book half of the
            // row. A statement's "credit" is money in, a debit to the bank account.
            return $out === null || $in === null ? StatementRowProblem::Amount : abs($in) - abs($out);
        }

        $value = $row[$this->mapping->amountColumn ?? ''] ?? null;
        $amount = AmountParser::toCents($value, $this->mapping->decimalSeparator);

        if ($amount === null) {
            return StatementRowProblem::Amount;
        }

        // "45.00CR" is a credit whatever the plain numbers around it mean.
        if ($amount === 0 || AmountParser::isMarked($value)) {
            return $amount;
        }

        if ($this->mapping->directionColumn === null) {
            return $this->mapping->flipSign ? -$amount : $amount;
        }

        $direction = MoneyDirection::of($row[$this->mapping->directionColumn ?? ''] ?? null);

        if ($direction === null) {
            return StatementRowProblem::Direction;
        }

        // Debits print without a minus in most such files, with one in others. A
        // row the other way round from the rest of its kind is a reversal.
        $usualSign = $this->signs[$direction][-1] > $this->signs[$direction][1] ? -1 : 1;

        return $direction * $usualSign * $amount;
    }

    /**
     * @param  list<array<string, ?string>>  $rows
     * @return array<int, array{1: int, -1: int}>
     */
    private function countSigns(array $rows): array
    {
        $signs = [MoneyDirection::IN => [1 => 0, -1 => 0], MoneyDirection::OUT => [1 => 0, -1 => 0]];

        foreach ($rows as $row) {
            $value = $row[$this->mapping->amountColumn ?? ''] ?? null;
            $amount = AmountParser::isMarked($value) ? 0 : (int) AmountParser::toCents($value, $this->mapping->decimalSeparator);
            $direction = MoneyDirection::of($row[$this->mapping->directionColumn ?? ''] ?? null);

            if ($amount !== 0 && $direction !== null) {
                $signs[$direction][$amount <=> 0]++;
            }
        }

        return $signs;
    }

    /**
     * One side of a debit/credit pair: 0 when its cell is blank, null when it
     * can't be read.
     *
     * @param  array<string, ?string>  $row
     */
    private function side(array $row, ?string $column): ?int
    {
        $value = $column !== null ? ($row[$column] ?? null) : null;

        return AmountParser::isBlank($value) ? 0 : AmountParser::toCents($value, $this->mapping->decimalSeparator);
    }
}
