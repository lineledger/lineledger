<?php

namespace App\Support\Api;

use App\Models\ApiIdempotencyKey;
use Illuminate\Http\Request;

/**
 * Lets the API's write paths tell HandleIdempotencyKey that their write
 * committed. markCommitted() is called as the last step *inside* the write's
 * transaction (ApiController::posting(), the middleware's own transaction on
 * creates), so the claim's `committed_at` commits or rolls back with the
 * document: a claim left in progress without it is known to have written
 * nothing, and a retry may run again.
 */
final class IdempotencyClaims
{
    /** Request attribute: the id of this request's claim row, when it sent a key. */
    public const string CLAIM = 'api.idempotency.claim';

    /** Request attribute: a write transaction of this request reached its end. */
    public const string COMMITTED = 'api.idempotency.committed';

    /**
     * Under test: API POSTs that answered 2xx without any write transaction
     * stamping them (a write path that bypasses ApiController::posting()). The
     * Feature/Api/V1 suite fails on any; see tests/Pest.php.
     *
     * @var list<string>
     */
    public static array $unstamped = [];

    public static function recordUnstamped(Request $request): void
    {
        if (app()->runningUnitTests()) {
            self::$unstamped[] = $request->method().' '.$request->getPathInfo();
        }
    }

    public static function markCommitted(?Request $request = null): void
    {
        $request ??= request();
        $request->attributes->set(self::COMMITTED, true);

        $claim = $request->attributes->get(self::CLAIM);

        if (is_int($claim)) {
            ApiIdempotencyKey::query()->whereKey($claim)->whereNull('committed_at')->update(['committed_at' => now()]);
        }
    }
}
