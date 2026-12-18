<?php

namespace App\Services\Sso;

use App\Http\Middleware\EndEndedSsoSession;
use App\Models\SsoSession;
use App\Models\User;
use App\Support\Sso\OidcLogout;
use App\Support\Sso\OidcUser;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The logins made through the identity provider, so that logging out at either
 * end logs out at the other.
 *
 * Each has an {@see SsoSession} row, and the browser's session holds only a
 * random reference to it. Deleting the row ends the login: on the next request
 * {@see EndEndedSsoSession} logs the browser out. That works
 * on any session driver and however often the session ID changes, and a request
 * already in flight can't bring an ended login back, as rewriting a session row
 * could.
 *
 * Logins by password or passkey have no row, and logging out at the provider
 * leaves them alone.
 */
class SsoSessions
{
    /** Session key: the reference of the login this session is. */
    public const CURRENT = 'sso.session';

    /** Session key: a login still waiting on its two-factor code. */
    public const PENDING = 'sso.pending';

    /** How often a login's last activity is written down, at most. */
    private const TOUCH_SECONDS = 300;

    /**
     * Note a login the provider just vouched for. One still waiting on its
     * two-factor code counts once the code is given ({@see promote()}).
     */
    public function start(Request $request, User $user, OidcUser $identity, bool $awaitingTwoFactor = false): void
    {
        $this->forgetPending($request);

        $reference = Str::random(64);

        SsoSession::query()->create([
            'reference_hash' => self::hash($reference),
            'user_id' => $user->id,
            'issuer' => $identity->issuer,
            'identity_hash' => $identity->identityHash(),
            'sid_hash' => $identity->sessionId !== null ? SsoSession::sidHashFor($identity->issuer, $identity->sessionId) : null,
            'id_token' => (string) $identity->idToken,
            'last_seen_at' => now(),
        ]);

        $request->session()->put(
            $awaitingTwoFactor ? self::PENDING : self::CURRENT,
            $awaitingTwoFactor ? ['reference' => $reference, 'user_id' => $user->id] : $reference,
        );
    }

    /**
     * The two-factor code was given: a login the provider started is now one,
     * if it's for the same person. Anything else that waited is dropped.
     */
    public function promote(Request $request, User $user): void
    {
        $pending = $request->session()->pull(self::PENDING);

        if (! is_array($pending) || ! is_string($pending['reference'] ?? null)) {
            return;
        }

        if (($pending['user_id'] ?? null) !== $user->id) {
            SsoSession::query()->where('reference_hash', self::hash($pending['reference']))->delete();

            return;
        }

        $request->session()->put(self::CURRENT, $pending['reference']);
    }

    /**
     * Someone is logging in another way: whatever the provider started in this
     * browser and left at the two-factor code isn't theirs.
     */
    public function forgetPending(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $pending = $request->session()->pull(self::PENDING);

        if (is_array($pending) && is_string($pending['reference'] ?? null)) {
            SsoSession::query()->where('reference_hash', self::hash($pending['reference']))->delete();
        }
    }

    /**
     * Whether this session is a login through the provider that is still on.
     * Null when it isn't one at all.
     */
    public function stillOn(Request $request, User $user): ?bool
    {
        $reference = $request->session()->get(self::CURRENT);

        if (! is_string($reference)) {
            return null;
        }

        $login = SsoSession::query()->where('reference_hash', self::hash($reference))->first();

        if ($login === null || $login->user_id !== $user->id) {
            return false;
        }

        if ($login->last_seen_at->lt(now()->subSeconds(self::TOUCH_SECONDS))) {
            $login->forceFill(['last_seen_at' => now()])->save();
        }

        return true;
    }

    /**
     * Confirming with the provider gave a newer ID token, and maybe a new
     * provider session: log out with those.
     */
    public function refresh(Request $request, User $user, OidcUser $identity): void
    {
        $reference = $request->session()->get(self::CURRENT);

        if (! is_string($reference) || $identity->idToken === null) {
            return;
        }

        SsoSession::query()
            ->where('reference_hash', self::hash($reference))
            ->where('user_id', $user->id)
            ->where('identity_hash', $identity->identityHash())
            ->first()
            ?->update([
                'id_token' => $identity->idToken,
                'sid_hash' => $identity->sessionId !== null ? SsoSession::sidHashFor($identity->issuer, $identity->sessionId) : null,
                'last_seen_at' => now(),
            ]);
    }

    /**
     * This session is logging out: end its login and hand it back, to log out
     * at the provider with.
     */
    public function endCurrent(Request $request): ?SsoSession
    {
        if (! $request->hasSession()) {
            return null;
        }

        $this->forgetPending($request);
        $reference = $request->session()->pull(self::CURRENT);

        if (! is_string($reference)) {
            return null;
        }

        $login = SsoSession::query()->where('reference_hash', self::hash($reference))->first();
        $login?->delete();

        return $login;
    }

    /**
     * The provider says someone logged out there. With its session named, that
     * login ends; with only the person named, all of theirs.
     *
     * @return Collection<int, int> how many logins ended, by user ID
     */
    public function endFromProvider(OidcLogout $logout): Collection
    {
        $logins = SsoSession::query()
            ->where('issuer', $logout->issuer)
            ->when($logout->sidHash !== null, fn ($query) => $query->where('sid_hash', $logout->sidHash))
            ->when($logout->identityHash !== null, fn ($query) => $query->where('identity_hash', $logout->identityHash))
            ->get(['id', 'user_id']);

        // A login whose ID token named no provider session can't be matched by
        // one: with the person named too, it ends rather than outlives the logout.
        if ($logins->isEmpty() && $logout->sidHash !== null && $logout->identityHash !== null) {
            $logins = SsoSession::query()
                ->where('issuer', $logout->issuer)
                ->where('identity_hash', $logout->identityHash)
                ->whereNull('sid_hash')
                ->get(['id', 'user_id']);
        }

        SsoSession::query()->whereKey($logins->modelKeys())->delete();

        return $logins->countBy('user_id');
    }

    /**
     * Everyone else signed in as this person is being logged out: their logins
     * through the provider end too, whatever the session driver.
     */
    public function endOthers(Session $session, User $user): void
    {
        $reference = $session->get(self::CURRENT);

        SsoSession::query()
            ->where('user_id', $user->id)
            ->when(is_string($reference), fn ($query) => $query->where('reference_hash', '!=', self::hash($reference)))
            ->delete();
    }

    /**
     * Forget logins whose session has surely expired by now.
     */
    public function prune(): int
    {
        $idleMinutes = (int) config('session.lifetime', 120) + 60;

        return SsoSession::query()->where('last_seen_at', '<', now()->subMinutes($idleMinutes))->delete();
    }

    private static function hash(string $reference): string
    {
        return hash('sha256', $reference);
    }
}
