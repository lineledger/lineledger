<?php

namespace App\Support\Api;

use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Two writes wanted the same records at the same moment and the database
 * stopped this one: a deadlock it broke, or a wait for a lock that ran out.
 * Nothing is wrong with the request and nothing of it was saved, so it is
 * answered with a 503 that says to send it again, never with a refusal a
 * client (or a stored Idempotency-Key) would take as final.
 *
 * It can't be ruled out by locking in one order, because posting has no one
 * order: creating a document locks its contact (the foreign key) and then the
 * audit chain, and reposting one the chain and then the contact.
 *
 * The write is not run again here. The models it was given already look saved
 * from the first attempt (Eloquent marks them clean as it goes, and a
 * rollback doesn't undo that), so a second run could find nothing to change
 * and report a success that saved nothing. The client's retry starts over
 * from the records as they are.
 */
final class WriteCollision
{
    use DetectsConcurrencyErrors;

    public const int RETRY_AFTER_SECONDS = 1;

    public static function caused(?Throwable $e): bool
    {
        return $e !== null && (new self)->causedByConcurrencyError($e);
    }

    public static function response(Request $request): JsonResponse
    {
        return ProblemResponse::make(
            ProblemType::HttpError,
            'Another write reached the same records at the same moment, so this one was stopped and nothing was saved. Send the same request again.',
            headers: ['Retry-After' => (string) self::RETRY_AFTER_SECONDS],
            status: 503,
            request: $request,
        );
    }
}
