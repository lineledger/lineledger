<?php

namespace App\Support\Api\Batch;

use Symfony\Component\HttpFoundation\Response;

/**
 * What one operation of a batch answered, cut down to what the batch repeats:
 * its status, the headers a client acts on, and its body as the text it was.
 *
 * The response itself is let go as soon as the operation ends. A JSON
 * response keeps what it was built from (a paginator and its models), which
 * for one page of invoices is twenty times the size of the page: fifty such
 * operations held to the end would not fit in memory.
 */
final readonly class BatchResult
{
    /** An operation's response headers that its entry repeats. */
    public const array HEADERS = ['ETag', 'Retry-After', 'Idempotent-Replayed', 'Deprecation', 'Link'];

    /**
     * @param  array<string, string>  $headers
     * @param  bool  $ran  false when the operation was never started
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $content,
        public bool $ran = true,
    ) {}

    public static function of(Response $response, bool $ran = true): self
    {
        $headers = [];

        foreach (self::HEADERS as $name) {
            if ($response->headers->has($name)) {
                $headers[$name] = (string) $response->headers->get($name);
            }
        }

        return new self($response->getStatusCode(), $headers, (string) $response->getContent(), $ran);
    }

    /**
     * The operation's entry in the batch's `data`.
     *
     * The body is spliced in as the text the operation sent, not decoded and
     * encoded again, so it is byte for byte what a call of its own returns
     * and costs no second copy in memory. Every /api/v1 response is JSON;
     * anything else that turns up goes in as a string, and no body (a 204)
     * as null.
     */
    public function toJson(): string
    {
        $body = match (true) {
            $this->content === '' => 'null',
            json_validate($this->content) => $this->content,
            default => (string) json_encode(mb_scrub($this->content, 'UTF-8'), JSON_INVALID_UTF8_SUBSTITUTE),
        };

        return '{"status":'.$this->status.',"headers":'.json_encode((object) $this->headers).',"body":'.$body.'}';
    }
}
