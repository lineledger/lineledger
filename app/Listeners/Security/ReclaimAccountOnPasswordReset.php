<?php

namespace App\Listeners\Security;

use App\Enums\SecurityEvent;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use App\Services\Security\AccessRevoker;
use App\Support\Security\EmailVerification;
use Illuminate\Auth\Events\PasswordReset;

/**
 * A completed password reset proves its user owns the account's email
 * address: the link went to it. When that address had never been proven,
 * this is the account changing hands from whoever registered it (or last
 * changed its address) to the address's owner, so every other way in is
 * revoked ({@see AccessRevoker::revokeForReclaimedAccount()}) and the security
 * log says what went.
 *
 * Fortify fires PasswordReset after saving the new password and cycling the
 * remember-me token, while the person is still signed out, so no session of
 * theirs is dropped.
 *
 * While verification is optional the reset also marks the address verified,
 * since it is the same proof a verification link gives, and a later reset
 * then leaves the account alone. While it's required that stays the
 * verification link's job, so the sign-up flow there doesn't change.
 *
 * Laravel's listener discovery registers it.
 */
class ReclaimAccountOnPasswordReset
{
    public function __construct(
        private readonly AccessRevoker $revoker,
        private readonly SecurityLogRecorder $recorder,
    ) {}

    public function handle(PasswordReset $event): void
    {
        $user = $event->user;

        if (! $user instanceof User || $user->hasVerifiedEmail()) {
            return;
        }

        $revoked = $this->revoker->revokeForReclaimedAccount($user);

        $this->recorder->record(SecurityEvent::AccountReclaimed, $user, metadata: $revoked);

        if (! EmailVerification::required()) {
            // Fires Verified, which the security log records too.
            $user->markEmailAsVerified();
        }
    }
}
