<?php

namespace App\Support\Api\Batch;

use App\Models\CompanyApiKey;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;

/**
 * How many batch operations an API key may run a minute.
 *
 * A POST /api/v1/batch is one request against the key's ordinary limit
 * (`throttle:api`), and its operations skip that limit: fifty of them would
 * otherwise use up most of the minute and defeat the point of batching. They
 * draw on this allowance instead (config `api.batch.operations_per_minute`),
 * all at once and before any of them runs, so a batch is never left half done
 * by a limit.
 */
final class BatchAllowance
{
    /**
     * Request attribute: what is left after the last draw() or giveBack(), for
     * the RateLimit fields AddRateLimitHeaders puts on the batch's response.
     * `array{limit: int, remaining: int, retry_after: int|null}`.
     */
    public const string ATTRIBUTE = 'api.batch.allowance';

    private const int WINDOW_SECONDS = 60;

    public function __construct(private readonly RateLimiter $limiter) {}

    /**
     * Operations a key may run a minute.
     */
    public static function perMinute(): int
    {
        return max(1, (int) config('api.batch.operations_per_minute', 600));
    }

    /**
     * Operations one batch may carry: never more than a minute's allowance,
     * or a full batch could not run at all.
     */
    public static function maxOperations(): int
    {
        return max(1, min((int) config('api.batch.max_operations', 50), self::perMinute()));
    }

    /**
     * Take $operations from what is left of the key's minute, or nothing when
     * there isn't room for them all.
     *
     * The count is added first and taken back if it went over, so two batches
     * arriving together can't both squeeze through on the same remainder. If
     * the minute ended between the two, there is a new minute with room in
     * it, and the draw is made again there.
     *
     * @param  Request  $request  the batch request, which carries the result to AddRateLimitHeaders
     * @return array{limit: int, remaining: int, retry_after: int|null} retry_after is the seconds until the allowance resets when the draw was refused, null when it was made
     */
    public function draw(CompanyApiKey $key, int $operations, Request $request): array
    {
        $name = self::name($key);
        $limit = self::perMinute();
        $retryAfter = null;

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            if ($this->limiter->increment($name, self::WINDOW_SECONDS, $operations) <= $limit) {
                $retryAfter = null;

                break;
            }

            $sameMinute = $this->takeBack($name, $operations);
            $retryAfter = max(1, $this->limiter->availableIn($name));

            if ($sameMinute) {
                break;
            }
        }

        return $this->report($name, $limit, $retryAfter, $request);
    }

    /**
     * Return to the key's minute the operations a batch drew but never
     * started (BatchRunner's time and response budgets): an operation that did not run does
     * not count.
     *
     * @param  Request  $request  the batch request, as for draw()
     */
    public function giveBack(CompanyApiKey $key, int $operations, Request $request): void
    {
        if ($operations < 1) {
            return;
        }

        $name = self::name($key);

        $this->takeBack($name, $operations);
        $this->report($name, self::perMinute(), null, $request);
    }

    /**
     * Take a count back off the minute it was added to. If that minute has
     * ended since, the subtraction lands in a new one and would start it
     * below zero: that many extra operations would get through, and the
     * caller would be told to wait out a window that has only just opened.
     * So a subtraction that goes below zero is undone, and the new minute is
     * left with whatever others have drawn from it.
     *
     * @return bool whether the count came off the minute it was added to
     */
    private function takeBack(string $name, int $operations): bool
    {
        if ($this->limiter->decrement($name, self::WINDOW_SECONDS, $operations) >= 0) {
            return true;
        }

        $this->limiter->increment($name, self::WINDOW_SECONDS, $operations);

        return false;
    }

    /**
     * @return array{limit: int, remaining: int, retry_after: int|null}
     */
    private function report(string $name, int $limit, ?int $retryAfter, Request $request): array
    {
        $result = [
            'limit' => $limit,
            'remaining' => $this->limiter->remaining($name, $limit),
            'retry_after' => $retryAfter,
        ];

        $request->attributes->set(self::ATTRIBUTE, $result);

        return $result;
    }

    private static function name(CompanyApiKey $key): string
    {
        return 'api-batch-operations:'.$key->id;
    }
}
