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
        /** The provider's ID for this login (the sid claim), which its logout names. */
        public ?string $sessionId = null,
        /** The ID token itself, kept to log out at the provider with. */
        #[\SensitiveParameter]
        public ?string $idToken = null,
        /**
         * The groups claim's values, or null when it wasn't sent.
         *
         * @var list<string>|null
         */
        public ?array $groups = null,
        /** The provider left the groups out because there were too many (Microsoft Entra ID's overage). */
        public bool $groupsOverage = false,
    ) {}

    public function identityHash(): string
    {
        return UserIdentity::hashFor($this->issuer, $this->clientId, $this->subject);
    }
}
