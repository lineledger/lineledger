<?php

use App\Actions\Companies\Members\AcceptInvitation;
use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Enums\PermissionAction;
use App\Enums\PredefinedRole;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\CompanyInvitation;
use App\Models\User;
use App\Services\Security\AccessRevoker;
use App\Support\Access\Grant;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Ways one person could end up with another's access: an invitation code, a
 * verification link followed while the address changes, an API key that
 * outlives the account that made it.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
});

it('keeps members and invitation codes out of the organization settings page', function () {
    $invitation = CompanyInvitation::factory()->create(['company_id' => $this->company->id, 'invited_by' => $this->owner->id, 'email' => 'new-hire@example.com']);
    $member = predefinedRoleMember($this->company, PredefinedRole::Sales);

    $html = Livewire::actingAs($member)->test('pages::companies.edit', ['company' => $this->company])
        ->assertSet('invitationCount', 1)
        ->html();

    expect($html)->not->toContain($invitation->code)
        ->not->toContain('new-hire@example.com')
        ->not->toContain($this->owner->email);
});

it('does not print an invitation code on the users page, and cancels by id', function () {
    $invitation = CompanyInvitation::factory()->create(['company_id' => $this->company->id, 'invited_by' => $this->owner->id, 'email' => 'new-hire@example.com']);
    $other = CompanyInvitation::factory()->create(['company_id' => Company::factory()->create()->id, 'invited_by' => $this->owner->id]);

    $page = Livewire::actingAs($this->owner)->test('pages::settings.users-and-roles', ['company' => $this->company]);
    expect($page->html())->toContain('new-hire@example.com')->not->toContain($invitation->code);

    $source = file_get_contents(resource_path('views/pages/settings/⚡users-and-roles.blade.php'));
    expect($source)->toContain("where('company_id', \$this->company->id)->findOrFail(\$id)");
    expect(CompanyInvitation::query()->whereKey($other->id)->exists())->toBeTrue();
});

it('does not accept an invitation on an unconfirmed address', function () {
    $invitation = CompanyInvitation::factory()->create(['company_id' => $this->company->id, 'invited_by' => $this->owner->id, 'email' => 'new-hire@example.com']);
    $impostor = User::factory()->unverified()->create(['email' => 'new-hire@example.com']);

    expect(fn () => app(AcceptInvitation::class)->handle($invitation, $impostor))->toThrow(ValidationException::class);
    expect($this->company->memberships()->where('user_id', $impostor->id)->exists())->toBeFalse();

    config(['auth.require_email_verification' => false]);
    app(AcceptInvitation::class)->handle($invitation, $impostor);
    expect($this->company->memberships()->where('user_id', $impostor->id)->exists())->toBeTrue();
});

it('reads the account as it stands when accepting, not as the request loaded it', function () {
    $invitation = CompanyInvitation::factory()->create(['company_id' => $this->company->id, 'invited_by' => $this->owner->id, 'email' => 'new-hire@example.com']);
    $stale = User::factory()->create(['email' => 'new-hire@example.com']);
    User::query()->whereKey($stale->id)->update(['email' => 'elsewhere@example.com']);

    expect(fn () => app(AcceptInvitation::class)->handle($invitation, $stale))->toThrow(ValidationException::class);
});

it('holds an unconfirmed account on a replayed Livewire update too', function (bool $confirmed) {
    $user = User::factory()->create();
    $this->company->members()->attach($user, ['role' => CompanyRole::Owner->value]);

    $page = $this->actingAs($user)->get(route('companies.index'))->assertOk();
    $snapshot = null;
    preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);

    foreach ($matches[1] as $encoded) {
        $decoded = html_entity_decode($encoded, ENT_QUOTES);
        if (str_contains($decoded, 'pages::companies.index')) {
            $snapshot = $decoded;
        }
    }

    expect($snapshot)->not->toBeNull();

    if (! $confirmed) {
        $user->forceFill(['email_verified_at' => null])->save();
    }

    $response = $this->withHeaders(['X-Livewire' => '1'])->postJson(app('livewire')->getUpdateUri(), [
        '_token' => csrf_token(),
        'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]]]],
    ]);

    $confirmed
        ? $response->assertOk()
        : $response->assertForbidden()->assertJsonPath('message', 'Your email address is not verified.');
})->with([true, false]);

