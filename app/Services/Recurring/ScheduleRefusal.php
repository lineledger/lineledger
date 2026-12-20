<?php

namespace App\Services\Recurring;

use App\Contracts\ClientSafeException;
use App\Services\Currency\MissingExchangeRateException;
use App\Support\Locales;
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
    /** paused_reason holds 255 characters. */
    private const MAX_LENGTH = 250;

    /**
     * The reason the books gave, or $e itself thrown again.
     *
     * @throws Throwable
     */
    public static function reasonOrThrow(Throwable $e): string
    {
        return Str::limit(self::message($e), self::MAX_LENGTH);
    }

    /**
     * The same reason, to keep on the schedule or the draft for whoever reads it
     * later. $language is the one the work ran in, the organization's
     * ({@see Locales::storedMessage()}).
     *
     * @throws Throwable
     */
    public static function storedReasonOrThrow(Throwable $e, string $language): string
    {
        return Str::limit(Locales::storedMessage(self::message($e), $language), self::MAX_LENGTH);
    }

    /** @throws Throwable */
    private static function message(Throwable $e): string
    {
        return match (true) {
            $e instanceof ValidationException => (string) (collect($e->errors())->flatten()->first() ?? $e->getMessage()),
            $e instanceof ClientSafeException,
            $e instanceof MissingExchangeRateException,
            // The posters' own guards, e.g. an item with no inventory account.
            // Not its subclasses: a database error is one of those.
            $e::class === RuntimeException::class => $e->getMessage(),
            default => throw $e,
        };
    }
}
