<?php

namespace App\Http\Middleware;

use App\Support\Desktop\Desktop;
use App\Support\Sso\SsoSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where single sign-on is the only way in (SSO_ONLY), "remember me" cookies
 * from earlier password sign-ins stop counting: one lasts over a year, and
 * would keep signing in somebody the identity provider no longer lets in.
 *
 * The desktop edition ignores them too: closing the app signs the person out.
 *
 * It takes the cookie off the request before anything can ask who is signed in.
 * Checking afterwards is too late: the first look signs the person in, and a
 * redirect or a 404 on that same request would keep the new session.
 */
class IgnoreRememberMe
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (SsoSettings::only() || Desktop::enabled()) {
            foreach (array_keys($request->cookies->all()) as $name) {
                // The staff guard's only; the portals have their own.
                if (str_starts_with((string) $name, 'remember_web_')) {
                    $request->cookies->remove($name);
                }
            }
        }

        return $next($request);
    }
}
