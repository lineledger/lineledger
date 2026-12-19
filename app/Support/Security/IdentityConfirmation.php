<?php

namespace App\Support\Security;

use App\Models\User;
use App\Support\Sso\SsoSettings;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * "Enter your password to do this", for people who may not have one. Someone
 * with a password enters it, every time. Someone who signs in through the
 * identity provider confirms there (or with a passkey) instead, and that counts
 * for a few minutes.
 *
 * Tries are limited per person, across every prompt together, as the Confirm
 * password page limits them: these prompts sit on pages a signed-in browser
 * already has open, so the password must not be something to guess at there.
 *
 * Put <x-identity-confirmation> in the form, ask {@see passes()} once before
 * acting, and show {@see refusal()} when it says no.
 */
final class IdentityConfirmation
{
    /** How long a confirmation made elsewhere counts for one of these prompts. */
    public const WINDOW_SECONDS = 300;

    /** What POST /user/confirm-password allows (Fortify's `throttle:6,1`). */
    public const MAX_ATTEMPTS = 6;

    public const ATTEMPTS_DECAY_SECONDS = 60;

    /**
     * Whether the person confirms with the provider rather than a password:
     * they have none, or single sign-on has replaced it.
     */
    public static function usesProvider(?User $user): bool
    {
        return $user !== null
            && (! $user->hasPassword() || (SsoSettings::only() && SsoSettings::identityOf($user) !== null));
    }

    /**
     * Whether the person has confirmed it's them. Every call is one of their
     * tries; a right one gives them all back.
     */
    public static function passes(?User $user, #[\SensitiveParameter] string $password): bool
    {
        if ($user === null) {
            return false;
        }

        // Counted before anything is compared, so tries sent all at once are
        // each counted too. Past the limit, a right answer is refused as well.
        if (RateLimiter::hit(self::attemptsKey($user), self::ATTEMPTS_DECAY_SECONDS) > self::MAX_ATTEMPTS) {
            return false;
        }

        $passes = self::usesProvider($user)
            ? now()->timestamp - (int) session('auth.password_confirmed_at', 0) < self::WINDOW_SECONDS
            : Hash::check($password, (string) $user->password);

        if ($passes) {
            RateLimiter::clear(self::attemptsKey($user));
        }

        return $passes;
    }

    /** What to say when {@see passes()} doesn't. */
    public static function refusal(?User $user): string
    {
        if ($user !== null && RateLimiter::attempts(self::attemptsKey($user)) > self::MAX_ATTEMPTS) {
            return __('Too many attempts. Please try again in :seconds seconds.', [
                'seconds' => max(1, RateLimiter::availableIn(self::attemptsKey($user))),
            ]);
        }

        return self::usesProvider($user)
            ? __('Confirm it\'s you first, using the button above, then try again.')
            : __('The password is incorrect.');
    }

    private static function attemptsKey(User $user): string
    {
        return 'identity-confirmation:'.$user->getKey();
    }
}
