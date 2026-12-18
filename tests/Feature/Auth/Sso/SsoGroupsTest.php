<?php

use App\Enums\SecurityEvent;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserIdentity;
use App\Support\Sso\SsoSettings;
use Livewire\Livewire;
use Tests\Support\Sso\FakeOidcProvider;

/*
| Letting in only the provider's people with a required group or role. Checked
| on every trip back from the provider, before an account is found, created or
| connected.
*/

function lastSsoRefusal(): string
{
    return (string) (SecurityLog::query()->where('event', SecurityEvent::SsoFailed->value)->latest('id')->first()?->metadata['detail'] ?? '');
}

it('lets everyone in when no group is required', function () {
    $provider = FakeOidcProvider::install();

    $provider->signIn(['groups' => null]);

    $this->assertAuthenticated();
});

it('lets in someone with one of the required groups', function (mixed $groups) {
    $provider = FakeOidcProvider::install(['requiredGroups' => ['accounting', 'owners']]);

    $provider->signIn(['groups' => $groups]);

    $this->assertAuthenticated();
})->with([
    'a list' => [['staff', 'owners']],
    'a single value' => ['accounting'],
]);

it('turns away someone without one, before any account is created', function () {
    $provider = FakeOidcProvider::install(['requiredGroups' => ['accounting']]);

    $provider->signIn(['groups' => ['staff', 'Accounting']])
        ->assertRedirect(route('login'))
        ->assertSessionHas('sso_error', 'Your account at Example ID isn\'t allowed to use LineLedger. Ask your administrator to give you access.');

    $this->assertGuest();
    expect(User::query()->count())->toBe(0)
        ->and(lastSsoRefusal())->toContain('has none of the required values');
});

it('turns away someone whose sign-in has no groups claim', function () {
    $provider = FakeOidcProvider::install(['requiredGroups' => ['accounting']]);

    $provider->signIn(['groups' => null]);

    $this->assertGuest();
    expect(lastSsoRefusal())->toContain('has no "groups" claim');
});

it('turns away someone already connected, and never connects an existing account', function () {
    $provider = FakeOidcProvider::install(['requiredGroups' => ['accounting']]);
    connectedSsoUser();
    $provider->signIn(['groups' => ['staff']]);
    $this->assertGuest();

    UserIdentity::query()->delete();
    User::factory()->create(['email' => 'other@example.com']);
    $provider->signIn(['email' => 'other@example.com', 'groups' => ['staff']]);

    $this->assertGuest();
    expect(UserIdentity::query()->count())->toBe(0);
});

it('reads roles nested in an object, as Keycloak sends realm roles', function () {
    $provider = FakeOidcProvider::install(['groupsClaim' => 'realm_access.roles', 'requiredGroups' => ['lineledger']]);

    $provider->signIn(['realm_access' => ['roles' => ['offline_access', 'lineledger']]]);

    $this->assertAuthenticated();
});

it('prefers a claim whose very name has a dot in it', function () {
    $provider = FakeOidcProvider::install(['groupsClaim' => 'https://example.test/groups', 'requiredGroups' => ['finance']]);

    $provider->signIn(['https://example.test/groups' => ['finance']]);

    $this->assertAuthenticated();
});

it('asks for the user information when the ID token leaves the groups out', function () {
    $provider = FakeOidcProvider::install(['groupsClaim' => 'realm_access.roles', 'requiredGroups' => ['lineledger']]);
    $provider->userInfo = ['sub' => 'subject-1', 'realm_access' => ['roles' => ['lineledger']]];

    $provider->signIn();

    $this->assertAuthenticated();
});

it('says why when Microsoft Entra ID leaves out the groups of someone in too many', function (array $claims) {
    $provider = FakeOidcProvider::install(['requiredGroups' => ['00000000-0000-0000-0000-000000000001']]);
    $provider->userInfo = ['sub' => 'subject-1', 'groups' => ['00000000-0000-0000-0000-000000000001']];

    $provider->signIn(['groups' => null, ...$claims]);

    $this->assertGuest();
    expect(lastSsoRefusal())->toContain('too many groups')->toContain('app roles');
})->with([
    'claim names' => [['_claim_names' => ['groups' => 'src1'], '_claim_sources' => ['src1' => ['endpoint' => 'https://graph.microsoft.com/v1.0/users/x/getMemberObjects']]]],
    'hasgroups' => [['hasgroups' => true]],
]);

it('won\'t connect an account from Settings for someone without the group', function () {
    $provider = FakeOidcProvider::install(['requiredGroups' => ['accounting']]);
    $admin = ssoAdmin();

    $provider->follow(Livewire::test('pages::settings.security')->call('connectSso')->effects['redirect']);
    $provider->claims = ['groups' => ['staff']];
    $provider->callback()->assertRedirect(route('security.edit'))->assertSessionHas('sso_error');

    expect($admin->ssoIdentity()->exists())->toBeFalse();
});

it('won\'t confirm someone removed from the group since they logged in', function () {
    $provider = FakeOidcProvider::install(['requiredGroups' => ['accounting']]);
    connectedSsoUser(['password' => null]);
    $provider->signIn(['groups' => ['accounting']]);
    $this->travel(5)->seconds();

    $provider->return($this->get(route('sso.confirm')), ['auth_time' => now()->timestamp, 'groups' => ['staff']])
        ->assertRedirect(route('password.confirm'));

    expect(session('auth.password_confirmed_at'))->toBeNull()
        ->and(lastSsoRefusal())->toContain('has none of the required values');
});

it('saves the groups one per line, without blanks or repeats', function () {
    FakeOidcProvider::install();
    ssoAdmin();

    Livewire::test('pages::admin.sso')
        ->set('groupsClaim', ' roles ')
        ->set('requiredGroups', "accounting\n\n  owners \r\naccounting\n")
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('requiredGroups', "accounting\nowners");

    expect(SsoSettings::saved())
        ->groupsClaim->toBe('roles')
        ->requiredGroups->toBe(['accounting', 'owners']);
    expect(SecurityLog::query()->where('event', SecurityEvent::SsoSettingsChanged->value)->latest('id')->first()->metadata)
        ->toMatchArray(['groups_claim' => 'roles', 'required_groups' => ['accounting', 'owners']]);
});

it('refuses too many groups, or one too long', function (string $groups) {
    FakeOidcProvider::install();
    ssoAdmin();

    Livewire::test('pages::admin.sso')->set('requiredGroups', $groups)->call('save')->assertHasErrors('requiredGroups');

    expect(SsoSettings::saved()->requiredGroups)->toBe([]);
})->with([
    'too many' => [implode("\n", range(1, 101))],
    'too long' => [str_repeat('x', 256)],
]);
