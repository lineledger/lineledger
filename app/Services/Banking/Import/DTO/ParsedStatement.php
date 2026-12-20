<?php

namespace App\Services\Banking\Import\DTO;

use Carbon\CarbonImmutable;

/**
 * The result of parsing a statement file: the normalized transactions plus any
 * statement-level metadata the format provided (period, opening/closing balance).
 */
final readonly class ParsedStatement
{
    /**
     * @param  list<ParsedTransaction>  $transactions
     * @param  array<string, mixed>  $meta  parser diagnostics (date format, sign, ai_used, skipped rows…)
     * @param  list<UnreadRow>  $unreadRows  rows left out because their date or amount can't be read
     * @param  bool  $dateOrderUnclear  every date could be read day first or month first
     * @param  bool  $numberFormatUnclear  every amount could be read with either decimal separator
     * @param  bool  $signUnclear  the amounts and the running balance, or the debit and credit words, contradict each other
     * @param  string|null  $directionColumn  a column that says debit or credit, when the mapping doesn't use it and the amounts don't show it
     * @param  CarbonImmutable|null  $closingDateGuess  set when the dates have no year and nothing in the file tells which it is: the last day they would have if the statement is a recent one
     * @param  ColumnMapping|null  $betterMapping  the same columns in the date and number format that fit this file, when the mapping's own leave rows unread
     */
    public function __construct(
        public array $transactions,
        public ?CarbonImmutable $beginDate = null,
        public ?CarbonImmutable $endDate = null,
        public ?int $beginBalanceCents = null,
        public ?int $endBalanceCents = null,
        public ?string $currency = null,
        public array $meta = [],
        public array $unreadRows = [],
        public bool $dateOrderUnclear = false,
        public bool $numberFormatUnclear = false,
        public ?ColumnMapping $betterMapping = null,
        public bool $signUnclear = false,
        public ?string $directionColumn = null,
        public ?CarbonImmutable $closingDateGuess = null,
    ) {}

    public function count(): int
    {
        return count($this->transactions);
    }
}
