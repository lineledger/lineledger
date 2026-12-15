<?php

namespace App\Support\Security;

use App\Models\User;
use App\Support\Sso\SsoSettings;
use Illuminate\Support\Facades\Hash;

/**
 * "Enter your password to do this", for people who may not have one. Someone
 * with a password enters it, every time. Someone who signs in through the
 * identity provider confirms there (or with a passkey) instead, and that counts
 * for a few minutes.
 *
 * Put <x-identity-confirmation> in the form and ask {@see passes()} before acting.
 */
final class IdentityConfirmation
{
    /** How long a confirmation made elsewhere counts for one of these prompts. */
    public const WINDOW_SECONDS = 300;

    /**
     * Whether the person confirms with the provider rather than a password:
     * they have none, or single sign-on has replaced it.
     */
    public static function usesProvider(?User $user): bool
    {
        return $user !== null
            && (! $user->hasPassword() || (SsoSettings::only() && SsoSettings::identityOf($user) !== null));
    }

    public static function passes(?User $user, #[\SensitiveParameter] string $password): bool
    {
        if ($user === null) {
            return false;
        }

        return self::usesProvider($user)
            ? now()->timestamp - (int) session('auth.password_confirmed_at', 0) < self::WINDOW_SECONDS
            : Hash::check($password, (string) $user->password);
    }

    /** What to say when {@see passes()} doesn't. */
    public static function refusal(?User $user): string
    {
        return self::usesProvider($user)
            ? __('Confirm it\'s you first, using the button above, then try again.')
            : __('The password is incorrect.');
    }
}
