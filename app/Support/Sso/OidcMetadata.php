<?php

namespace App\Support\Sso;

/**
 * What a provider's discovery document says about it.
 */
final readonly class OidcMetadata
{
    public function __construct(
        public string $issuer,
        public string $authorizationEndpoint,
        public string $tokenEndpoint,
        public string $jwksUri,
        public ?string $userinfoEndpoint,
        /** Send the client secret in the request body, not the Authorization header. */
        public bool $secretInBody,
        /** Where to send someone to log out at the provider too, when it offers that. */
        public ?string $endSessionEndpoint = null,
    ) {}
}
