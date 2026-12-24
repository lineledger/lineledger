<?php

namespace App\Exceptions\Posting;

use App\Contracts\ClientSafeException;
use App\Support\Api\ProblemType;
use RuntimeException;

class UnbalancedJournalException extends RuntimeException implements ClientSafeException
{
    public static function from(int $debits, int $credits): self
    {
        $diff = abs($debits - $credits) / 100;

        return new self(__('Journal entry is out of balance by :diff (debits: :debitsc, credits: :creditsc)', ['diff' => $diff, 'debits' => $debits, 'credits' => $credits]));
    }

    public function clientSafeMessage(): string
    {
        return __('The journal entry does not balance.');
    }

    public function problemType(): ProblemType
    {
        return ProblemType::UnbalancedEntry;
    }
}
