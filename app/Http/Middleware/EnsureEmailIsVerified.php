<?php

namespace App\Http\Middleware;

use App\Support\Security\EmailVerification;
use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified as FrameworkEnsureEmailIsVerified;
use Illuminate\Http\Request;

/**
 * The `verified` route middleware (aliased in bootstrap/app.php). It does what
 * Laravel's does, holding an account whose address is unconfirmed on the
 * verification notice, but only while the installation requires verification.
 * With REQUIRE_EMAIL_VERIFICATION=false it lets every signed-in user through;
 * `auth`, which runs first, still turns guests away.
 */
class EnsureEmailIsVerified extends FrameworkEnsureEmailIsVerified
{
    /**
     * @param  Closure(Request): mixed  $next
     */
    public function handle($request, Closure $next, $redirectToRoute = null)
    {
        if (! EmailVerification::required() && $request->user() !== null) {
            return $next($request);
        }

        return parent::handle($request, $next, $redirectToRoute);
    }
}
