<?php

use App\Actions\Sso\ConnectSsoIdentity;
use App\Enums\SecurityEvent;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserIdentity;
use App\Support\SiteSettings;
use App\Support\Sso\OidcUser;
use App\Support\Sso\SsoSettings;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Support\Sso\FakeOidcProvider;

/*
| Signing in through the identity provider: who it signs in, and every answer
| from the provider that must sign nobody in.
*/

function lastSsoFailure(): string
{
    return (string) (SecurityLog::query()->where('event', SecurityEvent::SsoFailed->value)->latest('id')->first()?->metadata['detail'] ?? '');
}

it('does not exist until it is switched on', function () {
    FakeOidcProvider::install();
    config(['sso.enabled' => false]);

    $this->get(route('sso.redirect'))->assertNotFound();
    $this->get(route('sso.callback'))->assertNotFound();
    $this->get(route('login'))->assertOk()->assertDontSee('Example ID');
    $this->get(route('register'))->assertOk()->assertDontSee('Example ID');

    expect(SsoSettings::active())->toBeFalse();
});

it('offers the provider beside the password form', function () {
    FakeOidcProvider::install();

    $this->get(route('login'))->assertOk()->assertSee('Continue with Example ID')->assertSee('data-test="login-button"', false);
    $this->get(route('register'))->assertOk()->assertSee('Continue with Example ID');
});

it('asks the provider for a code with PKCE, state and nonce', function () {
    $provider = FakeOidcProvider::install();

    $provider->follow((string) $this->get(route('sso.redirect'))->headers->get('Location'));

    expect($provider->authorization)
        ->toMatchArray([
            'response_type' => 'code',
            'client_id' => FakeOidcProvider::CLIENT_ID,
            'redirect_uri' => SsoSettings::redirectUri(),
            'scope' => 'openid profile email',
            'code_challenge_method' => 'S256',
        ])
        ->toHaveKeys(['state', 'nonce', 'code_challenge'])
        ->not->toHaveKey('prompt');
});

it('signs in someone already connected, whatever their address says now', function () {
    $provider = FakeOidcProvider::install();
    $user = connectedSsoUser();

    $provider->signIn(['email' => 'renamed@example.com', 'email_verified' => false])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect($user->ssoIdentity()->sole()->last_login_at)->not->toBeNull()
        ->and($user->fresh()->email)->toBe($user->email);
});

it('tells subjects that differ only by case apart', function () {
    $provider = FakeOidcProvider::install(['createAccounts' => false]);
    connectedSsoUser(subject: 'AbCdEf');

    $provider->signIn(['sub' => 'abcdef'])->assertRedirect(route('login'));

    $this->assertGuest();
});

it('connects an account whose address is proven on both sides', function () {
    $provider = FakeOidcProvider::install();
    $user = User::factory()->create(['email' => 'Sam@Example.com']);

    $provider->signIn(['email' => 'sam@example.COM']);

    $this->assertAuthenticatedAs($user);
    expect($user->ssoIdentity()->sole()->subject)->toBe('subject-1')
        ->and(SecurityLog::query()->where('event', SecurityEvent::SsoConnected->value)->sole()->metadata['how'])->toBe('email');
});

it('connects by address when the admin trusts the provider\'s addresses', function () {
    $provider = FakeOidcProvider::install(['trustEmail' => true]);
    $user = User::factory()->create(['email' => 'sam@example.com']);

    $provider->signIn(['email_verified' => null]);

    $this->assertAuthenticatedAs($user);
});

it('never connects an account on weaker evidence', function (Closure $account, array $claims, string $why) {
    $provider = FakeOidcProvider::install();
    $user = $account();

    $provider->signIn($claims)->assertRedirect(route('login'));

    $this->assertGuest();
    $this->get(route('login'))->assertSee('already uses your email address');
    expect(lastSsoFailure())->toContain($why)
        ->and(UserIdentity::query()->where('subject', 'subject-1')->exists())->toBeFalse()
        ->and(User::query()->whereKey($user)->exists())->toBeTrue();
})->with([
    'address not verified by the provider' => [fn () => User::factory()->create(['email' => 'sam@example.com']), ['email_verified' => false], 'verified'],
    'provider silent about it' => [fn () => User::factory()->create(['email' => 'sam@example.com']), ['email_verified' => null], 'verified'],
    'account address never verified' => [fn () => User::factory()->unverified()->create(['email' => 'sam@example.com']), [], 'never verified'],
    'site admin' => [fn () => User::factory()->siteAdmin()->create(['email' => 'sam@example.com']), [], 'site admin'],
    'disabled account' => [function () {
        $user = User::factory()->create(['email' => 'sam@example.com']);
        $user->forceFill(['disabled_at' => now()])->save();

        return $user;
    }, [], 'disabled'],
    'address reused for someone new' => [fn () => connectedSsoUser(['email' => 'sam@example.com'], 'predecessor'), [], 'someone else'],
]);

