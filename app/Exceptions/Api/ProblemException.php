<?php

namespace App\Exceptions\Api;

use App\Support\Api\ProblemType;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * An /api/v1 refusal with a known problem type and an author-written,
 * client-safe detail (e.g. "Invoice is already voided."). Rendered by the
 * API's exception handler through ProblemResponse.
 */
class ProblemException extends HttpException
{
    /**
     * @param  array<string, mixed>  $extensions
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly ProblemType $problemType,
        string $detail,
        public readonly array $extensions = [],
        array $headers = [],
        ?int $status = null,
    ) {
        parent::__construct($status ?? $problemType->status(), $detail, null, $headers);
    }
}
