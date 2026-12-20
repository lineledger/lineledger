<?php

namespace App\Http\Middleware;

use App\Models\ApiIdempotencyKey;
use App\Models\CompanyApiKey;
use App\Support\Api\IdempotencyClaims;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use App\Support\Api\RecordMetadata;
use App\Support\Api\WriteCollision;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * `Idempotency-Key` on API POSTs (creates and actions): a retry of a request
 * that already ran gets the stored response back instead of running again.
 *
 *  1. The key (1–255 visible ASCII characters, compared exactly, upper and
 *     lower case included) is claimed for the calling API key with an
 *     `in_progress` row inserted on its own, so the unique index settles a race
 *     between two connections.
 *  2. The request runs. Its write transaction stamps the claim's
 *     `committed_at` as its last step (IdempotencyClaims::markCommitted() in
 *     ApiController::posting(), and this middleware's own transaction around a
 *     create), so the stamp commits or rolls back with the document.
 *  3. The response is stored and the claim marked `completed`, unless it is
 *     transient (412, 423, 429, 5xx): then an uncommitted claim is deleted so
 *     the retry runs again.
 *
 * A key seen again: same request (method, path, query and body) and completed
 * → the stored response with `Idempotent-Replayed: true`; another request →
 * 422 idempotency-key-reused; still running → 409
 * idempotency-request-in-progress with Retry-After: 1. A claim stuck in
 * progress (the process died) is released after STALE_AFTER_MINUTES only if
 * its write never committed; one whose write committed is never re-run and
 * keeps answering 409 until it expires, rather than risk a duplicate.
 *
 * Runs after api.ability and before api.edit_lock, so a replay is answered
 * even while someone is editing the record, and never bumps its edit version.
 */
class HandleIdempotencyKey
{
    public const string HEADER = 'Idempotency-Key';

    public const int TTL_HOURS = 24;

    public const int STALE_AFTER_MINUTES = 5;

    /** Marks a stored response body that was encrypted (IdempotencyClaims::seal()). */
    private const string SEALED_PREFIX = 'sealed:';

    /** Response headers a replay repeats. */
    private const array REPLAYED_HEADERS = ['Content-Type', 'Location', 'ETag', 'Last-Modified', 'Deprecation', 'Link'];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->headers->get(self::HEADER);

        if ($key === null) {
            return $this->run($request, $next);
        }

        if (preg_match('/^[\x21-\x7E]{1,255}$/', $key) !== 1) {
            $message = 'The Idempotency-Key header must be 1 to 255 visible ASCII characters.';

            return ProblemResponse::make(ProblemType::ValidationFailed, $message, ['errors' => [self::HEADER => [$message]]], request: $request);
        }

        $claim = $this->claim($request, $key);

        if ($claim instanceof Response) {
            return $claim;
        }

        $request->attributes->set(IdempotencyClaims::CLAIM, $claim->id);

        try {
            $response = $this->run($request, $next);
        } catch (Throwable $e) {
            // The routing pipeline answers for whatever the request throws, so
            // this is the transaction around a create failing to begin (it waits
            // its turn there) or to commit. Like any 5xx: the retry runs, unless
            // the write did commit.
            $this->release($claim);

            throw $e;
        }

        $this->finish($claim, $response, $request->attributes->get(IdempotencyClaims::SEALED) === true);

