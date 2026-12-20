<?php

namespace App\Exceptions\Posting;

use App\Contracts\ClientSafeException;
use App\Support\Api\ProblemType;
use RuntimeException;

class AlreadyPostedException extends RuntimeException implements ClientSafeException
{
    public static function for(int $entryId): self
    {
        return new self(__('Journal entry #:id is already posted; corrections must be made via void/reverse.', ['id' => $entryId]));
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
