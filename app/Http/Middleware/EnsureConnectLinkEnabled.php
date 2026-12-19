<?php

namespace App\Http\Middleware;

use App\Exceptions\Api\ProblemException;
use App\Support\Api\ProblemType;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kill switch for the connect link (CONNECT_LINK_ENABLED=false, config/api.php),
 * on all three of its steps: where an app sends the person, the consent page,
 * and the exchange of the code. So a consent page already open can't be
 * approved, and a code handed out before the switch can't be swapped.
 *
 * The routes stay registered and the setting is read on every request, so it
 * works with cached routes. The keys apps already have are ordinary API keys,
 * and keep working.
 *
 * bootstrap/app.php sorts this ahead of `auth`: nobody should have to log in to
 * be told there is nothing to log in for. It is also one of Livewire's
 * persistent middleware (AppServiceProvider), which covers the open page.
 */
class EnsureConnectLinkEnabled
{
    public function __construct(private readonly Pipeline $pipeline) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (config('api.connect.enabled')) {
            return $next($request);
        }

        if ($request->is('api/*')) {
            throw new ProblemException(
                ProblemType::ConnectLinkDisabled,
                'Connecting an app by link is turned off on this LineLedger installation, so no code can be exchanged for a key. Ask the person for an API key they create under Settings → Security → API keys.',
            );
        }

        // Running this early skips the rest of the web group, so the page gets
        // its language and its security headers here. It doesn't look at what
        // the app sent, and has no way on to the address the app supplied.
        return $this->pipeline->send($request)
            ->through([SecurityHeaders::class, SetLocale::class])
            ->then(fn (): Response => response()->view('connect.off', status: Response::HTTP_NOT_FOUND));
    }
}
