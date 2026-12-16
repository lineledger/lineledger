<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Says in the log why signed links fail behind a reverse proxy nobody added to
 * TRUSTED_PROXIES.
 *
 * The proxy reports HTTPS, its header is ignored because the peer isn't trusted,
 * and the app sees plain HTTP: a link signed for APP_URL's https:// address then
 * gives a bare 403. This only warns. The header is client input until an operator
 * names the peer, so nothing here trusts it or changes the request.
 *
 * Runs after TrustProxies. At most one warning an hour for the whole install, so
 * a client sending the header can't fill the log.
 */
class WarnOfUntrustedProxy
{
    public const CACHE_KEY = 'untrusted-proxy-warning';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->ignoredHttpsReport($request)) {
            // A cache or log that is down must not take the request with it.
            rescue(fn () => $this->warn((string) $request->server->get('REMOTE_ADDR')), report: false);
        }

        return $next($request);
    }

    private function ignoredHttpsReport(Request $request): bool
    {
        return ! $request->isSecure()
            && ! $request->isFromTrustedProxy()
            && strtolower(trim(explode(',', (string) $request->headers->get('X-Forwarded-Proto'))[0])) === 'https'
            && str_starts_with(strtolower((string) config('app.url')), 'https://');
    }

    private function warn(string $peer): void
    {
        if (! Cache::add(self::CACHE_KEY, true, now()->addHour())) {
            return;
        }

        // Also to stderr, which is what `docker compose logs app` shows: the
        // default channel writes to a file inside the container.
        Log::stack(array_values(array_unique([(string) config('logging.default'), 'stderr'])))->warning(
            "Ignored X-Forwarded-Proto: https from {$peer}, which is not in TRUSTED_PROXIES. "
            .'The app sees plain HTTP, so signed links (email verification, file uploads) fail. '
            ."If {$peer} is your reverse proxy, add it to TRUSTED_PROXIES (README: HTTPS / reverse proxy).",
        );
    }
}
