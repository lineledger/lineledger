<?php

namespace App\Services\Banking\Import;

use App\Enums\StatementLineMatchStatus;
use App\Models\BankStatementLine;

/**
 * One transaction an account's other statements brought in: the line of it, or
 * the lines when two statements ended up with the same entry in the books.
 */
final readonly class KnownTransaction
{
    /**
     * @param  int|null  $entryId  its entry in the books, when a line was matched to one or added
     * @param  int|null  $journalLineId  that entry's line on the bank account
     * @param  non-empty-list<BankStatementLine>  $lines
     */
    public function __construct(
        public ?int $entryId,
        public ?int $journalLineId,
        public array $lines,
    ) {}

    /** Nobody wanted it in the books, so it can't stand for a line that should be. */
    public function wasSkipped(): bool
    {
        foreach ($this->lines as $line) {
            if ($line->match_status !== StatementLineMatchStatus::Ignored) {
                return false;
            }
        }

        return true;
    }
}