it('connects again by address after the client changes', function () {
    $provider = FakeOidcProvider::install();
    $user = User::factory()->create(['email' => 'sam@example.com']);
    app(ConnectSsoIdentity::class)->handle($user, new OidcUser(FakeOidcProvider::ISSUER, 'old-client', 'old-subject'), 'test');

    $provider->signIn();

    $this->assertAuthenticatedAs($user);
    expect($user->ssoIdentity()->sole()->subject)->toBe('subject-1');
});

it('does not mistake an address that differs by an accent', function () {
    $provider = FakeOidcProvider::install(['trustEmail' => true, 'createAccounts' => false]);
    // MySQL's collation finds this account when asked for the plain address.
    User::factory()->create(['email' => 'sàm@example.com']);

    $provider->signIn()->assertRedirect(route('login'));

    $this->assertGuest();
    expect(UserIdentity::query()->count())->toBe(0);
});

it('creates an account with no password and no organization', function () {
    Notification::fake();
    $provider = FakeOidcProvider::install();
    SiteSettings::set('registrations_enabled', false);

    $provider->signIn()->assertRedirect();

    $user = User::query()->where('email', 'sam@example.com')->sole();
    $this->assertAuthenticatedAs($user);
    expect($user->name)->toBe('Sam Example')
        ->and($user->hasPassword())->toBeFalse()
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->site_admin)->toBeFalsy()
        ->and($user->companies()->count())->toBe(0);
    Notification::assertNothingSentTo($user);

    // It still has to accept the terms, like anyone who signs up.
    $this->get(route('welcome.create-company'))->assertRedirect(route('legal.accept'));
});

it('makes a new account prove an address the provider does not vouch for', function () {
    Notification::fake();
    $provider = FakeOidcProvider::install();

    $provider->signIn(['email_verified' => false]);

    $user = User::query()->where('email', 'sam@example.com')->sole();
    expect($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentTo($user, VerifyEmail::class);
});

it('refuses a password sign-in to an account without one', function (string $password) {
    $provider = FakeOidcProvider::install();
    $provider->signIn();
    $this->post(route('logout'));

    $this->post(route('login.store'), ['email' => 'sam@example.com', 'password' => $password]);

    $this->assertGuest();
})->with(['password', ' ', 'null']);

it('turns strangers away when it may not create accounts', function () {
    $provider = FakeOidcProvider::install(['createAccounts' => false]);

    $provider->signIn()->assertRedirect(route('login'));

    $this->assertGuest();
    $this->get(route('login'))->assertSee('There is no LineLedger account for sam@example.com');
    expect(User::query()->count())->toBe(0);
});

it('turns away a stranger without an address', function () {
    FakeOidcProvider::install()->signIn(['email' => null, 'name' => 'No Address'])->assertRedirect(route('login'));

    $this->assertGuest();
    expect(User::query()->count())->toBe(0);
});

it('reads the profile from the user information endpoint when the token has none', function () {
    $provider = FakeOidcProvider::install();
    $provider->userInfo = ['sub' => 'subject-1', 'email' => 'sam@example.com', 'email_verified' => true, 'name' => 'From Profile'];

    $provider->signIn(['email' => null, 'email_verified' => null, 'name' => null]);

    expect(User::query()->sole())->name->toBe('From Profile')->hasVerifiedEmail()->toBeTrue();
});

it('refuses user information about somebody else', function () {
    $provider = FakeOidcProvider::install();
    $provider->userInfo = ['sub' => 'another', 'email' => 'boss@example.com', 'email_verified' => true];

    $provider->signIn(['email' => null])->assertRedirect(route('login'));

    $this->assertGuest();
});

it('does not let email_verified speak for another claim', function () {
    $provider = FakeOidcProvider::install(['emailClaim' => 'preferred_username']);
    User::factory()->create(['email' => 'boss@example.com']);

    $provider->signIn(['preferred_username' => 'boss@example.com', 'email' => 'sam@example.com', 'email_verified' => true]);

    $this->assertGuest();
});

it('still asks for the two-factor code', function () {
    $provider = FakeOidcProvider::install();
    $user = connectedSsoUser();
    $user->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('["code-1"]'), 'two_factor_confirmed_at' => now()])->save();

    $provider->signIn()->assertRedirect(route('two-factor.login'));
    $this->assertGuest();

    $this->post(route('two-factor.login.store'), ['recovery_code' => 'code-1'])->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($user);
});

it('refuses a disabled account', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser()->forceFill(['disabled_at' => now()])->save();

    $provider->signIn()->assertRedirect(route('login'));

    $this->assertGuest();
    $this->get(route('login'))->assertSee('This account has been disabled');
});

it('never swaps the account of a session that signed in meanwhile', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $other = User::factory()->create();

    $leaving = $this->get(route('sso.redirect'));
    $this->actingAs($other);
    $provider->return($leaving);

    $this->assertAuthenticatedAs($other);
});

