<?php

namespace App\Support\Sso;

use App\Models\User;
use App\Models\UserIdentity;
use App\Services\Sso\OidcClient;
use App\Support\Http\CanonicalUrl;
use App\Support\MailSettings;
use App\Support\SiteSettings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * Single sign-on for this installation. The environment says whether it exists
 * at all (SSO_ENABLED) and whether it replaces passwords (SSO_ONLY); the
 * provider is saved from /admin/sso, its secret encrypted, as
 * {@see MailSettings} does for mail.
 */
final class SsoSettings
{
    private const KEY = 'sso';

    public static function enabled(): bool
    {
        return (bool) config('sso.enabled', false);
    }

    /** Switched on and set up, so people can sign in with it. */
    public static function active(): bool
    {
        return self::provider() !== null;
    }

    /**
     * Whether single sign-on is the only way in. Never before a provider is set
     * up: nobody could sign in to set one up.
     */
    public static function only(): bool
    {
        return (bool) config('sso.only', false) && self::active();
    }

    /** The provider people sign in with, or null when single sign-on is off or not set up. */
    public static function provider(): ?SsoProvider
    {
        if (! self::enabled()) {
            return null;
        }

        $saved = self::saved();

        return $saved !== null && $saved->clientSecret !== '' ? $saved : null;
    }

    /**
     * What was saved from /admin/sso. The secret is empty when it can't be
     * decrypted (saved under another APP_KEY); the admin enters it again.
     */
    public static function saved(): ?SsoProvider
    {
        $value = SiteSettings::get(self::KEY);

        if (! is_array($value) || blank($value['issuer'] ?? null) || blank($value['client_id'] ?? null)) {
            return null;
        }

        try {
            $secret = Crypt::decryptString((string) ($value['client_secret'] ?? ''));
        } catch (DecryptException) {
            $secret = '';
        }

        return new SsoProvider(
            issuer: (string) $value['issuer'],
            clientId: (string) $value['client_id'],
            clientSecret: $secret,
            label: (string) ($value['label'] ?? ''),
            scopes: (string) ($value['scopes'] ?? SsoProvider::DEFAULT_SCOPES),
            emailClaim: (string) ($value['email_claim'] ?? 'email'),
            nameClaim: (string) ($value['name_claim'] ?? 'name'),
            trustEmail: (bool) ($value['trust_email'] ?? false),
            createAccounts: (bool) ($value['create_accounts'] ?? true),
            groupsClaim: (string) ($value['groups_claim'] ?? SsoProvider::DEFAULT_GROUPS_CLAIM),
            requiredGroups: array_values(array_filter(
                (array) ($value['required_groups'] ?? []),
                fn (mixed $group): bool => is_string($group) && $group !== '',
            )),
            createOrganizations: (bool) ($value['create_organizations'] ?? true),
        );
    }

    public static function save(SsoProvider $provider): void
    {
        SiteSettings::set(self::KEY, [
            'issuer' => $provider->issuer,
            'client_id' => $provider->clientId,
            'client_secret' => Crypt::encryptString($provider->clientSecret),
            'label' => $provider->label,
            'scopes' => $provider->scopes,
            'email_claim' => $provider->emailClaim,
            'name_claim' => $provider->nameClaim,
            'trust_email' => $provider->trustEmail,
            'create_accounts' => $provider->createAccounts,
            'groups_claim' => $provider->groupsClaim,
            'required_groups' => $provider->requiredGroups,
            'create_organizations' => $provider->createOrganizations,
        ]);
    }

    public static function forget(): void
    {
        SiteSettings::set(self::KEY, null);
    }

    /** Whether anyone may set up an organization. Always, without single sign-on. */
    public static function allowsNewOrganizations(): bool
    {
        return self::provider()->createOrganizations ?? true;
    }

    /**
     * The identity an account can sign in with now, or null: one connected
     * before the issuer or client ID changed no longer matches anybody.
     */
    public static function identityOf(?User $user): ?UserIdentity
    {
        $provider = self::provider();
        $identity = $provider !== null ? $user?->ssoIdentity : null;

        return $identity !== null
            && $identity->client_id === $provider->clientId
            // Saved as typed; the identity has it as the provider writes it.
            && rtrim($identity->issuer, '/') === rtrim($provider->issuer, '/')
                ? $identity
                : null;
    }

    /**
     * The provider sends people back to APP_URL, and the session that started the
     * trip must be the one it returns to. Only the host is compared: behind a
     * proxy that isn't trusted the scheme looks wrong on every request.
     */
    public static function onCanonicalHost(Request $request): bool
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return ! is_string($host) || strcasecmp($host, $request->getHost()) === 0;
    }

    /** What the sign-in button calls the provider. */
    public static function label(): string
    {
        $label = self::saved()->label ?? '';

        return $label !== '' ? $label : __('single sign-on');
    }

    /**
     * Where logging out may lead besides this site: the provider, to log out
     * there too. A page's security policy only lets its forms go to these.
     *
     * @return list<string> origins (scheme, host and port)
     */
    public static function logoutOrigins(): array
    {
        $provider = self::provider();

        if ($provider === null) {
            return [];
        }

        $origins = [];

        foreach ([$provider->issuer, OidcClient::cachedEndSessionEndpoint($provider->issuer)] as $url) {
            $parts = is_string($url) ? parse_url($url) : false;

            // Only plain host names reach the header: nothing that could end a directive.
            if (is_array($parts) && in_array($parts['scheme'] ?? null, ['https', 'http'], true)
                && preg_match('/^[A-Za-z0-9.-]+$/', $parts['host'] ?? '') === 1) {
                $origins[] = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
            }
        }

        return array_values(array_unique($origins));
    }

    /** Where the provider sends people once it has logged them out too. Registered with it. */
    public static function postLogoutRedirectUri(): string
    {
        return CanonicalUrl::route('login');
    }

    /** Where the provider tells LineLedger that someone logged out there. Registered with it. */
    public static function backchannelLogoutUri(): string
    {
        return CanonicalUrl::route('sso.backchannel-logout');
    }

    /** The one address the provider may send people back to, always on APP_URL. */
    public static function redirectUri(): string
    {
        return CanonicalUrl::route('sso.callback');
    }
}
