<?php

namespace App\Exceptions\Posting;

use App\Contracts\ClientSafeException;
use App\Support\Api\ProblemType;
use App\Support\Locales;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class PostedDocumentDeletionException extends RuntimeException implements ClientSafeException
{
    public static function for(Model $document): self
    {
        $type = Locales::name(class_basename($document));

        return new self(__(':type #:id is posted to the general ledger and cannot be deleted; void it instead.', ['type' => $type, 'id' => $document->getKey()]));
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
