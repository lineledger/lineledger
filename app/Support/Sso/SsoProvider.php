<?php

namespace App\Support\Sso;

/**
 * The identity provider a site admin set up, as {@see SsoSettings} stores it.
 */
final readonly class SsoProvider
{
    public const DEFAULT_SCOPES = 'openid profile email';

    public function __construct(
        public string $issuer,
        public string $clientId,
        #[\SensitiveParameter]
        public string $clientSecret,
        public string $label,
        public string $scopes = self::DEFAULT_SCOPES,
        public string $emailClaim = 'email',
        public string $nameClaim = 'name',
        /** Treat the provider's addresses as proven even when it doesn't say they are. */
        public bool $trustEmail = false,
        /** Create an account for someone who has none. */
        public bool $createAccounts = true,
    ) {}
}
