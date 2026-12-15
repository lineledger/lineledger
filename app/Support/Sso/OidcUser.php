<?php

namespace App\Support\Sso;

use App\Models\UserIdentity;

/**
 * Someone the provider has just identified, from a validated ID token.
 */
final readonly class OidcUser
{
    public function __construct(
        public string $issuer,
        public string $clientId,
        public string $subject,
        /** Lower-cased and well-formed, or null when the provider sent none. */
        public ?string $email = null,
        /** The address is proven: the provider says so, or the site admin trusts it to. */
        public bool $emailTrusted = false,
        public ?string $name = null,
        /** When the person last actually entered their credentials. */
        public ?int $authTime = null,
    ) {}

    public function identityHash(): string
    {
        return UserIdentity::hashFor($this->issuer, $this->clientId, $this->subject);
    }
}
