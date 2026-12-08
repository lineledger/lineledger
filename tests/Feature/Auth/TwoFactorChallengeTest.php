<?php

use App\Models\User;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
});

test('two factor challenge redirects to login when not authenticated', function () {
    $response = $this->get(route('two-factor.login'));

    $response->assertRedirect(route('login'));
});

test('two factor challenge can be rendered', function () {
    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->withTwoFactor()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('two-factor.login'));
});

test('two factor challenge says the code comes from the authenticator app, not email or text', function () {
    // People expected the code by email or text message and used up their
    // recovery codes instead.
    $user = User::factory()->withTwoFactor()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('two-factor.login'));

    $this->get(route('two-factor.login'))
        ->assertOk()
        ->assertSee(__('Open your authenticator app (such as Google Authenticator, Microsoft Authenticator or your password manager) and enter the 6-digit code it shows for :app.', ['app' => config('app.name')]))
        ->assertSee(__('This code is never sent by email or text message. If you can’t get to your authenticator app, use a recovery code instead.'))
        ->assertSee(__('Each recovery code works once. After you sign in, you can set up your authenticator app again under Settings → Security.'));
});