        return $response;
    }

    /**
     * Run the request. A create runs inside one transaction here, so whatever
     * path the controller takes, its write and the claim's stamp commit
     * together. It begins, like every API write's, with the organization's lock
     * (OrganizationWriteLock); the claim was made before it, in no transaction.
     * Actions are not wrapped: they pass api.edit_lock, which must not run
     * inside a transaction, and stamp from ApiController::posting().
     *
     * @param  Closure(Request): (Response)  $next
     */
    private function run(Request $request, Closure $next): Response
    {
        $response = $request->route()?->getActionMethod() === 'store'
            ? $this->runInTransaction($request, $next)
            : $next($request);

        if ($response->isSuccessful() && ! $request->attributes->get(IdempotencyClaims::COMMITTED, false)) {
            IdempotencyClaims::recordUnstamped($request);
        }

        return $response;
    }

    /**
     * A failed create is answered, not thrown: the routing pipeline has made a
     * response of its exception by the time it gets here. Whatever it wrote is
     * gone already, rolled back by the transaction inside this one, so there
     * is usually nothing left to undo and this one just ends. Not after a
     * deadlock: the database has then thrown away this transaction with the
     * other, and ending it as if it still stood could itself fail. So the
     * collision is thrown again here, to roll it back.
     *
     * @param  Closure(Request): (Response)  $next
     */
    private function runInTransaction(Request $request, Closure $next): Response
    {
        $collided = null;

        try {
            return DB::transaction(function () use ($request, $next, &$collided): Response {
                $response = $next($request);

                if ($response->isSuccessful()) {
                    IdempotencyClaims::markCommitted($request);
                }

                $cause = $response->exception ?? null;

                if ($cause instanceof Throwable && WriteCollision::caused($cause)) {
                    $collided = $response;

                    throw $cause;
                }

                return $response;
            });
        } catch (Throwable $e) {
            return $collided ?? throw $e;
        }
    }

    /**
     * Claim the key, or answer from an earlier claim of it.
     */
    private function claim(Request $request, string $key): ApiIdempotencyKey|Response
    {
        /** @var CompanyApiKey $apiKey */
        $apiKey = app('current_api_key');
        $fingerprint = self::fingerprint($request);

        // Twice at most: a second pass follows deleting an expired or stale claim.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $now = now();

            $inserted = ApiIdempotencyKey::query()->insertOrIgnore([
                'company_id' => $apiKey->company_id,
                'company_api_key_id' => $apiKey->id,
                'key' => $key,
                'fingerprint' => $fingerprint,
                'method' => $request->method(),
                'path' => mb_substr($request->getPathInfo(), 0, 2048),
                'status' => ApiIdempotencyKey::IN_PROGRESS,
                'expires_at' => $now->copy()->addHours(self::TTL_HOURS),
                'created_at' => $now,
                'updated_at' => $now,
            ]) === 1;

            $existing = ApiIdempotencyKey::query()
                ->where('company_api_key_id', $apiKey->id)
                ->where('key', $key)
                ->first();

            if ($existing === null) {
                continue;
            }

            if ($inserted) {
                return $existing;
            }

            if ($existing->expires_at->isPast()) {
                $existing->delete();

                continue;
            }

            if (! hash_equals($existing->fingerprint, $fingerprint)) {
                return ProblemResponse::make(
                    ProblemType::IdempotencyKeyReused,
                    'This Idempotency-Key was already used for a different request. Use a new key for a new request.',
                    request: $request,
                );
            }

            if ($existing->status === ApiIdempotencyKey::COMPLETED) {
                return $this->replay($existing);
            }

            if ($existing->committed_at === null && $existing->created_at->lt($now->copy()->subMinutes(self::STALE_AFTER_MINUTES))) {
                ApiIdempotencyKey::query()->whereKey($existing->id)
                    ->where('status', ApiIdempotencyKey::IN_PROGRESS)
                    ->whereNull('committed_at')
                    ->delete();

                continue;
            }

            return ProblemResponse::make(
                ProblemType::IdempotencyRequestInProgress,
                'A request with this Idempotency-Key is still being processed. Retry it shortly.',
                headers: ['Retry-After' => '1'],
                request: $request,
            );
        }

        return ProblemResponse::make(
            ProblemType::IdempotencyRequestInProgress,
            'A request with this Idempotency-Key is still being processed. Retry it shortly.',
            headers: ['Retry-After' => '1'],
            request: $request,
        );
    }

    private function finish(ApiIdempotencyKey $claim, Response $response, bool $sealed = false): void
    {
        $claim->refresh();
        $status = $response->getStatusCode();
        $transient = in_array($status, [Response::HTTP_PRECONDITION_FAILED, Response::HTTP_LOCKED, Response::HTTP_TOO_MANY_REQUESTS], true)
            || $status >= 500;
        $replayable = ! $response instanceof StreamedResponse && ! $response instanceof BinaryFileResponse;

        if ($transient || ! $replayable) {
            $this->release($claim);

            return;
        }

        $headers = [];
        foreach (self::REPLAYED_HEADERS as $name) {
            if ($response->headers->has($name)) {
                $headers[$name] = (string) $response->headers->get($name);
            }
        }

        $claim->forceFill([
            'status' => ApiIdempotencyKey::COMPLETED,
            'response_status' => $status,
            'response_headers' => $headers,
            // A response that shows a secret once is kept encrypted, so the
            // secret isn't readable in this table while the retry window lasts.
            'response_body' => $sealed
                ? self::SEALED_PREFIX.Crypt::encryptString((string) $response->getContent())
                : (string) $response->getContent(),
        ])->save();
    }

    /**
     * Let the key be used again. A write that committed is never run twice:
     * its claim stays in progress (409) until it expires.
     */
    private function release(ApiIdempotencyKey $claim): void
    {
        ApiIdempotencyKey::query()->whereKey($claim->id)->whereNull('committed_at')->delete();
    }

    private function replay(ApiIdempotencyKey $claim): Response
    {
        $body = (string) $claim->response_body;

        if (str_starts_with($body, self::SEALED_PREFIX)) {
            $body = Crypt::decryptString(substr($body, strlen(self::SEALED_PREFIX)));
        }

        return new Response(
            $body,
            (int) $claim->response_status,
            ($claim->response_headers ?? []) + ['Idempotent-Replayed' => 'true'],
        );
    }

    /**
     * What makes two requests "the same": method, path, query and body, with
     * object keys sorted so key order doesn't matter.
     *
     * The body is the parsed input, trimmed and with empty strings made null,
     * which is also what the write is given. `metadata` alone is stored as it
     * was sent, so it counts as it was sent too: otherwise a key used again
     * with a different map would be answered with the first one's response. A
     * body without it hashes as it did before metadata existed, so a claim
     * made before an upgrade still matches its retry.
     */
    public static function fingerprint(Request $request): string
    {
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        $metadata = RecordMetadata::canonical($request);

        return hash('sha256', implode("\n", [
            strtoupper($request->method()),
            $request->getPathInfo(),
            json_encode(self::canonical($request->query->all()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            json_encode(self::canonical($body), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ...($metadata === null ? [] : [$metadata]),
        ]));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::canonical(...), $value);

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
