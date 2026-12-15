<?php

namespace App\Actions\Sso;

use App\Enums\SecurityEvent;
use App\Exceptions\Sso\SsoException;
use App\Models\User;
use App\Models\UserIdentity;
use App\Services\Audit\SecurityLogRecorder;
use App\Support\Sso\OidcUser;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Connect an account to who its owner is at the identity provider, replacing
 * any identity it had. An identity belongs to one account: one that another
 * account already has is refused.
 */
class ConnectSsoIdentity
{
    public function __construct(private readonly SecurityLogRecorder $recorder) {}

    /**
     * @param  string  $how  what connected it, for the security log
     *
     * @throws SsoException when another account has the identity
     */
    public function handle(User $user, OidcUser $identity, string $how): UserIdentity
    {
        $hash = $identity->identityHash();
        $holder = UserIdentity::query()->where('identity_hash', $hash)->first();

        if ($holder !== null && $holder->user_id !== $user->id) {
            throw self::taken();
        }

        if ($holder !== null) {
            return $holder;
        }

        try {
            $connected = UserIdentity::query()->updateOrCreate(['user_id' => $user->id], [
                'issuer' => $identity->issuer,
                'client_id' => $identity->clientId,
                'subject' => $identity->subject,
                'identity_hash' => $hash,
                'last_login_at' => null,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Connected elsewhere between the check and the write.
            throw self::taken();
        }

        $user->unsetRelation('ssoIdentity');

        $this->recorder->record(SecurityEvent::SsoConnected, $user, metadata: [
            'issuer' => $identity->issuer,
            'how' => $how,
        ]);

        return $connected;
    }

    private static function taken(): SsoException
    {
        return new SsoException(
            __('That sign-in already belongs to another LineLedger account. Disconnect it there first.'),
            'The identity is connected to another account.',
        );
    }
}
