<?php

namespace App\Support\Sso;

/**
 * What a provider's verified logout token says ended: one of its sessions, or
 * every session of one person, or both named.
 */
final readonly class OidcLogout
{
    public function __construct(
        public string $issuer,
        /** The person who logged out, as UserIdentity::hashFor() keys them, when the token names them. */
        public ?string $identityHash,
        /** The session that ended, as SsoSession::sidHashFor() keys it, when the token names it. */
        public ?string $sidHash,
    ) {}
}
