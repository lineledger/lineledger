<?php

namespace App\Listeners\Sso;

use App\Http\Responses\LogoutResponse;
use App\Services\Sso\SsoSessions;
use Illuminate\Auth\Events\Logout;

/**
 * Logging out here ends the login through the provider too. Runs while the
 * session is still whole: Laravel logs out before it clears the session. What
 * ended is left on the request for {@see LogoutResponse}.
 */
class EndSsoSessionOnLogout
{
    public const ENDED = 'sso.ended';

    public function __construct(private readonly SsoSessions $sessions) {}

    public function handle(Logout $event): void
    {
        if ($event->guard !== 'web') {
            return;
        }

        $ended = $this->sessions->endCurrent(request());

        if ($ended !== null) {
            request()->attributes->set(self::ENDED, $ended);
        }
    }
}
