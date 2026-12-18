<?php

use App\Enums\SecurityEvent;
use App\Models\SecurityLog;
use App\Models\SsoSession;
use App\Models\User;
use App\Models\UserIdentity;
use App\Services\Security\AccessRevoker;
use App\Services\Sso\SsoSessions;
use App\Support\Sso\SsoSettings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\Sso\FakeOidcProvider;

/*
| Logging out at one end logs out at the other: here, LineLedger sends the
| person to the provider to log out there too (RP-Initiated Logout); there, the
| provider posts a logout token and the login here ends (Back-Channel Logout).
*/

/** Where logging out sent the browser, split into address and query. */
function providerLogout(string $location): array
{
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return [strtok($location, '?'), $query];
}

/** Forget who is signed in, so the next request reads it from the session again. */
function nextRequest(): void
{
    Auth::forgetGuards();
}

it('logs out at the provider too, with the ID token as the hint', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn();
    $login = SsoSession::query()->sole();

    $response = $this->post(route('logout'));

    $this->assertGuest();
    [$endpoint, $query] = providerLogout((string) $response->headers->get('Location'));

    expect($endpoint)->toBe(FakeOidcProvider::ISSUER.'/logout')
        ->and($query['client_id'])->toBe(FakeOidcProvider::CLIENT_ID)
        ->and($query['post_logout_redirect_uri'])->toBe(SsoSettings::postLogoutRedirectUri())
        ->and($query['id_token_hint'])->toBe($login->id_token)
        ->and($query['id_token_hint'])->toStartWith('eyJ')
        ->and(SsoSession::query()->count())->toBe(0);
});

it('keeps the ID token encrypted at rest', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn();

    $raw = DB::table('sso_sessions')->value('id_token');
    $token = SsoSession::query()->sole()->id_token;

    expect($token)->toStartWith('eyJ')
        ->and($raw)->not->toBe($token)->not->toContain(explode('.', $token)[1])
        ->and(Crypt::decryptString($raw))->toBe($token);
});

it('logs out only here after a password login', function () {
    FakeOidcProvider::install();
    $user = User::factory()->create();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    $this->assertAuthenticatedAs($user);

    $this->post(route('logout'))->assertRedirect('/');

    expect(SsoSession::query()->count())->toBe(0);
});

it('logs out only here when the provider offers no logout', function () {
    $provider = FakeOidcProvider::install();
    $provider->discovery = ['end_session_endpoint' => null];
    connectedSsoUser();
    $provider->signIn();

    $this->post(route('logout'))->assertRedirect('/');

    $this->assertGuest();
});

it('logs out here even when the provider can\'t be reached', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn();
    Cache::flush();
    $provider->down = true;

    $this->post(route('logout'))->assertRedirect('/');

    $this->assertGuest();
});

it('logs out only here once the provider has changed', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn();
    SsoSession::query()->update(['issuer' => 'https://old.example.test']);

    $this->post(route('logout'))->assertRedirect('/');

    $this->assertGuest();
});

it('answers a JSON logout without sending anyone anywhere', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn();

    $this->postJson(route('logout'))->assertNoContent();

    $this->assertGuest();
});

it('counts a login waiting on its two-factor code only once the code is given', function () {
    $provider = FakeOidcProvider::install();
    $user = connectedSsoUser();
    $user->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('["code-1"]'), 'two_factor_confirmed_at' => now()])->save();

    $provider->signIn()->assertRedirect(route('two-factor.login'));
    expect(session(SsoSessions::CURRENT))->toBeNull();

    $this->post(route('two-factor.login.store'), ['recovery_code' => 'code-1']);

    $this->assertAuthenticatedAs($user);
    expect(session(SsoSessions::CURRENT))->toBeString();
    expect(providerLogout((string) $this->post(route('logout'))->headers->get('Location'))[0])->toBe(FakeOidcProvider::ISSUER.'/logout');
});

it('doesn\'t count a password login that follows an abandoned single sign-on', function () {
    $provider = FakeOidcProvider::install();
    $user = connectedSsoUser();
    $user->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('["code-1"]'), 'two_factor_confirmed_at' => now()])->save();
    $provider->signIn()->assertRedirect(route('two-factor.login'));

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));
    $this->post(route('two-factor.login.store'), ['recovery_code' => 'code-1']);

    $this->assertAuthenticatedAs($user);
    expect(session(SsoSessions::CURRENT))->toBeNull()
        ->and(SsoSession::query()->count())->toBe(0);
    $this->post(route('logout'))->assertRedirect('/');
});

it('lets logout forms lead to the provider under the security policy', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn();

    $policy = (string) $this->get(route('profile.edit'))->headers->get('Content-Security-Policy-Report-Only');

    expect($policy)->toContain("form-action 'self' https://id.example.test;");
});

it('leaves the security policy alone without single sign-on', function () {
    config(['sso.enabled' => false]);

    $policy = (string) $this->get(route('login'))->headers->get('Content-Security-Policy-Report-Only');

    expect($policy)->toContain("form-action 'self';");
});

