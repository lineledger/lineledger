<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\RedirectIfTwoFactorAuthenticatable;
use App\Actions\Sso\ConnectSsoIdentity;
use App\Actions\Sso\ResolveSsoUser;
use App\Enums\SecurityEvent;
use App\Exceptions\Sso\SsoException;
use App\Http\Controllers\Controller;
use App\Http\Responses\LoginResponse;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use App\Services\Sso\OidcClient;
use App\Services\Sso\SsoSessions;
use App\Support\Http\CanonicalUrl;
use App\Support\Sso\OidcUser;
use App\Support\Sso\SsoAdmission;
use App\Support\Sso\SsoAttempt;
use App\Support\Sso\SsoProvider;
use App\Support\Sso\SsoPurpose;
use App\Support\Sso\SsoSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends people to the identity provider and takes them back: to sign in, to
 * connect their account (started from Settings → Security), or to confirm it's
 * still them where others would enter a password.
 */
class SsoController extends Controller
{
    /** How far the provider's clock may be behind ours when it says someone just signed in. */
    private const CLOCK_SKEW_SECONDS = 60;

    /** Session key for the message shown when single sign-on doesn't go through. */
    public const ERROR = 'sso_error';

    public function __construct(
        private readonly OidcClient $client,
        private readonly SecurityLogRecorder $recorder,
        private readonly SsoSessions $sessions,
    ) {}

    public function redirect(Request $request): RedirectResponse
    {
        return $this->onCanonicalHost($request, 'sso.redirect')
            ?? $this->leave($request, SsoPurpose::Login);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $parameters = $request->boolean('tab') ? ['tab' => 1] : [];

        return $this->onCanonicalHost($request, 'sso.confirm', $parameters)
            ?? $this->leave($request, SsoPurpose::Confirm, $request->user('web'), $request->boolean('tab'));
    }

    public function callback(Request $request, ResolveSsoUser $resolve, ConnectSsoIdentity $connect): Response|View
    {
        $attempt = SsoAttempt::take($request->session(), $request->query('state'));

        if ($attempt === null) {
            return $this->failed($request, null, new SsoException(
                __('That sign-in took too long or was started in another browser. Please try again.'),
                'No open attempt in this session matches the state.',
            ));
        }

        try {
            $provider = $this->provider();
            $identity = $this->client->identify($provider, $attempt, $this->code($request));

            // Before anything is looked up, created or connected.
            SsoAdmission::ensure($provider, $identity);

            return match ($attempt->purpose) {
                SsoPurpose::Login => $this->logIn($request, $resolve, $provider, $identity),
                SsoPurpose::Link => $this->link($request, $attempt, $connect, $identity),
                SsoPurpose::Confirm => $this->confirmed($request, $attempt, $identity),
            };
        } catch (SsoException $e) {
            return $this->failed($request, $attempt, $e, $identity->email ?? null);
        }
    }

    /**
     * The provider says someone logged out there (OpenID Connect Back-Channel
     * Logout 1.0): their logins through it end here too. Answers 200, or 400
     * for a token that doesn't check out; never cached.
     */
    public function backchannelLogout(Request $request): Response
    {
        // From the body, as the spec sends it: never the address, which ends up in logs.
        $token = $request->request->get('logout_token');

        try {
            if (! is_string($token) || $token === '' || strlen($token) > 16384) {
                throw SsoException::provider('The request has no logout_token.');
            }

            $logout = $this->client->verifyLogoutToken($this->provider(), $token);
        } catch (SsoException $e) {
            // Not in the security log: anyone can post here.
            Log::warning('Single sign-on: a logout notice from the provider was refused', ['detail' => $e->detail]);

            return response()->json(['error' => 'invalid_request'], 400)->header('Cache-Control', 'no-store');
        }

        foreach ($this->sessions->endFromProvider($logout) as $userId => $count) {
            $this->recorder->record(SecurityEvent::SsoLoggedOutByProvider, User::query()->find($userId), metadata: ['sessions' => $count]);
        }

        return response()->noContent(200)->header('Cache-Control', 'no-store');
    }

    private function leave(Request $request, SsoPurpose $purpose, ?User $user = null, bool $inTab = false): RedirectResponse
    {
        $attempt = SsoAttempt::start($request->session(), $purpose, $user?->id, $inTab);

        try {
            return redirect()->away($this->client->authorizationUrl($this->provider(), $attempt));
        } catch (SsoException $e) {
            return $this->failed($request, $attempt, $e);
        }
    }

