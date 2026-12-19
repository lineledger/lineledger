<?php

namespace App\Http\Requests\Api\V1;

use App\Exceptions\Api\ProblemException;
use App\Http\Middleware\HandleIdempotencyKey;
use App\Rules\BatchOperationPath;
use App\Support\Api\Batch\BatchAllowance;
use App\Support\Api\Batch\BatchOperation;
use App\Support\Api\Batch\BatchOperationRequest;
use App\Support\Api\ProblemType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The envelope of POST /api/v1/batch. Only the envelope is checked here: each
 * operation's body is validated by its own route when it runs, and its
 * refusal is that operation's answer, not the batch's.
 */
class BatchRequest extends FormRequest
{
    public const array METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /** What an operation may carry. Anything else is refused, so a misspelt idempotency_key can't be silently dropped. */
    private const array FIELDS = ['method', 'path', 'body', 'idempotency_key', 'if_match'];

    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * The operations as the JSON gave them, before the global middleware
     * trimmed strings and turned empty ones into null; see sent().
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $sent = null;

    public function authorize(): bool
    {
        return app()->bound('current_api_key');
    }

    /**
     * The most kilobytes of JSON a batch may be sent as.
     */
    public static function maxKilobytes(): int
    {
        return max(1, (int) config('api.batch.max_request_kb', 512));
    }