it('ends the login here when the provider says the person logged out there', function () {
    $provider = FakeOidcProvider::install();
    $user = connectedSsoUser();
    $provider->signIn();

    $provider->logOutAtProvider()->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    expect(SsoSession::query()->count())->toBe(0);
    expect(SecurityLog::query()->where('event', SecurityEvent::SsoLoggedOutByProvider->value)->sole())
        ->user_id->toBe($user->id)
        ->metadata->toMatchArray(['sessions' => 1]);

    nextRequest();
    $this->get(route('profile.edit'))->assertRedirect(route('login'));
    $this->assertGuest();
});

it('ends only the provider session the token names', function () {
    $provider = FakeOidcProvider::install();
    $user = connectedSsoUser();
    $provider->signIn(['sid' => 'session-a']);
    $other = SsoSession::query()->sole()->replicate()->fill(['reference_hash' => str_repeat('b', 64), 'sid_hash' => SsoSession::sidHashFor(FakeOidcProvider::ISSUER, 'session-b')]);
    $other->save();

    $provider->logOutAtProvider(['sid' => 'session-b'])->assertOk();

    expect(SsoSession::query()->pluck('id')->all())->not->toContain($other->id)->toHaveCount(1);
    nextRequest();
    $this->get(route('profile.edit'))->assertOk();
    $this->assertAuthenticatedAs($user);
});

it('ends every login of the person when the token names only them', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $someoneElse = connectedSsoUser(subject: 'subject-2');
    $provider->signIn(['sid' => 'session-a']);
    SsoSession::query()->sole()->replicate()->fill(['reference_hash' => str_repeat('b', 64), 'sid_hash' => null])->save();
    SsoSession::query()->create([
        'reference_hash' => str_repeat('c', 64), 'user_id' => $someoneElse->id, 'issuer' => FakeOidcProvider::ISSUER,
        'identity_hash' => UserIdentity::hashFor(FakeOidcProvider::ISSUER, FakeOidcProvider::CLIENT_ID, 'subject-2'),
        'id_token' => 'token', 'last_seen_at' => now(),
    ]);

    $provider->logOutAtProvider(['sid' => null])->assertOk();

    expect(SsoSession::query()->sole()->user_id)->toBe($someoneElse->id);
});

it('leaves password logins of the same person alone', function () {
    $provider = FakeOidcProvider::install();
    $user = connectedSsoUser();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

    $provider->logOutAtProvider(['sid' => null])->assertOk();

    nextRequest();
    $this->get(route('profile.edit'))->assertOk();
    $this->assertAuthenticatedAs($user);
});

it('refuses a logout token that doesn\'t check out', function (array|Closure $claims, string $detail) {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn();
    Log::spy();
    // Times are worked out when the test runs, not when the file is loaded.
    $claims = $claims instanceof Closure ? $claims() : $claims;

    $provider->logOutAtProvider($claims)->assertStatus(400)->assertHeader('Cache-Control', 'no-store, private');

    expect(SsoSession::query()->count())->toBe(1);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($context['detail'], $detail));
})->with([
    'another issuer' => [['iss' => 'https://evil.example.test'], 'issued by someone else'],
    'another application' => [['aud' => 'someone-else'], 'for another application'],
    'expired' => [fn () => ['exp' => now()->subMinutes(5)->timestamp], 'Expired'],
    'no iat' => [['iat' => null], 'when it was issued'],
    'no exp' => [['exp' => null], 'never expires'],
    'no jti' => [['jti' => null], 'no ID of its own'],
    'no logout event' => [['events' => ['http://example.test/other' => new stdClass]], 'isn\'t a logout event'],
    'event not an object' => [['events' => ['http://schemas.openid.net/event/backchannel-logout' => 'yes']], 'isn\'t a logout event'],
    'a nonce' => [['nonce' => 'n'], 'carries a nonce'],
    'nobody named' => [['sub' => null, 'sid' => null], 'neither a person'],
    'for another application too' => [['aud' => [FakeOidcProvider::CLIENT_ID, 'other']], 'several applications'],
    'issued to another application' => [['azp' => 'other'], 'issued to another application'],
    'issued long ago' => [fn () => ['iat' => now()->subMinutes(30)->timestamp, 'exp' => now()->addMinute()->timestamp], 'too long ago'],
    'valid for too long' => [fn () => ['exp' => now()->addDay()->timestamp], 'valid for too long'],
]);

it('refuses a token typed as something other than a logout token', function (?string $type, bool $accepted) {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn();

    $this->post(route('sso.backchannel-logout'), ['logout_token' => $provider->logoutToken(type: $type)])
        ->assertStatus($accepted ? 200 : 400);
})->with([
    'logout+jwt, as Keycloak sends' => ['logout+jwt', true],
    'plain JWT' => ['JWT', true],
    'no type' => [null, true],
    'an access token' => ['at+jwt', false],
]);

