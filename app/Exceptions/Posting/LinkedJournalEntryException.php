<?php

namespace App\Exceptions\Posting;

use App\Contracts\ClientSafeException;
use App\Models\JournalEntry;
use App\Support\Api\ProblemType;
use App\Support\Reporting\SourceLinkResolver;
use RuntimeException;

/**
 * Guards a journal entry the general journal does not manage from being
 * changed there. Entries with a non-null source_type are owned by another
 * document (Deposit, Invoice, Bill, …) which keeps its own state in sync, and
 * the reversing entry a void wrote belongs to that void; editing either here
 * would desync the record. Manual entries are exempt (see
 * JournalEntry::isManualEntry()).
 */
class LinkedJournalEntryException extends RuntimeException implements ClientSafeException
{
    public static function for(JournalEntry $entry): self
    {
        if ($entry->source_type === null && $entry->isVoidReversal()) {
            return new self(__('This entry reverses voided entry :no and belongs to that void, so it can\'t be changed from the general journal.', [
                'no' => (string) $entry->reverses?->entry_no,
            ]));
        }

        $source = SourceLinkResolver::typeLabel($entry->source_type);

        return new self(
            __('This entry is managed by :source and can\'t be edited from the general journal; edit it from that record instead.', ['source' => $source])
        );
    }

    public function clientSafeMessage(): string
    {
        return $this->getMessage();
    }

    public function problemType(): ProblemType
    {
        return ProblemType::LinkedJournalEntry;
    }
}
