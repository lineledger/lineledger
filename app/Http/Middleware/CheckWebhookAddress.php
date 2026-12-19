<?php

namespace App\Http\Middleware;

use App\Support\Http\OutboundUrlGuard;
use App\Support\Webhooks\CheckedWebhookAddress;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Looks up and checks the `url` of a webhook endpoint being registered or
 * changed, before the write begins.
 *
 * The lookup waits on a name server the caller chose the name for, and an API
 * write holds a transaction (and the organization's row) from start to finish:
 * HandleIdempotencyKey opens it around a create, ApiController::posting() inside
 * an update. So this must run before api.idempotency on POST, and before the
 * controller on PATCH; routes/api.php lists it there, and WebhookAddressLookupTest
 * fails if the lookup ever happens with a transaction open.
 *
 * It refuses nothing itself. What it found is left on the request for the
 * controller to hand to SaveWebhookEndpoint, so a bad address is still the
 * same 422, and the retry of a request that already ran is still replayed even
 * if the name has stopped resolving since.
 */
class CheckWebhookAddress
{
    private const string ATTRIBUTE = 'webhook_address';

    public function __construct(private readonly OutboundUrlGuard $guard) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $url = $request->input('url');

        if (is_string($url)) {
            $request->attributes->set(self::ATTRIBUTE, CheckedWebhookAddress::check($this->guard, $url));
        }

        return $next($request);
    }

    /**
     * What was found for this request's `url`, or null when it has none.
     */
    public static function result(Request $request): ?CheckedWebhookAddress
    {
        $checked = $request->attributes->get(self::ATTRIBUTE);

        return $checked instanceof CheckedWebhookAddress ? $checked : null;
    }
}
