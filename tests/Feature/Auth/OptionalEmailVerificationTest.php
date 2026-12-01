<?php

use App\Models\User;
use App\Support\Security\EmailVerification;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/**
 * REQUIRE_EMAIL_VERIFICATION (`auth.require_email_verification`): on by
 * default, so the hosted service and every existing .env keep requiring it;
 * the self-hosting templates turn it off. These cover what changes between
 * the two states. What still trusts an address either way is in
 * tests/Feature/Security/UnverifiedEmailTrustTest.php.
 */
function verificationNewcomer(): User
{
    $user = User::factory()->unverified()->create();

    $user->companies()->detach();
    $user->forceFill(['current_company_id' => null])->save();

    return $user->fresh();
}

/**
 * Register through Fortify as someone other than the first account, which
 * bootstraps the site admin and has its own rules.
 */
function registerAnotherAccount(string $email = 'newcomer@example.com'): User
{
    User::factory()->create();

    test()->post(route('register.store'), [
        'name' => 'New Comer',
        'email' => $email,
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => '1',
    ])->assertSessionHasNoErrors();

    return User::query()->where('email', $email)->firstOrFail();
}

it('requires verification when the .env has no REQUIRE_EMAIL_VERIFICATION line', function () {
    $saved = [getenv('REQUIRE_EMAIL_VERIFICATION'), $_ENV['REQUIRE_EMAIL_VERIFICATION'] ?? null, $_SERVER['REQUIRE_EMAIL_VERIFICATION'] ?? null];

    putenv('REQUIRE_EMAIL_VERIFICATION');
    unset($_ENV['REQUIRE_EMAIL_VERIFICATION'], $_SERVER['REQUIRE_EMAIL_VERIFICATION']);

    try {
        $auth = require config_path('auth.php');

        expect($auth['require_email_verification'])->toBeTrue();
    } finally {
        if ($saved[0] !== false) {
            putenv('REQUIRE_EMAIL_VERIFICATION='.$saved[0]);
        }
        if ($saved[1] !== null) {
            $_ENV['REQUIRE_EMAIL_VERIFICATION'] = $saved[1];
        }
        if ($saved[2] !== null) {
            $_SERVER['REQUIRE_EMAIL_VERIFICATION'] = $saved[2];
        }
    }

    expect(EmailVerification::required())->toBeTrue();
});

describe('while verification is required', function () {
    it('emails the verification link on registration', function () {
        Notification::fake();

        $user = registerAnotherAccount();

        Notification::assertSentTo($user, VerifyEmail::class);
        expect($user->hasVerifiedEmail())->toBeFalse();
    });

    it('holds an unverified account on the notice, away from onboarding and its organization', function () {
        $newcomer = verificationNewcomer();

        $this->actingAs($newcomer)->get(route('welcome.create-company'))
            ->assertRedirect(route('verification.notice'));
        $this->actingAs($newcomer)->get(route('verification.notice'))->assertOk();

        $member = User::factory()->unverified()->create();

        $this->actingAs($member)->get(route('dashboard', ['company' => $member->currentCompany->slug]))
            ->assertRedirect(route('verification.notice'));
    });

    it('locks a user out until they confirm a changed address', function () {
        $user = User::factory()->create();

        $this->actingAs($user);

        Livewire::test('pages::settings.profile')
            ->set('name', $user->name)
            ->set('email', 'changed@example.com')
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        expect($user->refresh()->email_verified_at)->toBeNull();

        $this->get(route('dashboard', ['company' => $user->currentCompany->slug]))
            ->assertRedirect(route('verification.notice'));
    });

    it('asks an unverified user to verify on the profile page and keeps account deletion back', function () {
        $this->actingAs(User::factory()->unverified()->create());

        Livewire::test('pages::settings.profile')
            ->assertSee('Your email address is unverified.')
            ->assertDontSeeLivewire('pages::settings.delete-user-form');
    });

    it('tells site admins without mail that new accounts can’t verify', function () {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '', 'mail.mailers.smtp.url' => null]);

        $this->actingAs(User::factory()->siteAdmin()->create())
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee("new accounts can't verify their address");
    });
});

describe('while verification is optional', function () {
    beforeEach(function () {
        config(['auth.require_email_verification' => false]);
    });

    it('sends no verification email on registration and lands the account on onboarding', function () {
        Notification::fake();

        $user = registerAnotherAccount();

        Notification::assertNotSentTo($user, VerifyEmail::class);

        // Still unverified: nothing proved the address.
        expect($user->hasVerifiedEmail())->toBeFalse();

        $this->actingAs($user)->get(route('welcome.create-company'))->assertOk();
    });

    it('lets an unverified account through every verified-gated area', function () {
        $newcomer = verificationNewcomer();

        $this->actingAs($newcomer)->get(route('welcome.create-company'))->assertOk();
        $this->actingAs($newcomer)->get(route('companies.restore'))->assertOk();

        $member = User::factory()->unverified()->create();

        $this->actingAs($member)->get(route('dashboard', ['company' => $member->currentCompany->slug]))->assertOk();
        $this->actingAs($member)->get(route('companies.picker'))->assertOk();
        $this->actingAs($member)->get(route('appearance.edit'))->assertOk();
    });

    it('still turns guests away from the gated areas', function () {
        $this->get(route('welcome.create-company'))->assertRedirect(route('login'));
    });

    it('sends anyone who reaches the verification notice on to where they belong', function () {
        $newcomer = verificationNewcomer();

        $this->actingAs($newcomer)->get(route('verification.notice'))
            ->assertRedirect(route('welcome.create-company', absolute: false));

        $member = User::factory()->unverified()->create();

        $this->actingAs($member)->get(route('verification.notice'))
            ->assertRedirect("/{$member->currentCompany->slug}/dashboard");
    });

    it('doesn’t lock anyone out when they change their address', function () {
        Notification::fake();

        $user = User::factory()->create();

        $this->actingAs($user);

        Livewire::test('pages::settings.profile')
            ->set('name', $user->name)
            ->set('email', 'changed@example.com')
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        // The new address isn't proven, and the record says so.
        expect($user->refresh()->email_verified_at)->toBeNull();

        $this->get(route('dashboard', ['company' => $user->currentCompany->slug]))->assertOk();

        Notification::assertNothingSent();
    });

    it('doesn’t ask for verification on the profile page and lets an unverified user delete their account', function () {
        $this->actingAs(User::factory()->unverified()->create());

        Livewire::test('pages::settings.profile')
            ->assertDontSee('Your email address is unverified.')
            ->assertSeeLivewire('pages::settings.delete-user-form');
    });

    it('still sends a verification link when someone asks for one', function () {
        Notification::fake();

        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->post(route('verification.send'));

        Notification::assertSentTo($user, VerifyEmail::class);
    });

    it('doesn’t tell site admins without mail that new accounts can’t verify', function () {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '', 'mail.mailers.smtp.url' => null]);

        $this->actingAs(User::factory()->siteAdmin()->create())
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('data-test="mail-not-configured-banner"', false)
            ->assertSee('until it has a mail server. Keep registration closed until then.')
            ->assertDontSee("new accounts can't verify their address");
    });
});
