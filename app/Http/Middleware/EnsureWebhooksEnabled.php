<?php

namespace App\Http\Middleware;

use App\Exceptions\Api\ProblemException;
use App\Support\Api\ProblemType;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Outbound webhooks don't exist on an installation whose operator turned them
 * off (WEBHOOKS_ENABLED=false): Settings → Webhooks and the API resource answer
 * 404. The endpoints themselves are kept for when it is turned back on.
 *
 * This only closes the doors. What stops the sending is WebhookSender, which
 * asks again before every attempt, so a job queued earlier sends nothing.
 */
class EnsureWebhooksEnabled
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('webhooks.enabled')) {
            // Named, so an integration can tell it from a record that isn't there.
            throw_if($request->is('api/*'), new ProblemException(ProblemType::NotFound, __('Webhooks are turned off on this installation.')));

            abort(404);
        }

        return $next($request);
    }
}
