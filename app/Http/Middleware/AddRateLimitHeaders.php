<?php

namespace App\Http\Middleware;

use App\Support\Api\Batch\BatchAllowance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the IETF httpapi RateLimit fields next to Laravel's X-RateLimit-* headers
 * on /api/v1 responses (draft-ietf-httpapi-ratelimit-headers):
 *
 *   RateLimit-Policy: "key";q=60;w=60, "ip";q=120;w=60
 *   RateLimit: "key";r=57            (plus ;t=<seconds> on a 429)
 *
 * The `throttle:api` limiter (AppServiceProvider) applies both policies; the
 * remaining count Laravel reports is the per-key one, so that is the policy
 * RateLimit describes. `t` is only sent when the reset is known (a 429's
 * Retry-After). Sits outside `throttle:api`, so it sees rate-limited responses
 * too. The X-RateLimit-* headers stay for v1 clients.
 *
 * POST /batch also reports the key's batch-operations allowance, which its
 * operations draw on instead of the request limit (BatchAllowance):
 *
 *   RateLimit-Policy: "key";q=60;w=60, "ip";q=120;w=60, "operations";q=600;w=60
 *   RateLimit: "key";r=57, "operations";r=550
 *
 * When that allowance is what refused the batch, `t` goes on "operations".
 */
class AddRateLimitHeaders
{
    public const int PER_KEY_PER_MINUTE = 60;

    public const int PER_ADDRESS_PER_MINUTE = 120;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $policy = sprintf(
            '"key";q=%d;w=60, "ip";q=%d;w=60',
            self::PER_KEY_PER_MINUTE,
            self::PER_ADDRESS_PER_MINUTE,
        );

        $operations = $request->attributes->get(BatchAllowance::ATTRIBUTE);
        $operations = is_array($operations) ? $operations : null;
        $refusedByAllowance = ($operations['retry_after'] ?? null) !== null;

        $fields = [];
        $remaining = $response->headers->get('X-RateLimit-Remaining');

        if (is_numeric($remaining)) {
            $field = '"key";r='.max(0, (int) $remaining);
            $retryAfter = $response->headers->get('Retry-After');

            if ($response->getStatusCode() === Response::HTTP_TOO_MANY_REQUESTS && is_numeric($retryAfter) && ! $refusedByAllowance) {
                $field .= ';t='.max(0, (int) $retryAfter);
            }

            $fields[] = $field;
        }

        if ($operations !== null) {
            $policy .= sprintf(', "operations";q=%d;w=60', $operations['limit']);
            $fields[] = '"operations";r='.$operations['remaining'].($refusedByAllowance ? ';t='.$operations['retry_after'] : '');
        }

        $response->headers->set('RateLimit-Policy', $policy);

        if ($fields !== []) {
            $response->headers->set('RateLimit', implode(', ', $fields));
        }

        return $response;
    }
}