it('signs nobody in on an ID token that fails a check', function (Closure $break, string $why) {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $claims = $break($provider) ?? [];

    $provider->signIn($claims)->assertRedirect(route('login'))->assertSessionHas('sso_error');

    $this->assertGuest();
    expect(lastSsoFailure())->toContain($why);
})->with([
    'another issuer' => [fn () => ['iss' => 'https://evil.example.test'], 'issued by someone else'],
    'another audience' => [fn () => ['aud' => 'another-app'], 'another application'],
    'another authorized party' => [fn () => ['aud' => ['lineledger', 'x'], 'azp' => 'x'], 'issued to another application'],
    'several audiences, no authorized party' => [fn () => ['aud' => ['lineledger', 'x']], 'several applications'],
    'another nonce' => [fn () => ['nonce' => 'replayed'], 'answer this sign-in'],
    'no nonce' => [fn () => ['nonce' => null], 'answer this sign-in'],
    'expired' => [fn () => ['exp' => now()->subMinutes(2)->timestamp], 'Expired token'],
    'no expiry' => [fn () => ['exp' => null], 'never expires'],
    'issued in the future' => [fn () => ['iat' => now()->addHour()->timestamp], 'iat'],
    'no subject' => [fn () => ['sub' => null], 'who the person is'],
    'a forged signature' => [function (FakeOidcProvider $p) {
        $p->forged = true;
    }, 'Signature verification failed'],
    'no signature' => [function (FakeOidcProvider $p) {
        $p->algorithm = 'none';
    }, 'signed with none'],
    'a shared-secret signature' => [function (FakeOidcProvider $p) {
        $p->algorithm = 'HS256';
    }, 'signed with HS256'],
    'a key nobody published' => [function (FakeOidcProvider $p) {
        $p->publishedKeyId = 'other';
    }, 'doesn\'t publish'],
]);

it('accepts a provider that leaves the algorithm out of its keys, as Microsoft does', function () {
    $provider = FakeOidcProvider::install();
    $provider->publishAlgorithm = false;
    $user = connectedSsoUser();

    $provider->signIn();

    $this->assertAuthenticatedAs($user);
});

it('fetches the keys again when the provider has replaced them', function () {
    $provider = FakeOidcProvider::install();
    $user = connectedSsoUser();
    $provider->signIn();
    $this->post(route('logout'));

    $provider->keyId = 'key-2';
    $provider->signIn();

    $this->assertAuthenticatedAs($user);
});

it('sends the secret in the header when that is all the provider takes', function () {
    $provider = FakeOidcProvider::install();
    $provider->discovery = ['token_endpoint_auth_methods_supported' => ['client_secret_basic']];
    $user = connectedSsoUser();

    $provider->signIn();

    $this->assertAuthenticatedAs($user);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/token') && ! isset($request['client_secret']));
});

it('takes each answer once, and only in the browser that asked', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();

    $provider->signIn();
    $this->post(route('logout'));

    $provider->callback()->assertRedirect(route('login'));
    $this->assertGuest();

    $provider->callback(['state' => 'made-up'])->assertRedirect(route('login'));
    $this->assertGuest();
});

it('forgets a sign-in left open too long', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $leaving = $this->get(route('sso.redirect'));

    $this->travel(11)->minutes();
    $provider->return($leaving)->assertRedirect(route('login'));

    $this->assertGuest();
});

it('explains a cancelled sign-in and a provider that is down', function () {
    $provider = FakeOidcProvider::install();
    $provider->follow((string) $this->get(route('sso.redirect'))->headers->get('Location'));

    $provider->callback(['code' => null, 'error' => 'access_denied'])->assertSessionHas('sso_error', 'The sign-in was cancelled or your provider didn\'t allow it.');

    cache()->flush();
    $provider->down = true;
    $this->get(route('sso.redirect'))->assertRedirect(route('login'))->assertSessionHas('sso_error');
    $this->get(route('login'))->assertOk();
});

it('refuses a discovery document it should not trust', function (array $discovery, string $why) {
    $provider = FakeOidcProvider::install();
    $provider->discovery = $discovery;
    config(['app.url' => 'https://localhost']);

    $this->get(route('sso.redirect'))->assertRedirect()->assertSessionHas('sso_error');

    expect(lastSsoFailure())->toContain($why);
})->with([
    'for another issuer, as Microsoft\'s shared addresses are' => [['issuer' => 'https://login.example.test/{tenantid}/v2.0'], 'not https://id.example.test'],
    'keys over plain HTTP' => [['jwks_uri' => 'http://id.example.test/keys'], 'https://'],
    'no token endpoint' => [['token_endpoint' => null], 'no token_endpoint'],
]);

it('starts on the address the provider returns to', function () {
    FakeOidcProvider::install();
    config(['app.url' => 'https://books.example.test']);

    $this->get('http://localhost/auth/sso/redirect')->assertRedirect('https://books.example.test/auth/sso/redirect');
});

it('stays reachable during site maintenance', function () {
    $provider = FakeOidcProvider::install();
    $admin = connectedSsoUser(['site_admin' => true]);
    SiteSettings::set('maintenance_mode', true);

    $provider->signIn();

    $this->assertAuthenticatedAs($admin);
});
