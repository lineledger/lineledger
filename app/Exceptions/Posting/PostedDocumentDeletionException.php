<?php

namespace App\Exceptions\Posting;

use App\Contracts\ClientSafeException;
use App\Enums\DeletableDocumentType;
use App\Support\Api\ProblemType;
use App\Support\Reporting\SourceLinkResolver;
use App\Support\Text\RecordLabel;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class PostedDocumentDeletionException extends RuntimeException implements ClientSafeException
{
    public static function for(Model $document): self
    {
        $type = DeletableDocumentType::forModel($document)?->label() ?? SourceLinkResolver::typeLabel($document::class);

        return new self(__(':document is posted to the general ledger and cannot be deleted; void it instead.', [
            'document' => trim($type.' '.RecordLabel::number($document)),
        ]));
    }

    public function clientSafeMessage(): string
    {
        return __('This document is posted to the ledger and cannot be deleted; void it instead so the audit trail stays intact.');
    }

    public function problemType(): ProblemType
    {
        return ProblemType::PostedDocumentNotDeletable;
    }
}
