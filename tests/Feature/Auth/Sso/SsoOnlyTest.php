<?php

use App\Actions\Companies\Members\AcceptInvitation;
use App\Http\Middleware\RefuseLocalLogin;
use App\Models\Company;
use App\Models\CompanyInvitation;
use App\Models\Contact;
use App\Models\User;
use App\Support\Invitations\InvitationEntry;
use App\Support\Legal\LegalDocuments;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Tests\Support\Sso\FakeOidcProvider;

/*
| SSO_ONLY: the identity provider decides who gets in, so every other way to
| sign in, sign up or set a password must be refused, not just hidden.
*/

it('changes nothing until a provider is set up, so nobody is locked out', function () {
    config(['sso.enabled' => true, 'sso.only' => true]);
    $user = User::factory()->create();

    $this->get(route('login'))->assertSee('data-test="login-button"', false);
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

    $this->assertAuthenticatedAs($user);
});

it('shows only the provider', function () {
    FakeOidcProvider::install();
    config(['sso.only' => true]);

    $this->get(route('login'))->assertOk()
        ->assertSee('Continue with Example ID')
        ->assertDontSee('data-test="login-button"', false)
        ->assertDontSee(route('password.request'))
        ->assertDontSee(route('register'));
});

it('refuses the right password, a sign-up and a reset', function () {
    Notification::fake();
    FakeOidcProvider::install();
    $user = User::factory()->create();
    $token = Password::createToken($user);
    config(['sso.only' => true]);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('login'));
    $this->postJson(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertForbidden();
    $this->post(route('register.store'), ['name' => 'N', 'email' => 'new@example.com', 'password' => 'password', 'password_confirmation' => 'password', 'terms' => '1'])->assertRedirect(route('login'));
    $this->post(route('password.email'), ['email' => $user->email])->assertRedirect(route('login'));
    $this->post(route('password.update'), ['token' => $token, 'email' => $user->email, 'password' => 'another-one', 'password_confirmation' => 'another-one'])->assertRedirect(route('login'));
    $this->getJson(route('passkey.login-options'))->assertForbidden();

    $this->assertGuest();
    Notification::assertNothingSent();
    expect(User::query()->where('email', 'new@example.com')->exists())->toBeFalse()
        ->and(Password::tokenExists($user, $token))->toBeTrue();
});

it('still signs people in through the provider, two-factor included', function () {
    $provider = FakeOidcProvider::install();
    config(['sso.only' => true]);
    $user = connectedSsoUser();
    $user->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('["code-1"]'), 'two_factor_confirmed_at' => now()])->save();

    $provider->signIn()->assertRedirect(route('two-factor.login'));
    $this->post(route('two-factor.login.store'), ['recovery_code' => 'code-1']);

    $this->assertAuthenticatedAs($user);
});

it('sends invited people to log in, keeping their invitation', function () {
    FakeOidcProvider::install();
    config(['sso.only' => true]);
    $invitation = CompanyInvitation::factory()->for(Company::factory())->create(['email' => 'new@example.com']);

    expect(InvitationEntry::guestUrl($invitation->code))->toBe(route('login', ['invitation' => $invitation->code]));
    $this->get(route('register', ['invitation' => $invitation->code]))->assertRedirect(route('login', ['invitation' => $invitation->code]));
});

it('takes an invited person from their first sign-in to the books', function () {
    $provider = FakeOidcProvider::install();
    config(['sso.only' => true]);
    $company = Company::factory()->create();
    $invitation = CompanyInvitation::factory()->for($company)->create(['email' => 'sam@example.com']);

    $this->get(route('invitations.accept', $invitation))->assertRedirect(route('login', ['invitation' => $invitation->code]));
    $provider->signIn()->assertRedirect(route('invitations.accept', $invitation));

    $user = User::query()->where('email', 'sam@example.com')->sole();
    app(LegalDocuments::class)->record($user, ['terms', 'privacy']);
    app(AcceptInvitation::class)->handle($invitation, $user);

    $this->actingAs($user->fresh())->get(route('dashboard', ['company' => $company]))->assertOk();
});

it('leaves the customer portal alone', function () {
    FakeOidcProvider::install();
    config(['sso.only' => true]);

    $company = Company::factory()->create();
    Contact::factory()->for($company)->create(['email' => 'customer@example.com', 'is_customer' => true]);

    $this->get(route('portal.login', ['company' => $company]))->assertOk();
});

/*
| Fortify and the passkeys package own the sign-in routes, so an upgrade can add
| a way in nobody here thought about. Decide for each: refuse it, or say why not.
*/
it('covers every route the sign-in packages open to people who are signed out', function () {
    $open = [
        'login' => 'the page with the single sign-on button',
        'two-factor.login' => 'single sign-on leads here',
        'two-factor.login.store' => 'single sign-on leads here',
    ];

    $signedOut = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with((string) $route->getControllerClass(), 'Laravel\\Fortify\\')
            || str_starts_with((string) $route->getControllerClass(), 'Laravel\\Passkeys\\'))
        ->reject(fn (RoutingRoute $route): bool => collect($route->gatherMiddleware())->contains(fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'auth')))
        ->map(fn (RoutingRoute $route): string => $route->getName() ?? $route->uri())
        ->values()->all();

    expect($signedOut)->not->toBeEmpty()
        ->and(array_values(array_diff($signedOut, RefuseLocalLogin::ROUTES, array_keys($open), ['logout'])))->toBe([])
        ->and(array_values(array_diff(RefuseLocalLogin::ROUTES, $signedOut)))->toBe([]);
});

it('stops honouring remember-me cookies from password sign-ins', function () {
    FakeOidcProvider::install();
    $user = User::factory()->create(['remember_token' => 'remembered']);
    $guard = Auth::guard('web');
    $cookie = [$guard->getRecallerName() => $user->id.'|remembered|'.$guard->hashPasswordForCookie($user->password)];

    config(['sso.only' => true]);
    $this->withCookies($cookie)->get(route('companies.picker'))->assertRedirect(route('login'));
    $this->assertGuest();

    // The cookie itself is good: without SSO_ONLY it signs them in.
    config(['sso.only' => false]);
    $this->app['auth']->forgetGuards();
    $this->withCookies($cookie)->get(route('companies.picker'));
    $this->assertAuthenticatedAs($user);
});

it('never remembers someone because their callback address says so', function () {
    $provider = FakeOidcProvider::install();
    $user = connectedSsoUser();
    $user->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();

    $provider->follow($this->get(route('sso.redirect'))->headers->get('Location'));
    $provider->callback(['remember' => '1'])->assertRedirect(route('two-factor.login'));

    expect(session('login.remember'))->toBeFalse();
});

it('does not take an old password for a confirmation', function () {
    FakeOidcProvider::install();
    $user = connectedSsoUser();

    $this->actingAs($user)->post(route('password.confirm.store'), ['password' => 'password'])->assertSessionHasNoErrors();

    session()->forget('auth.password_confirmed_at');
    config(['sso.only' => true]);
    $this->actingAs($user)->post(route('password.confirm.store'), ['password' => 'password'])->assertSessionHasErrors('password');
    expect(session('auth.password_confirmed_at'))->toBeNull();
});

it('does not tell someone unconnected to use a password they can\'t', function () {
    $provider = FakeOidcProvider::install();
    config(['sso.only' => true]);
    User::factory()->create(['email' => 'sam@example.com']);

    $provider->signIn(['email_verified' => false])->assertRedirect(route('login'));
    $this->get(route('login'))->assertSee('connected to your sign-in. Ask your administrator.')->assertDontSee('Log in the way you usually do');
});
