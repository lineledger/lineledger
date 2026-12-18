<?php

namespace App\Support\Sso;

use App\Exceptions\Sso\SsoException;

/**
 * Whether the provider's person may use LineLedger at all: with groups
 * required, only someone in one of them. Asked on every trip back from the
 * provider, before any account is looked up, created or connected.
 */
final class SsoAdmission
{
    /**
     * @throws SsoException when they may not
     */
    public static function ensure(SsoProvider $provider, OidcUser $identity): void
    {
        if (! $provider->restrictsGroups()) {
            return;
        }

        $reason = match (true) {
            $identity->groupsOverage => "The provider left the \"{$provider->groupsClaim}\" claim out because the person is in too many groups. In Microsoft Entra ID, send only the groups assigned to the application, or use app roles (the \"roles\" claim).",
            $identity->groups === null => "The sign-in has no \"{$provider->groupsClaim}\" claim. Either the person has no groups or roles at all (Keycloak then leaves it out), or the provider doesn't send it in the ID token or the user information.",
            array_intersect($provider->requiredGroups, $identity->groups) === [] => "The \"{$provider->groupsClaim}\" claim has none of the required values.",
            default => null,
        };

        if ($reason !== null) {
            throw new SsoException(
                __('Your account at :provider isn\'t allowed to use LineLedger. Ask your administrator to give you access.', ['provider' => SsoSettings::label()]),
                $reason,
            );
        }
    }
}
