<?php

namespace App\Exceptions\Posting;

use App\Contracts\ClientSafeException;
use App\Models\JournalEntry;
use App\Support\Api\ProblemType;
use RuntimeException;

class AlreadyPostedException extends RuntimeException implements ClientSafeException
{
    public static function for(int $entryId): self
    {
        $entryNo = JournalEntry::withoutGlobalScopes()->whereKey($entryId)->value('entry_no');

        return new self(__('Journal entry :no is already posted; corrections must be made via void/reverse.', ['no' => (string) $entryNo]));
    }

    public function clientSafeMessage(): string
    {
        return __('This document is already posted; corrections must be made via void or reverse.');
    }

    public function problemType(): ProblemType
    {
        return ProblemType::AlreadyPosted;
    }
}