    /**
     * The rest is what Fortify's login pipeline does once a password checks out:
     * refuse a disabled account, ask for two-factor, start a new session.
     */
    private function logIn(Request $request, ResolveSsoUser $resolve, SsoProvider $provider, OidcUser $identity): Response
    {
        // Signed in since, in another tab. Never swap accounts inside a session:
        // it carries what the first person confirmed.
        if (Auth::guard('web')->check()) {
            return app(LoginResponse::class)->toResponse($request);
        }

        $user = $resolve->handle($provider, $identity);

        if ($user->isDisabled()) {
            throw new SsoException(
                __('This account has been disabled. Contact support if you believe this is a mistake.'),
                'The account is disabled.',
            );
        }

        $challenge = app(RedirectIfTwoFactorAuthenticatable::class)->challenge($request, $user);

        if ($challenge !== null) {
            // The challenge reads "remember me" off this request, which is only
            // the provider's answer. Single sign-on never remembers anybody.
            $request->session()->put('login.remember', false);
            $this->sessions->start($request, $user, $identity, awaitingTwoFactor: true);

            return $challenge;
        }

        // Noted first: a login that can't be noted mustn't happen, or nothing could end it.
        $this->sessions->start($request, $user, $identity);
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return app(LoginResponse::class)->toResponse($request);
    }

    private function link(Request $request, SsoAttempt $attempt, ConnectSsoIdentity $connect, OidcUser $identity): Response
    {
        $connect->handle($this->owner($request, $attempt), $identity, 'settings');

        return redirect()->route('security.edit')->with('sso_connected', true);
    }

    /**
     * Counts as a password confirmation only when the person at the keyboard
     * just entered the credentials of the identity this account is connected to.
     * A provider that won't say when they did proves nothing.
     */
    private function confirmed(Request $request, SsoAttempt $attempt, OidcUser $identity): Response|View
    {
        $user = $this->owner($request, $attempt);
        $own = $user->ssoIdentity;

        if ($own === null || ! hash_equals($own->identity_hash, $identity->identityHash())) {
            throw new SsoException(
                __('You signed in as someone else. Confirm with the sign-in connected to this account.'),
                'The confirmation came from an identity that isn\'t the account\'s.',
            );
        }

        if ($identity->authTime === null) {
            throw SsoException::provider('The ID token has no auth_time claim, so a confirmation can\'t be trusted. In Microsoft Entra ID, add it under Token configuration → Optional claims.');
        }

        if ($identity->authTime < $attempt->startedAt - self::CLOCK_SKEW_SECONDS) {
            throw new SsoException(
                __('Your provider didn\'t ask you to sign in again. Please try once more.'),
                'auth_time is from before the confirmation was asked for.',
            );
        }

        $request->session()->passwordConfirmed();
        $this->sessions->refresh($request, $user, $identity);

        return $attempt->inTab
            ? response()->view('pages::auth.sso-confirmed')
            : redirect()->intended(route('security.edit'));
    }

    private function owner(Request $request, SsoAttempt $attempt): User
    {
        $user = $request->user('web');

        if (! $user instanceof User || $user->id !== $attempt->userId) {
            throw new SsoException(
                __('You\'re no longer signed in to the account that started this. Please try again.'),
                'The session\'s user changed during the attempt.',
            );
        }

        return $user;
    }

    private function code(Request $request): string
    {
        $error = $request->query('error');

        if (is_string($error)) {
            throw new SsoException(
                $error === 'access_denied'
                    ? __('The sign-in was cancelled or your provider didn\'t allow it.')
                    : SsoException::provider('')->getMessage(),
                'The provider answered with the error '.mb_substr($error, 0, 60).'.',
            );
        }

        $code = $request->query('code');

        if (! is_string($code) || $code === '') {
            throw SsoException::provider('The provider sent back neither a code nor an error.');
        }

        return $code;
    }

    private function provider(): SsoProvider
    {
        return SsoSettings::provider()
            ?? throw new SsoException(__('Single sign-on isn\'t set up yet.'), 'No provider is configured.');
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function onCanonicalHost(Request $request, string $route, array $parameters = []): ?RedirectResponse
    {
        return SsoSettings::onCanonicalHost($request)
            ? null
            : redirect()->away(CanonicalUrl::route($route, $parameters));
    }

    private function failed(Request $request, ?SsoAttempt $attempt, SsoException $e, ?string $email = null): RedirectResponse
    {
        $purpose = $attempt->purpose ?? SsoPurpose::Login;
        $user = $request->user('web');

        Log::warning('Single sign-on failed', ['purpose' => $purpose->value, 'detail' => $e->detail, 'user_id' => $user?->id]);

        $this->recorder->record(
            SecurityEvent::SsoFailed,
            $user,
            $email,
            ['purpose' => $purpose->value, 'detail' => mb_substr($e->detail, 0, 500)],
        );

        $to = match (true) {
            $user === null => 'login',
            $purpose === SsoPurpose::Confirm => 'password.confirm',
            default => 'security.edit',
        };

        return redirect()->route($to)->with(self::ERROR, $e->getMessage());
    }
}
