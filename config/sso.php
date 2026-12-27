<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Single sign-on (OpenID Connect)
    |--------------------------------------------------------------------------
    |
    | For self-hosted installs whose people already have accounts with an
    | identity provider (Microsoft Entra ID, Keycloak, Authentik, …).
    |
    | Off unless SSO_ENABLED=true: its routes answer 404 and no page mentions it.
    | Once on, the provider itself (issuer, client ID, secret) is set up by a
    | site admin under Site Admin → Single sign-on. See App\Support\Sso\SsoSettings.
    |
    */

    'enabled' => (bool) env('SSO_ENABLED', false) && ! config('desktop.enabled'),

    /*
    |--------------------------------------------------------------------------
    | Single sign-on only
    |--------------------------------------------------------------------------
    |
    | Refuses LineLedger's own password and passkey sign-in, sign-up and password
    | resets. It counts only once a provider is set up, so a fresh install can't
    | lock itself out. It lives in the environment and not on the admin page on
    | purpose: when the provider is down, setting it back to false is the way in.
    |
    */

    'only' => (bool) env('SSO_ONLY', false),

];
