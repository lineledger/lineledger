<?php

namespace App\Actions\Sso;

use App\Enums\SecurityEvent;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use App\Services\Security\AccessRevoker;

/**
 * Forget who an account is at the identity provider. Whoever asks for it
 * decides first whether the person keeps another way in.
 *
 * When a site admin does it, the wrong person may be the one signed in: they
 * are signed out everywhere, and the passkeys and connected apps they could
 * return with go too. The next single sign-on whose address matches connects
 * the account again, so it is no answer to an address that has a new owner.
 */
class DisconnectSsoIdentity
{
    public function __construct(
        private readonly SecurityLogRecorder $recorder,
        private readonly AccessRevoker $revoker,
    ) {}

    /**
     * @param  User|null  $actor  the site admin doing it, when it isn't the account's owner
     */
    public function handle(User $user, ?User $actor = null): bool
    {
        if ($user->ssoIdentity()->delete() === 0) {
            return false;
        }

        $user->unsetRelation('ssoIdentity');

        if ($actor !== null) {
            $this->revoker->revokeForReclaimedAccount($user);
        }

        $this->recorder->record(
            SecurityEvent::SsoDisconnected,
            $user,
            metadata: $actor !== null ? ['actor' => $actor->email] : null,
        );

        return true;
    }
}