    /**
     * A batch reached from inside a batch is refused whatever its path looked
     * like. BatchOperationPath already turns `/batch` away when the envelope
     * is validated; this is the same rule where it can't be worked around.
     *
     * A batch sent as more JSON than the limit is refused here too, on its raw
     * length, before any of it is looked at. What was sent stays in memory for
     * as long as the batch runs, parsed several times over, and JSON made of
     * small arrays takes fifty times its length each time: without a limit,
     * the operations could run PHP out of memory after some had been saved.
     */
    protected function prepareForValidation(): void
    {
        if (BatchOperationRequest::isOperation($this)) {
            throw new ProblemException(ProblemType::ValidationFailed, 'A batch can\'t contain another batch.');
        }

        // The content is empty for a multipart form, which PHP parses itself.
        $bytes = max(strlen($this->getContent()), (int) $this->server('CONTENT_LENGTH'));

        if ($bytes > self::maxKilobytes() * 1024) {
            $message = sprintf('A batch can be at most %d KB, and this one is %d KB. Nothing was run. Split it into smaller batches.', self::maxKilobytes(), (int) ceil($bytes / 1024));

            throw new ProblemException(ProblemType::ValidationFailed, $message, ['errors' => ['operations' => [$message]]]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'operations' => ['required', 'array', 'list', 'max:'.BatchAllowance::maxOperations()],
            'operations.*' => ['array'],
            'operations.*.method' => ['required', 'string', Rule::in(self::METHODS)],
            'operations.*.path' => ['required', 'string', 'max:2048', new BatchOperationPath],
            'operations.*.body' => ['nullable', 'array', 'prohibited_if:operations.*.method,GET'],
            'operations.*.idempotency_key' => ['nullable', 'string'],
            'operations.*.if_match' => ['nullable', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $max = BatchAllowance::maxOperations();

        return [
            'operations.required' => 'Send at least one operation in operations.',
            'operations.max' => sprintf('A batch takes at most %d %s. Send the rest in another batch.', $max, $max === 1 ? 'operation' : 'operations'),
            'operations.*.array' => 'Each operation must be an object with a method and a path.',
            'operations.*.method.in' => 'The method must be one of '.implode(', ', self::METHODS).', in capitals.',
            'operations.*.body.array' => 'The body must be a JSON object.',
            'operations.*.body.prohibited_if' => 'A GET operation takes no body. Put its parameters in the path\'s query string.',
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                // The batch as a whole is not replayable: its operations are,
                // one by one, and a retried batch replays those that ran.
                if ($this->headers->has(HandleIdempotencyKey::HEADER)) {
                    $validator->errors()->add(HandleIdempotencyKey::HEADER, 'POST /batch doesn\'t take an Idempotency-Key header. Give each operation its own idempotency_key instead.');
                }

                // Nothing below can tell what was sent, so nothing may run.
                if ($this->isUnreadable()) {
                    $validator->errors()->add('operations', 'A name in this batch starts with a null character (\\u0000), so the batch can\'t be read. Nothing was run. Take that name out and send the batch again.');

                    return;
                }

                $operations = $this->input('operations');

                foreach (is_array($operations) ? $operations : [] as $index => $operation) {
                    if (! is_array($operation)) {
                        continue;
                    }

                    foreach (array_diff(array_keys($operation), self::FIELDS) as $unknown) {
                        $validator->errors()->add("operations.{$index}.{$unknown}", 'An operation takes '.implode(', ', self::FIELDS).' and nothing else.');
                    }

                    // `[]` and `{}` are the same empty array once parsed; only
                    // the JSON itself says which one was sent.
                    $raw = $this->sent()[$index] ?? null;
                    $body = $operation['body'] ?? null;
                    $isList = is_object($raw) && property_exists($raw, 'body')
                        ? is_array($raw->body)
                        : is_array($body) && $body !== [] && array_is_list($body);

                    if ($isList && ! $validator->errors()->has("operations.{$index}.body")) {
                        $validator->errors()->add("operations.{$index}.body", 'The body must be a JSON object.');
                    }
                }
            },
        ];
    }

    /**
     * The operations, in the order sent.
     *
     * Each body, idempotency_key and if_match is taken from the JSON as it
     * arrived rather than from the parsed input, so the operation's own
     * request carries what a separate call would have: an empty object stays
     * an object, trimming and empty-string handling are left to that
     * request's middleware, and an empty if_match or idempotency_key is still
     * sent, to be refused there (412, 422) as an empty header is. The parsed
     * input has already lost it: the batch's own middleware made it null, and
     * the operation would have run unconditionally, or unkeyed.
     *
     * @return list<BatchOperation>
     */
    public function operations(): array
    {
        $operations = [];

        foreach (array_values((array) $this->validated('operations')) as $index => $operation) {
            $raw = $this->sent()[$index] ?? null;
            $body = is_object($raw) && property_exists($raw, 'body') ? $raw->body : ($operation['body'] ?? null);

            $operations[] = new BatchOperation(
                method: $operation['method'],
                path: $operation['path'],
                content: $body === null ? null : (string) json_encode($body, self::JSON_FLAGS),
                idempotencyKey: $this->condition($raw, $operation, 'idempotency_key'),
                ifMatch: $this->condition($raw, $operation, 'if_match'),
            );
        }

        // Not needed again, and the operations have yet to run beside it.
        $this->sent = null;

        return $operations;
    }

    /**
     * An operation's idempotency_key or if_match as a header of its own would
     * reach the server: the blanks around it gone, and present even when
     * nothing is left.
     *
     * @param  array<string, mixed>  $operation  the validated operation, for a batch that wasn't sent as JSON
     */
    private function condition(mixed $raw, array $operation, string $field): ?string
    {
        $value = is_object($raw) && property_exists($raw, $field) ? $raw->{$field} : ($operation[$field] ?? null);

        return is_string($value) ? trim($value, " \t") : null;
    }

    /**
     * Whether the body is JSON that PHP can read as arrays but not as objects:
     * it can't make a property of a name that starts with a null character.
     * One such name anywhere hides the whole body from sent(), and the parsed
     * input is no substitute for it. Every other operation would lose the
     * spaces and the empty values it sent, an empty if_match among them, and
     * would run as some other request than the one it describes.
     */
    private function isUnreadable(): bool
    {
        return $this->isJson() && $this->json()->all() !== [] && json_decode((string) $this->getContent()) === null;
    }

    /**
     * @return array<array-key, mixed> each operation as json_decode() gives it: objects as objects
     */
    private function sent(): array
    {
        if ($this->sent === null) {
            $sent = json_decode((string) $this->getContent());

            $this->sent = is_object($sent) && isset($sent->operations) ? (array) $sent->operations : [];
        }

        return $this->sent;
    }
}
