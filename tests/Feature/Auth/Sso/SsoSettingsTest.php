<?php

use App\Actions\Sso\ConnectSsoIdentity;
use App\Enums\SecurityEvent;
use App\Http\Middleware\RequireTwoFactorConfirmation;
use App\Models\SecurityLog;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Security\AccessRevoker;
use App\Support\Security\IdentityConfirmation;
use App\Support\Sso\OidcUser;
use App\Support\Sso\SsoSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\Sso\FakeOidcProvider;

/*
| Setting the provider up (site admin), and connecting one's own account to it
| (Settings → Security).
*/

function ssoAdmin(): User
{
    $admin = User::factory()->siteAdmin()->withTwoFactor()->create();
    test()->actingAs($admin);
    session([RequireTwoFactorConfirmation::CONFIRMED_AT => now()->timestamp, 'auth.password_confirmed_at' => now()->timestamp]);

    return $admin;
}

it('has an admin page only when switched on, for site admins, after a fresh two-factor code', function () {
    ssoAdmin();
    $this->get(route('admin.sso'))->assertNotFound();
    $this->get(route('admin.mail'))->assertOk()->assertDontSee(route('admin.sso'));

    config(['sso.enabled' => true]);
    $this->get(route('admin.mail'))->assertSee(route('admin.sso'));
    $this->get(route('admin.sso'))->assertOk()->assertSee(SsoSettings::redirectUri());

    session()->forget(RequireTwoFactorConfirmation::CONFIRMED_AT);
    $this->get(route('admin.sso'))->assertRedirect(route('two-factor.reconfirm'));

    $this->actingAs(User::factory()->create())->get(route('admin.sso'))->assertNotFound();
});

it('saves a provider with its secret encrypted and unseen', function () {
    config(['sso.enabled' => true]);
    ssoAdmin();

    Livewire::test('pages::admin.sso')
        ->set('label', 'Example ID')
        ->set('issuer', FakeOidcProvider::ISSUER)
        ->set('clientId', 'lineledger')
        ->set('clientSecret', 'top-secret')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('clientSecret', '')
        ->assertDontSee('top-secret');

    expect(SsoSettings::provider())->clientSecret->toBe('top-secret')->trustEmail->toBeFalse()->createAccounts->toBeTrue()
        ->and((string) json_encode(SiteSetting::query()->where('key', 'sso')->sole()->value))->not->toContain('top-secret');

    $log = SecurityLog::query()->where('event', SecurityEvent::SsoSettingsChanged->value)->sole();
    expect((string) json_encode($log->metadata))->not->toContain('top-secret')
        ->and($log->metadata['secret_changed'])->toBeTrue();
});

it('keeps the secret for the same provider but never hands it to another', function () {
    FakeOidcProvider::install();
    ssoAdmin();

    $page = Livewire::test('pages::admin.sso')->set('label', 'Renamed')->call('save')->assertHasNoErrors();
    expect(SsoSettings::provider())->clientSecret->toBe(FakeOidcProvider::SECRET)->label->toBe('Renamed');

    $page->set('issuer', 'https://elsewhere.example.test')->call('save')->assertHasErrors('clientSecret');
    expect(SsoSettings::provider()->issuer)->toBe(FakeOidcProvider::ISSUER);
});

it('will not save once the two-factor confirmation has lapsed', function () {
    FakeOidcProvider::install();
    ssoAdmin();
    $page = Livewire::test('pages::admin.sso')->set('trustEmail', true);

    $this->travel(16)->minutes();
    $page->call('save')->assertRedirect(route('admin.sso'));

    expect(SsoSettings::provider()->trustEmail)->toBeFalse();
});

it('refuses its actions to anyone but a site admin', function (string $action) {
    FakeOidcProvider::install();
    ssoAdmin();
    $page = Livewire::test('pages::admin.sso');

    $this->actingAs(User::factory()->create());
    $page->call($action)->assertNotFound();

    expect(SsoSettings::active())->toBeTrue();
})->with(['save', 'testConnection', 'forget']);

it('tests the connection', function () {
    $provider = FakeOidcProvider::install();
    ssoAdmin();

    $page = Livewire::test('pages::admin.sso')->call('testConnection')->assertSet('test.ok', true)->assertSee(FakeOidcProvider::ISSUER.'/token');

    $provider->down = true;
    $page->call('testConnection')->assertSet('test.ok', false)->assertSee('be reached');
});

it('warns that no site admin is connected before passwords go', function () {
    FakeOidcProvider::install();
    config(['sso.only' => true]);
    $admin = ssoAdmin();

    Livewire::test('pages::admin.sso')->assertSee('No site admin has connected');

    app(ConnectSsoIdentity::class)->handle($admin, new OidcUser(FakeOidcProvider::ISSUER, FakeOidcProvider::CLIENT_ID, 'admin'), 'test');
    Livewire::test('pages::admin.sso')->assertDontSee('No site admin has connected');

    // A new app registration: nobody's identity matches any more.
    FakeOidcProvider::install(['clientId' => 'another-client']);
    Livewire::test('pages::admin.sso')->assertSee('No site admin has connected')->assertSeeHtml('data-test="sso-unconnected"');
});

