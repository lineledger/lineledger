<?php

namespace App\Exceptions\Posting;

use App\Contracts\ClientSafeException;
use App\Support\Api\ProblemType;
use RuntimeException;

/**
 * A caller-fixable guard hit while building/posting a document (e.g. "no lines",
 * "transfer needs two accounts"). Its message is authored and free of internal
 * identifiers, so it is surfaced to API clients verbatim — unlike a bare
 * RuntimeException, which the API treats as internal and returns generically.
 *
 * Most guards are `posting-rejected` problems; a document with no lines, or a
 * total it can't be posted with, is the more specific `zero-total`
 * (zeroTotal()), and one voided by somebody else in the meantime
 * `already-voided` (alreadyVoided()).
 */
class PostingValidationException extends RuntimeException implements ClientSafeException
{
    private ProblemType $problemType = ProblemType::PostingRejected;

    /**
     * The document has nothing on it, or adds up to a total it can't be posted
     * with: zero, or below zero on an invoice or a sales receipt, which do post
     * at 0.00.
     */
    public static function zeroTotal(string $message): self
    {
        $exception = new self($message);
        $exception->problemType = ProblemType::ZeroTotal;

        return $exception;
    }

    /**
     * Somebody else voided the document after this request read it: the same
     * answer as for one that was already voided when the request came in.
     */
    public static function alreadyVoided(string $message): self
    {
        $exception = new self($message);
        $exception->problemType = ProblemType::AlreadyVoided;

        return $exception;
    }

    public function clientSafeMessage(): string
    {
        return $this->getMessage();
    }

    public function problemType(): ProblemType
    {
        return $this->problemType;
    }
}
