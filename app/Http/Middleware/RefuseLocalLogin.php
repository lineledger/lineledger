<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Auth\SsoController;
use App\Support\Sso\SsoSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where single sign-on is the only way in (SSO_ONLY), refuses every other way
 * to sign in, sign up or set a password while signed out. Hiding the forms
 * isn't enough: somebody removed at the identity provider still knows their
 * LineLedger password.
 *
 * Middleware for the same reason as {@see VerifyTurnstile}: Fortify and the
 * passkeys package own these routes. The two-factor challenge stays open, since
 * single sign-on leads to it, and so do the confirmations made once signed in.
 * SsoOnlyTest fails when a package adds a signed-out route that isn't here.
 */
class RefuseLocalLogin
{
    public const ROUTES = [
        'login.store',
        'register',
        'register.store',
        'password.request',
        'password.email',
        'password.reset',
        'password.update',
        'passkey.login-options',
        'passkey.login',
    ];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs(...self::ROUTES) || ! SsoSettings::only()) {
            return $next($request);
        }

        $message = __('Log in with :provider instead.', ['provider' => SsoSettings::label()]);

        if ($request->expectsJson()) {
            abort(Response::HTTP_FORBIDDEN, $message);
        }

        // Keep a followed invitation's details on the form they end up on.
        return redirect()
            ->route('login', array_filter(['invitation' => $request->query('invitation')], is_string(...)))
            ->with(SsoController::ERROR, $message);
    }
}