it('treats an identity from before the provider changed as not connected', function () {
    FakeOidcProvider::install();
    $user = connectedSsoUser();
    expect(SsoSettings::identityOf($user))->not->toBeNull();

    FakeOidcProvider::install(['clientId' => 'another-client']);
    config(['sso.only' => true]);

    expect(SsoSettings::identityOf($user->fresh()))->toBeNull()
        // Their password still confirms them, rather than a sign-in that can't match.
        ->and(IdentityConfirmation::usesProvider($user->fresh()))->toBeFalse();

    session(['auth.password_confirmed_at' => now()->timestamp]);
    Livewire::actingAs($user->fresh())->test('pages::settings.security')
        ->assertSee('Connect Example ID')
        ->assertDontSee('You can log in to this account with');
});

it('connects only from the address the provider returns to', function () {
    FakeOidcProvider::install();
    $this->actingAs(User::factory()->create());
    session(['auth.password_confirmed_at' => now()->timestamp]);
    config(['app.url' => 'http://books.example.test']);

    Livewire::test('pages::settings.security')->call('connectSso')
        ->assertRedirect('http://books.example.test/settings/security');
});

it('removes the provider', function () {
    FakeOidcProvider::install();
    ssoAdmin();

    Livewire::test('pages::admin.sso')->call('forget')->assertRedirect(route('admin.sso'));

    expect(SsoSettings::active())->toBeFalse();
});

it('connects an account from its security settings, a site admin\'s too', function () {
    $provider = FakeOidcProvider::install();
    $admin = ssoAdmin();

    $url = Livewire::test('pages::settings.security')->call('connectSso')->effects['redirect'];
    $provider->follow($url);
    $provider->claims = ['email' => 'anything@example.com', 'email_verified' => false];
    $provider->callback()->assertRedirect(route('security.edit'));

    expect($admin->ssoIdentity()->sole()->subject)->toBe('subject-1');
    $this->get(route('security.edit'))->assertSee('You can log in to this account with Example ID');
});

it('asks for a fresh confirmation before connecting or disconnecting', function () {
    FakeOidcProvider::install();
    $user = connectedSsoUser();
    $this->actingAs($user);

    Livewire::test('pages::settings.security')->call('disconnectSso')->assertRedirect(route('security.edit'));
    expect($user->ssoIdentity()->exists())->toBeTrue();

    Livewire::test('pages::settings.security')->call('connectSso')->assertRedirect(route('security.edit'));
    Http::assertNothingSent();
});

it('refuses an identity another account has', function () {
    $provider = FakeOidcProvider::install();
    $holder = connectedSsoUser();
    $admin = ssoAdmin();

    $provider->follow(Livewire::test('pages::settings.security')->call('connectSso')->effects['redirect']);
    $provider->callback()->assertRedirect(route('security.edit'))->assertSessionHas('sso_error');

    expect($admin->ssoIdentity()->exists())->toBeFalse()
        ->and($holder->ssoIdentity()->exists())->toBeTrue();
});

it('disconnects only while another way in remains', function () {
    FakeOidcProvider::install();
    $user = connectedSsoUser();
    $this->actingAs($user);
    session(['auth.password_confirmed_at' => now()->timestamp]);

    config(['sso.only' => true]);
    Livewire::test('pages::settings.security')->assertDontSee('data-test="sso-disconnect"', false)->call('disconnectSso');
    expect($user->ssoIdentity()->exists())->toBeTrue();
    config(['sso.only' => false]);

    $user->forceFill(['password' => null])->save();
    Livewire::test('pages::settings.security')->call('disconnectSso');
    expect($user->ssoIdentity()->exists())->toBeTrue();

    $user->forceFill(['password' => 'password'])->save();
    Livewire::test('pages::settings.security')->call('disconnectSso');
    expect($user->ssoIdentity()->exists())->toBeFalse()
        ->and(SecurityLog::query()->where('event', SecurityEvent::SsoDisconnected->value)->count())->toBe(1);
});

it('lets a site admin disconnect someone', function () {
    FakeOidcProvider::install();
    $user = connectedSsoUser();
    $admin = ssoAdmin();

    Livewire::test('pages::admin.users')->call('disconnectSso', $user->id);

    expect($user->ssoIdentity()->exists())->toBeFalse()
        ->and(SecurityLog::query()->where('event', SecurityEvent::SsoDisconnected->value)->sole()->metadata['actor'])->toBe($admin->email);
});

it('disconnects the identity when an account is reclaimed by its address\'s owner', function () {
    FakeOidcProvider::install();
    $user = connectedSsoUser();

    app(AccessRevoker::class)->revokeForReclaimedAccount($user);

    expect($user->ssoIdentity()->exists())->toBeFalse();
});

it('signs the wrong person out everywhere when a site admin disconnects them', function () {
    FakeOidcProvider::install();
    $user = connectedSsoUser();
    $user->forceFill(['remember_token' => 'old-token'])->save();
    DB::table('sessions')->insert(['id' => 'theirs', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
    config(['session.driver' => 'database']);
    ssoAdmin();

    Livewire::test('pages::admin.users')->call('disconnectSso', $user->id);

    expect($user->fresh()->ssoIdentity)->toBeNull()
        ->and($user->fresh()->remember_token)->not->toBe('old-token')
        ->and(DB::table('sessions')->where('user_id', $user->id)->exists())->toBeFalse();
});
