<?php

namespace App\Services\Banking\Import\DTO;

use App\Enums\StatementRowProblem;

/**
 * A row of the file that looks like a transaction but couldn't be read, with
 * what the file says in it. It is shown to the person, never imported as a guess.
 */
final readonly class UnreadRow
{
    public function __construct(
        public StatementRowProblem $problem,
        public ?int $row = null,
        public string $date = '',
        public string $description = '',
        public string $amount = '',
    ) {}

    /**
     * @return array{problem: string, row: ?int, date: string, description: string, amount: string}
     */
    public function toArray(): array
    {
        return [
            'problem' => $this->problem->value,
            'row' => $this->row,
            'date' => mb_substr($this->date, 0, 60),
            'description' => mb_substr($this->description, 0, 200),
            'amount' => mb_substr($this->amount, 0, 60),
        ];
    }
}
