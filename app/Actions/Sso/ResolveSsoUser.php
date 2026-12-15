<?php

namespace App\Actions\Sso;

use App\Exceptions\Sso\SsoException;
use App\Models\User;
use App\Models\UserIdentity;
use App\Support\Sso\OidcUser;
use App\Support\Sso\SsoProvider;
use App\Support\Sso\SsoSettings;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Which LineLedger account someone the identity provider identified signs in to.
 *
 * An identity already connected always wins. Otherwise the email address may
 * find an account, but an address alone is weak evidence: some providers let
 * people write their own, and reuse one when somebody leaves. So it connects an
 * account only when the address is proven on both sides, the account isn't a
 * site admin's, and nobody else at this provider is connected to it. In every
 * other case the owner signs in their usual way and connects it themselves.
 */
class ResolveSsoUser
{
    public function __construct(private readonly ConnectSsoIdentity $connect) {}

    /**
     * @throws SsoException when nobody may be signed in
     */
    public function handle(SsoProvider $provider, OidcUser $identity): User
    {
        $known = UserIdentity::query()->where('identity_hash', $identity->identityHash())->first()?->user;

        if ($known !== null) {
            return $this->signedIn($known);
        }

        if ($identity->email === null) {
            throw new SsoException(
                __('Your sign-in doesn\'t include an email address, so LineLedger can\'t tell who you are. Ask your administrator to check the single sign-on setup.'),
                "No usable \"{$provider->emailClaim}\" claim for an identity that isn't connected yet.",
            );
        }

        $user = $this->findByEmail($identity->email);

        if ($user === null) {
            return $this->signedIn($this->create($provider, $identity));
        }

        $this->ensureMayConnect($user, $identity);
        $this->connect->handle($user, $identity, 'email');

        return $this->signedIn($user);
    }

    private function signedIn(User $user): User
    {
        if (! $user->isDisabled()) {
            $user->ssoIdentity()->update(['last_login_at' => now()]);
        }

        return $user;
    }

    private function findByEmail(string $email): ?User
    {
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        // MySQL's collation also matches addresses that differ by an accent.
        // That account is somebody else's, and its address can't be used twice.
        if ($user !== null && Str::lower($user->email) !== $email) {
            throw self::mustConnect('The address only resembles an existing account\'s.');
        }

        return $user;
    }

    private function ensureMayConnect(User $user, OidcUser $identity): void
    {
        $other = $user->ssoIdentity;

        $reason = match (true) {
            $user->isDisabled() => 'The account is disabled.',
            ! $identity->emailTrusted => 'The provider doesn\'t say the address is verified, and it isn\'t trusted to.',
            ! $user->hasVerifiedEmail() => 'The account\'s own address was never verified.',
            $user->site_admin => 'The account is a site admin\'s, which is only ever connected by its owner.',
            // Left from before the provider or client changed: replace it.
            $other !== null && $other->issuer === $identity->issuer && $other->client_id === $identity->clientId => 'The account is connected to someone else at this provider. If the address has a new owner, change the old account\'s address; don\'t disconnect it, or they get that account.',
            default => null,
        };

        if ($reason !== null) {
            throw self::mustConnect($reason);
        }
    }

    private function create(SsoProvider $provider, OidcUser $identity): User
    {
        if (! $provider->createAccounts) {
            throw new SsoException(
                __('There is no LineLedger account for :email. Ask your administrator to add you.', ['email' => $identity->email]),
                'No account, and creating accounts is turned off.',
            );
        }

        try {
            $user = DB::transaction(function () use ($identity): User {
                $user = User::query()->create([
                    'name' => $identity->name ?? Str::before((string) $identity->email, '@'),
                    'email' => $identity->email,
                    'password' => null,
                ]);

                if ($identity->emailTrusted) {
                    $user->forceFill(['email_verified_at' => now()])->save();
                }

                $this->connect->handle($user, $identity, 'created');

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw self::mustConnect('An account with the address was created at the same moment.');
        }

        // Emails the verification link when the address still needs proving.
        event(new Registered($user));

        return $user;
    }

    private static function mustConnect(string $detail): SsoException
    {
        return new SsoException(
            SsoSettings::only()
                ? __('A LineLedger account already uses your email address, but isn\'t connected to your sign-in. Ask your administrator.')
                : __('A LineLedger account already uses your email address. Log in the way you usually do, then connect single sign-on under Settings → Security. If you can\'t, ask your administrator.'),
            $detail,
        );
    }
}
