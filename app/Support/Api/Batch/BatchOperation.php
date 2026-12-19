<?php

namespace App\Support\Api\Batch;

/**
 * One operation of a POST /api/v1/batch, as the envelope gave it.
 */
final readonly class BatchOperation
{
    /**
     * @param  string  $method  GET, POST, PUT, PATCH or DELETE
     * @param  string  $path  relative to /api/v1, starting with a slash; may carry a query string
     * @param  string|null  $content  the JSON body, or null when the operation sends none
     * @param  string|null  $idempotencyKey  sent as the operation's Idempotency-Key
     * @param  string|null  $ifMatch  sent as the operation's If-Match
     */
    public function __construct(
        public string $method,
        public string $path,
        public ?string $content = null,
        public ?string $idempotencyKey = null,
        public ?string $ifMatch = null,
    ) {}
}
