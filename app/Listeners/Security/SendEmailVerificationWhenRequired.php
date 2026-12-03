<?php

namespace App\Listeners\Security;

use App\Support\Security\EmailVerification;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Contracts\Events\ShouldBeDiscovered;

/**
 * Laravel's own listener emails the verification link when someone registers.
 * This one does the same only while the installation requires verification,
 * so a registration on a server that doesn't sends nothing.
 *
 * Laravel registers its listener by class name and resolves it from the
 * container, so AppServiceProvider binds that class to this one. Discovery is
 * off: discovered as well, it would send every link twice.
 *
 * Explicit requests still send: the profile page's and the verification
 * notice's re-send, and a site admin's Re-send verification.
 */
class SendEmailVerificationWhenRequired extends SendEmailVerificationNotification implements ShouldBeDiscovered
{
    public static function shouldBeDiscovered(): bool
    {
        return false;
    }

    public function handle(Registered $event)
    {
        if (! EmailVerification::required()) {
            return;
        }

        parent::handle($event);
    }
}
