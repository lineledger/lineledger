<?php

namespace App\Services\Recurring;

use App\Contracts\ClientSafeException;
use App\Services\Currency\MissingExchangeRateException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Tells a refusal (out of stock, a filed tax period, no exchange rate, …) from
 * an error nobody planned for. A refusal has a reason the owner can act on, so
 * the schedule records it and the run goes on. Anything else, a bug or a
 * database error, is thrown again: it must reach the log, and it undoes the
 * schedule's work.
 */
final class ScheduleRefusal
{
    /**
     * The reason the books gave, or $e itself thrown again.
     *
     * @throws Throwable
     */
    public static function reasonOrThrow(Throwable $e): string
    {
        $reason = match (true) {
            $e instanceof ValidationException => (string) (collect($e->errors())->flatten()->first() ?? $e->getMessage()),
            $e instanceof ClientSafeException,
            $e instanceof MissingExchangeRateException,
            // The posters' own guards, e.g. an item with no inventory account.
            // Not its subclasses: a database error is one of those.
            $e::class === RuntimeException::class => $e->getMessage(),
            default => throw $e,
        };

        // paused_reason holds 255 characters.
        return Str::limit($reason, 250);
    }
}