it('does not carry a verification over to an address changed meanwhile', function () {
    $user = User::factory()->unverified()->create(['email' => 'mine@example.com']);
    $clicking = User::query()->findOrFail($user->id);

    User::query()->whereKey($user->id)->update(['email' => 'victim@example.com']);

    expect($clicking->markEmailAsVerified())->toBeFalse()
        ->and($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('clears a verification recorded while the address change was under way', function () {
    $user = User::factory()->unverified()->create(['email' => 'mine@example.com']);
    $changing = User::query()->findOrFail($user->id);

    expect($user->markEmailAsVerified())->toBeTrue();

    $changing->fill(['email' => 'victim@example.com']);
    $changing->email_verified_at = null;
    $changing->save();

    expect($user->fresh())->email->toBe('victim@example.com')
        ->and($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('still verifies through the emailed link', function () {
    $user = User::factory()->unverified()->create();
    $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);

    $this->actingAs($user)->get($url);

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('limits verification mail and address changes from the profile page', function () {
    Notification::fake();
    $user = User::factory()->unverified()->create();
    $this->actingAs($user);

    $page = Livewire::test('pages::settings.profile');

    foreach (range(1, 5) as $i) {
        $page->call('resendVerificationNotification')->assertHasNoErrors();
    }

    $page->call('resendVerificationNotification')->assertHasErrors('email');
    Notification::assertSentToTimes($user, VerifyEmail::class, 5);

    foreach (range(1, 5) as $i) {
        $page->set('email', "target{$i}@example.com")->call('updateProfileInformation')->assertHasNoErrors();
    }

    $page->set('email', 'target6@example.com')->call('updateProfileInformation')->assertHasErrors('email');
    expect($user->fresh()->email)->toBe('target5@example.com');

    // The rest of the profile still saves.
    $page->set('email', 'target5@example.com')->set('name', 'New name')->call('updateProfileInformation')->assertHasNoErrors();
});

it('revokes an account\'s API keys and withdraws its invitations when it is deleted', function () {
    $member = User::factory()->create();
    $this->company->members()->attach($member, ['role' => CompanyRole::Accountant->value]);
    ['plaintext' => $token, 'key' => $key] = CompanyApiKey::mint($this->company, 'Mine', $member->id);
    $invitation = CompanyInvitation::factory()->create(['company_id' => $this->company->id, 'invited_by' => $member->id]);

    Livewire::actingAs($member)->test('pages::settings.delete-user-modal')->set('password', 'password')->call('deleteUser')->assertHasNoErrors();

    expect(User::query()->whereKey($member->id)->exists())->toBeFalse()
        ->and($key->fresh()->revoked_at)->not->toBeNull()
        ->and(CompanyInvitation::query()->whereKey($invitation->id)->exists())->toBeFalse();

    $this->withToken($token)->getJson('/api/v1/customers')->assertUnauthorized();
});

it('gives a key whose creator is gone nothing, however it came to be', function () {
    $member = User::factory()->create();
    $this->company->members()->attach($member, ['role' => CompanyRole::Accountant->value]);
    ['plaintext' => $token, 'key' => $key] = CompanyApiKey::mint($this->company, 'Orphan', $member->id);
    CompanyApiKey::withoutGlobalScopes()->whereKey($key->id)->update(['created_by_user_id' => null]);

    $this->withToken($token)->getJson('/api/v1/customers')->assertForbidden();
});

it('withdraws invitations sent by someone removed or no longer allowed to invite', function () {
    $member = grantedMember($this->company, [Activity::Invitations->value => Grant::partial(PermissionAction::View, PermissionAction::Create)]);
    $invitation = CompanyInvitation::factory()->create(['company_id' => $this->company->id, 'invited_by' => $member->id]);
    $accepted = CompanyInvitation::factory()->create(['company_id' => $this->company->id, 'invited_by' => $member->id, 'accepted_at' => now()]);

    app(AccessRevoker::class)->revokeForDowngrade($member, $this->company);
    expect(CompanyInvitation::query()->whereKey($invitation->id)->exists())->toBeTrue();

    app(AccessRevoker::class)->revokeForRemoval($member, $this->company);
    expect(CompanyInvitation::query()->whereKey($invitation->id)->exists())->toBeFalse()
        ->and(CompanyInvitation::query()->whereKey($accepted->id)->exists())->toBeTrue();
});
