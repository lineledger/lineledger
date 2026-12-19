<?php

namespace App\Support\Api;

use App\Concerns\HasMetadata;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Middleware\HandleIdempotencyKey;
use App\Http\Requests\Api\V1\AcceptsMetadata;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * `metadata` on API requests that create or update a record: a flat map of an
 * integration's own facts about it, string keys to string values.
 *
 * The one place that checks it and the one place that writes it. Each Store
 * and Update request, and that of each action that creates a record (a refund,
 * a fulfilment), calls validate() ({@see AcceptsMetadata}), which leaves the
 * map on the request; {@see ApiController::writing()} calls store() inside the
 * write's transaction, once the action has saved the record. The map never
 * reaches validated(), so no action is ever handed it.
 *
 * It is read from the JSON as it was sent, not from the parsed input, which
 * the global middleware has trimmed, with empty strings turned to null, and
 * which can't tell `{"0": "a"}` from `["a"]`. Whatever compares two requests
 * has to read it the same way: canonical().
 */
final class RecordMetadata
{
    /** Request attribute: the checked map to store. Absent when none was sent. */
    public const string ATTRIBUTE = 'api.metadata';

    public const int MAX_KEYS = 50;

    public const int MAX_KEY_LENGTH = 40;

    public const int MAX_VALUE_LENGTH = 500;

    /**
     * Check the `metadata` in the request's body, if it has one, and hold it
     * for store(). Errors are added under `metadata` or `metadata.<key>`.
     */
    public static function validate(Validator $validator, Request $request): void
    {
        $sent = self::sent($request);

        if ($sent === null) {
            return;
        }

        $map = self::map($sent[0]);
        $errors = $map === null
            ? ['metadata' => __('The metadata must be an object of text values, such as {"order_id": "1042"}.')]
            : self::errors($map);

        foreach ($errors as $field => $message) {
            $validator->errors()->add($field, $message);
        }

        if ($errors === []) {
            // On request(): a form request is a copy of the one the controller
            // and the middleware hold. In a batch it is the operation's own.
            request()->attributes->set(self::ATTRIBUTE, $map);
        }
    }

    /**
     * Put the request's map on what it wrote, in place of the one already
     * there: the record its write returned, or each of them when one request
     * makes several (a list or a keyed array of records). Nothing happens when
     * the request sent none, or the same one.
     *
     * A save of its own, after the action's: it moves row_version and
     * updated_at, and webhooks and the audit trail see it, like any change.
     */
    public static function store(mixed $written): void
    {
        $map = request()->attributes->get(self::ATTRIBUTE);

        if (! is_array($map)) {
            return;
        }

        $records = new Collection(is_iterable($written) ? $written : [$written]);
        $takes = fn (mixed $record): bool => $record instanceof Model && in_array(HasMetadata::class, class_uses_recursive($record), true);

        if ($records->isEmpty() || ! $records->every($takes)) {
            throw new LogicException('This request accepts metadata, so its write must return the record, or the records, to store it on.');
        }

        foreach ($records as $record) {
            // Compared without regard to key order: MySQL keeps a JSON
            // object's keys in an order of its own.
            if (self::sorted($map) !== self::sorted($record->getAttribute('metadata') ?? [])) {
                $record->forceFill(['metadata' => $map === [] ? null : $map])->save();
            }
        }
    }

    /**
     * The body's `metadata` written one way whatever order its keys came in,
     * and otherwise as sent: `" 7 "`, `""`, null, `{}` and `[]` all differ.
     * Null when the body has none. For telling two requests apart
     * ({@see HandleIdempotencyKey::fingerprint()}): the parsed input makes
     * requests that store different maps look the same.
     */
    public static function canonical(Request $request): ?string
    {
        $sent = self::sent($request);

        return $sent === null
            ? null
            : (string) json_encode(self::ordered($sent[0]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * The body's `metadata` as json_decode() gives it, an object as an object,
     * in a one-item list; null when the body has none.
     *
     * @return array{mixed}|null
     */
    private static function sent(Request $request): ?array
    {
        $input = $request->isJson() ? $request->json()->all() : $request->request->all();

        if (! array_key_exists('metadata', $input)) {
            return null;
        }

        if (! $request->isJson()) {
            return [$input['metadata']];
        }

        $body = json_decode($request->getContent());

        // A key PHP can't make a property of (one starting with a null byte)
        // fails the whole body here: refuse it, never ignore it.
        return [$body instanceof stdClass ? ($body->metadata ?? null) : false];
    }

    /**
     * The map a value stands for; null when it isn't one. Null and `{}` are
     * the empty map. So is `[]`: that is how PHP writes an empty object it
     * read from a response, and reading a record and sending it back whole is
     * how an update is meant to be made.
     *
     * @return array<array-key, mixed>|null
     */
    private static function map(mixed $value): ?array
    {
        return match (true) {
            $value === null, $value === [] => [],
            $value instanceof stdClass => (array) $value,
            // A form body, where an object and a list are both arrays.
            is_array($value) && ! array_is_list($value) => $value,
            default => null,
        };
    }

    /**
     * @param  array<array-key, mixed>  $map
     * @return array<string, string> field => message
     */
    private static function errors(array $map): array
    {
        if (count($map) > self::MAX_KEYS) {
            return ['metadata' => __('The metadata can have at most :max keys; this has :count.', ['max' => self::MAX_KEYS, 'count' => count($map)])];
        }

        $errors = [];

        foreach ($map as $key => $value) {
            $key = (string) $key;
            $shown = Str::limit($key, self::MAX_KEY_LENGTH);

            if (preg_match('/^[A-Za-z0-9_.:-]{1,'.self::MAX_KEY_LENGTH.'}$/D', $key) !== 1) {
                $errors['metadata'] ??= __('A metadata key must be 1 to :max characters long and use only letters (A to Z), digits, _, -, . and :. This one doesn\'t: ":key".', ['max' => self::MAX_KEY_LENGTH, 'key' => $shown]);
            } elseif (! is_string($value)) {
                $errors["metadata.{$key}"] = __('The metadata value for ":key" must be text in quotes, not a number, true, false, null, an object or a list.', ['key' => $shown]);
            } elseif (mb_strlen($value) > self::MAX_VALUE_LENGTH) {
                $errors["metadata.{$key}"] = __('The metadata value for ":key" must be at most :max characters.', ['key' => $shown, 'max' => self::MAX_VALUE_LENGTH]);
            }
        }

        return $errors;
    }

    /**
     * The value with the keys of every object in it sorted, objects still objects.
     */
    private static function ordered(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            return (object) self::sorted(array_map(self::ordered(...), (array) $value));
        }

        return is_array($value) ? array_map(self::ordered(...), $value) : $value;
    }

    /**
     * @param  array<array-key, mixed>  $map
     * @return array<array-key, mixed>
     */
    private static function sorted(array $map): array
    {
        ksort($map, SORT_STRING);

        return $map;
    }
}
