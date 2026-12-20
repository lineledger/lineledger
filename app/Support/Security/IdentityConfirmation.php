<?php

namespace App\Support\Security;

use App\Models\User;
use App\Support\Sso\SsoSettings;
use Closure;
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
        return $user !== null && self::attempt($user, fn (): bool => self::usesProvider($user)
            ? now()->timestamp - (int) session('auth.password_confirmed_at', 0) < self::WINDOW_SECONDS
            : Hash::check($password, (string) $user->password));
    }

    /**
     * Whether this is the person's password, for changing it: nothing confirmed
     * elsewhere stands in for it. One of the same tries as {@see passes()}, or
     * the password could be guessed here and then used on the other prompts.
     */
    public static function knowsPassword(?User $user, #[\SensitiveParameter] string $password): bool
    {
        return $user !== null && self::attempt($user, fn (): bool => $user->hasPassword() && Hash::check($password, (string) $user->password));
    }

    /** What to say when {@see passes()} doesn't. */
    public static function refusal(?User $user): string
    {
        return self::usesProvider($user) && ! self::isBlocked($user)
            ? __('Confirm it\'s you first, using the button above, then try again.')
            : self::passwordRefusal($user);
    }

    /** What to say when {@see knowsPassword()} doesn't. */
    public static function passwordRefusal(?User $user): string
    {
        return $user !== null && self::isBlocked($user)
            ? __('Too many attempts. Please try again in :seconds seconds.', [
                'seconds' => max(1, RateLimiter::availableIn(self::attemptsKey($user))),
            ])
            : __('The password is incorrect.');
    }

    /**
     * @param  Closure(): bool  $check
     */
    private static function attempt(User $user, Closure $check): bool
    {
        // Counted before anything is compared, so tries sent all at once are
        // each counted too. Past the limit, a right answer is refused as well.
        if (RateLimiter::hit(self::attemptsKey($user), self::ATTEMPTS_DECAY_SECONDS) > self::MAX_ATTEMPTS || ! $check()) {
            return false;
        }

        RateLimiter::clear(self::attemptsKey($user));

        return true;
    }

    private static function isBlocked(User $user): bool
    {
        return RateLimiter::attempts(self::attemptsKey($user)) > self::MAX_ATTEMPTS;
    }

    private static function attemptsKey(User $user): string
    {
        return 'identity-confirmation:'.$user->getKey();
    }
}
