<?php

namespace App\Support\Api\Batch;

use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Http\Request;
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
     * The same result without an answer too large for a batch to hold
     * (BatchRunner::responseBudgetMegabytes()). The operation has run, so what
     * it did is still reported:
     *
     *  - a write that went through keeps its status and headers, and its body
     *    is cut down to the id of the record: shaped like the answer it stands
     *    in for, never like a problem, or a client could take the write for a
     *    failure and send it again;
     *  - a read changed nothing and is worth nothing without its answer, so it
     *    becomes a 422 response-too-large problem;
     *  - a refusal (a 422 with a very long list of errors) keeps its status
     *    and headers, with the same problem for a body.
     *
     * It depends on the operation's answer alone, never on its place in the
     * batch or on what the others answered, so an operation replayed by its
     * idempotency key is cut down the same way, and the stored answer is
     * there in full for a request of its own.
     *
     * @param  bool  $read  whether the operation was a GET
     * @param  int  $megabytes  the limit it went over
     */
    public function withoutItsAnswer(bool $read, int $megabytes, Request $request): self
    {
        if (! $read && $this->status < 400) {
            // No dearer than the operation was: AddEntityTag has already
            // decoded this body once, with the response still in memory.
            $answer = json_decode($this->content, true);
            $id = is_array($answer) && is_array($answer['data'] ?? null) ? ($answer['data']['id'] ?? null) : null;

            return new self($this->status, $this->headers, (string) json_encode([
                'data' => $id === null ? null : ['id' => $id],
                'meta' => [
                    'response_too_large' => true,
                    'message' => "This operation went through, but its answer is over the {$megabytes} MB a batch can hold, so it is left out. Don't send the operation again as a new one: read the record in a request of its own.",
                ],
            ], JSON_UNESCAPED_SLASHES), $this->ran);
        }

        $problem = ProblemResponse::make(
            ProblemType::ResponseTooLarge,
            $this->status < 400
                ? "The answer to this operation is over the {$megabytes} MB a batch can hold, so it is left out. Send it as a request of its own, or ask for less at a time (per_page)."
                : "This operation answered {$this->status}. The rest of what it answered is over the {$megabytes} MB a batch can hold, so it is left out. Send the operation as a request of its own to read it.",
            status: $this->status < 400 ? null : $this->status,
            request: $request,
        );

        return new self($problem->getStatusCode(), $this->status < 400 ? [] : $this->headers, (string) $problem->getContent(), $this->ran);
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
