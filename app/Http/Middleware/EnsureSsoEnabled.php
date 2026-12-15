<?php

namespace App\Http\Middleware;

use App\Support\Sso\SsoSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Single sign-on doesn't exist on an installation that hasn't switched it on
 * (SSO_ENABLED): its routes and admin page answer 404.
 */
class EnsureSsoEnabled
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(SsoSettings::enabled(), 404);

        return $next($request);
    }
}
