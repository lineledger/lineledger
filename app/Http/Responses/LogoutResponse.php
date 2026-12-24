<?php

namespace App\Http\Responses;

use App\Listeners\Sso\EndSsoSessionOnLogout;
use App\Models\SsoSession;
use App\Services\Sso\OidcClient;
use App\Support\Sso\SsoSettings;
use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * After logging out: someone who logged in through the identity provider is
 * sent there to log out too (OpenID Connect RP-Initiated Logout), then back to
 * the login page. Otherwise, or if the provider can't take them, where Fortify
 * sends everyone.
 */
class LogoutResponse implements LogoutResponseContract
{
    public function __construct(private readonly OidcClient $client) {}

    public function toResponse($request): Response
    {
        if ($request->wantsJson()) {
            return new JsonResponse('', 204);
        }

        $url = $this->providerLogoutUrl($request->attributes->get(EndSsoSessionOnLogout::ENDED));

        return $url !== null ? redirect()->away($url) : redirect(Fortify::redirects('logout', '/'));
    }

    private function providerLogoutUrl(mixed $ended): ?string
    {
        $provider = SsoSettings::provider();

        // Only at the provider the login was made with: it may have changed since.
        if (! $ended instanceof SsoSession || $provider === null
            || rtrim($ended->issuer, '/') !== rtrim($provider->issuer, '/') || $ended->id_token === '') {
            return null;
        }

        return $this->client->endSessionUrl($provider, $ended->id_token);
    }
}
