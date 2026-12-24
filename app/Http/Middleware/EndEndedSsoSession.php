<?php

namespace App\Http\Middleware;

use App\Services\Sso\SsoSessions;
use App\Support\Sso\SsoSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Logs the browser out once its login through the identity provider has ended
 * at the provider ({@see SsoSessions::endFromProvider()}). In the `web` group,
 * so Livewire updates are caught too.
 */
class EndEndedSsoSession
{
    public function __construct(private readonly SsoSessions $sessions) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->hasSession() ? $request->user('web') : null;

        if ($user === null || $this->sessions->stillOn($request, $user) !== false) {
            return $next($request);
        }

        // The login is already gone, so nothing is sent to the provider.
        $request->session()->forget(SsoSessions::CURRENT);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', __('You were logged out at :provider.', ['provider' => SsoSettings::label()]));
    }
}
