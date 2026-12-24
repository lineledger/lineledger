<?php

namespace App\Support\Sso;

/**
 * The identity provider a site admin set up, as {@see SsoSettings} stores it.
 */
final readonly class SsoProvider
{
    public const DEFAULT_SCOPES = 'openid profile email';

    public const DEFAULT_GROUPS_CLAIM = 'groups';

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
        /** The claim that lists someone's groups or roles. A dotted name reaches inside an object (realm_access.roles). */
        public string $groupsClaim = self::DEFAULT_GROUPS_CLAIM,
        /**
         * Let in only people with at least one of these in the groups claim. None lets everyone in.
         *
         * @var list<string>
         */
        public array $requiredGroups = [],
        /** Whether anyone may set up an organization, or only site admins. */
        public bool $createOrganizations = true,
    ) {}

    /** Whether only some of the provider's people may sign in. */
    public function restrictsGroups(): bool
    {
        return $this->requiredGroups !== [];
    }
}