it('refuses a logout token not signed with the provider\'s key', function (string $algorithm, bool $forged) {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn();

    $this->post(route('sso.backchannel-logout'), ['logout_token' => $provider->logoutToken([], $algorithm, $forged)])->assertStatus(400);

    expect(SsoSession::query()->count())->toBe(1);
})->with([
    'forged' => ['RS256', true],
    'alg none' => ['none', false],
    'signed with the client secret' => ['HS256', false],
]);

it('refuses an ID token posted as a logout token', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn();
    $idToken = SsoSession::query()->sole()->id_token;

    $this->post(route('sso.backchannel-logout'), ['logout_token' => $idToken])->assertStatus(400);

    expect(SsoSession::query()->count())->toBe(1);
});

it('refuses a logout token used before', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $token = $provider->logoutToken(['jti' => 'once']);

    $this->post(route('sso.backchannel-logout'), ['logout_token' => $token])->assertOk();
    $this->post(route('sso.backchannel-logout'), ['logout_token' => $token])->assertStatus(400);
});

it('refuses a request with no logout token, or no provider set up', function () {
    FakeOidcProvider::install();

    $this->post(route('sso.backchannel-logout'))->assertStatus(400);

    SsoSettings::forget();
    $this->post(route('sso.backchannel-logout'), ['logout_token' => 'x'])->assertStatus(400);
});

it('takes a logout token without a session or CSRF token, and starts none', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn();
    Auth::forgetGuards();
    $this->flushSession();

    $response = $this->post(route('sso.backchannel-logout'), ['logout_token' => $provider->logoutToken()])->assertOk();

    expect($response->headers->getCookies())->toBe([])
        ->and(SsoSession::query()->count())->toBe(0);
});

it('never reads the logout token from the address, which ends up in logs', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn();

    $this->post(route('sso.backchannel-logout', ['logout_token' => $provider->logoutToken()]))->assertStatus(400);

    expect(SsoSession::query()->count())->toBe(1);
});

it('ends a login whose ID token named no provider session when the person is named', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn(['sid' => null]);

    $provider->logOutAtProvider(['sid' => 'session-unknown-here'])->assertOk();

    expect(SsoSession::query()->count())->toBe(0);
});

it('ends the logins of someone a site admin cuts off, on any session driver', function () {
    $provider = FakeOidcProvider::install();
    $user = connectedSsoUser();
    $provider->signIn();
    config(['session.driver' => 'file']);

    app(AccessRevoker::class)->revokeForAccountDisabled($user);

    expect(SsoSession::query()->count())->toBe(0);
});

it('has no back-channel logout until it is switched on', function () {
    $provider = FakeOidcProvider::install();
    config(['sso.enabled' => false]);

    $this->post(route('sso.backchannel-logout'), ['logout_token' => $provider->logoutToken()])->assertNotFound();
});

it('keeps the newer ID token and provider session after a confirmation', function () {
    $provider = FakeOidcProvider::install();
    $user = connectedSsoUser(['password' => null]);
    $provider->signIn(['sid' => 'session-a']);
    $before = SsoSession::query()->sole()->id_token;

    $this->travel(5)->seconds();
    $provider->return($this->get(route('sso.confirm')), ['auth_time' => now()->timestamp, 'sid' => 'session-b']);

    $login = SsoSession::query()->sole();
    expect($login->id_token)->not->toBe($before)
        ->and($login->sid_hash)->toBe(SsoSession::sidHashFor(FakeOidcProvider::ISSUER, 'session-b'));
});

it('prunes logins whose session has expired', function () {
    $provider = FakeOidcProvider::install();
    connectedSsoUser();
    $provider->signIn();

    $this->travel((int) config('session.lifetime') + 30)->minutes();
    $this->artisan('sso:prune-sessions')->assertSuccessful();
    expect(SsoSession::query()->count())->toBe(1);

    $this->travel(31)->minutes();
    $this->artisan('sso:prune-sessions')->assertSuccessful();
    expect(SsoSession::query()->count())->toBe(0);
});

it('shows the addresses to register on the admin page', function () {
    FakeOidcProvider::install();
    ssoAdmin();

    $this->get(route('admin.sso'))
        ->assertOk()
        ->assertSee(SsoSettings::postLogoutRedirectUri())
        ->assertSee(SsoSettings::backchannelLogoutUri());
});

it('sends nothing to the provider for a password login', function () {
    FakeOidcProvider::install();
    $user = User::factory()->create();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    Http::assertNothingSent();

    $this->post(route('logout'));

    Http::assertNothingSent();
});

it('ends the person\'s other logins, but not this one, when they sign out their other sessions', function () {
    $provider = FakeOidcProvider::install();
    $user = connectedSsoUser(['password' => null]);
    $provider->signIn();
    $other = SsoSession::query()->sole()->replicate()->fill(['reference_hash' => str_repeat('b', 64)]);
    $other->save();
    session(['auth.password_confirmed_at' => time()]);

    Livewire::actingAs($user)->test('pages::settings.security')->call('logoutOtherSessions');

    expect(SsoSession::query()->pluck('id')->all())->not->toContain($other->id)->toHaveCount(1);
});
