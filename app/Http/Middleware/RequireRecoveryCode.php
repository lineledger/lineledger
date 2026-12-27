<?php

namespace App\Http\Middleware;

use App\Support\Desktop\Desktop;
use App\Support\Desktop\RecoveryCodes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On the desktop edition a recovery code is the only way back in after a lost
 * password, so somebody without one saves one before anything else: after
 * registering, and after using theirs. Does nothing on a server.
 */
class RequireRecoveryCode
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Desktop::enabled()
            || ! $request->isMethod('GET')
            || $request->expectsJson()
            || $request->routeIs('desktop.recovery-code')
            // Livewire's scripts and updates.
            || preg_match('#^livewire(-[a-z0-9]+)?/#', ltrim($request->path(), '/')) === 1
            || ($user = $request->user('web')) === null
            || RecoveryCodes::existsFor($user)) {
            return $next($request);
        }

        return redirect()->guest(route('desktop.recovery-code'));
    }
}
