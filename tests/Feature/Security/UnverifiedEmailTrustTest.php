<?php

use App\Enums\CompanyRole;
use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Models\CompanyInvitation;
use App\Models\SecurityLog;
use App\Models\User;
use App\Services\Restore\UserRemapBuilder;
use App\Support\Legal\LegalDocuments;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * With REQUIRE_EMAIL_VERIFICATION=false anyone can register any address and
 * use the app, so whatever trusts an address must not take an unverified one
 * as proof. Registering someone's address must never hand over their access:
 * the invitation emailed to them, their membership in a restored backup, or
 * what they do after reclaiming the account with a password reset.
 *
 * The same rules hold while verification is required; there an unverified
 * account can't do much, but nothing should rest on that.
 */
dataset('verification modes', [
    'verification required' => [true],
    'verification optional' => [false],
]);

/**
 * Everything someone who registered the address first could have left open:
 * a server session, an MCP connection (access + refresh token), an OAuth
 * authorization code not yet exchanged, and a passkey.
 *
 * @return array{session: string, token: string, refresh: string, code: string}
 */
function plantSignInMethods(User $user): array
{
    $ids = ['session' => Str::random(40), 'token' => Str::random(80), 'refresh' => Str::random(80), 'code' => Str::random(80)];
    $client = (string) Str::uuid();

    DB::table('sessions')->insert([
        'id' => $ids['session'], 'user_id' => $user->id, 'ip_address' => '203.0.113.9',
        'user_agent' => 'Planted', 'payload' => 'x', 'last_activity' => now()->timestamp,
    ]);
    DB::table('oauth_access_tokens')->insert([
        'id' => $ids['token'], 'user_id' => $user->id, 'client_id' => $client, 'name' => 'mcp',
        'scopes' => '[]', 'revoked' => false, 'created_at' => now(), 'updated_at' => now(),
        'expires_at' => now()->addDays(15),
    ]);
    DB::table('oauth_refresh_tokens')->insert([
        'id' => $ids['refresh'], 'access_token_id' => $ids['token'], 'revoked' => false, 'expires_at' => now()->addDays(30),
    ]);
    DB::table('oauth_auth_codes')->insert([
        'id' => $ids['code'], 'user_id' => $user->id, 'client_id' => $client, 'scopes' => '[]',
        'revoked' => false, 'expires_at' => now()->addMinutes(10),
    ]);
    DB::table('passkeys')->insert([
        'user_id' => $user->id, 'name' => 'Planted key', 'credential_id' => Str::random(32),
        'credential' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $ids;
}

function resetPasswordThroughEmailedLink(User $user): void
{
    $token = Password::broker()->createToken($user);

    test()->post(route('password.update'), [
        'token' => $token,
        'email' => $user->email,
        'password' => 'a-brand-new-password',
        'password_confirmation' => 'a-brand-new-password',
    ])->assertSessionHasNoErrors();
}

/**
 * A freshly registered account at $email: no organization yet (make()->save()
 * skips the factory's personal company), terms accepted, address unverified.
 */
function unverifiedAccountFor(string $email): User
{
    $user = User::factory()->unverified()->make(['email' => $email]);
    $user->save();
    app(LegalDocuments::class)->record($user, ['terms', 'privacy']);

    return $user;
}

describe('a password reset on an account whose address was never verified', function () {
    beforeEach(function () {
        config(['session.driver' => 'database']);
    });

    it('revokes every other way into the account', function (bool $required) {
        config(['auth.require_email_verification' => $required]);

        // Someone registered the owner's address first and left the door open.
        $account = User::factory()->unverified()->create(['email' => 'owner@example.com']);
        $ids = plantSignInMethods($account);

        // The address's owner reclaims it with the link sent to that address.
        resetPasswordThroughEmailedLink($account);

        expect(DB::table('sessions')->where('id', $ids['session'])->exists())->toBeFalse()
            ->and((bool) DB::table('oauth_access_tokens')->where('id', $ids['token'])->value('revoked'))->toBeTrue()
            ->and((bool) DB::table('oauth_refresh_tokens')->where('id', $ids['refresh'])->value('revoked'))->toBeTrue()
            ->and((bool) DB::table('oauth_auth_codes')->where('id', $ids['code'])->value('revoked'))->toBeTrue()
            ->and(DB::table('passkeys')->where('user_id', $account->id)->exists())->toBeFalse();

        $log = SecurityLog::query()->where('user_id', $account->id)
            ->where('event', SecurityEvent::AccountReclaimed->value)->sole();

        expect($log->metadata)->toBe(['passkeys' => 1, 'oauth_tokens' => 1]);
    })->with('verification modes');

    it('counts as verifying the address only while verification is optional', function (bool $required) {
        config(['auth.require_email_verification' => $required]);

        $account = User::factory()->unverified()->create();

        resetPasswordThroughEmailedLink($account);

        // Required: confirming stays the verification link's job, as before.
        expect($account->refresh()->hasVerifiedEmail())->toBe(! $required);
    })->with('verification modes');

    it('leaves a verified account’s sessions and passkeys alone', function () {
        config(['auth.require_email_verification' => false]);

        $account = User::factory()->create();
        $ids = plantSignInMethods($account);

        resetPasswordThroughEmailedLink($account);

        expect(DB::table('sessions')->where('id', $ids['session'])->exists())->toBeTrue()
            ->and(DB::table('passkeys')->where('user_id', $account->id)->exists())->toBeTrue()
            ->and((bool) DB::table('oauth_access_tokens')->where('id', $ids['token'])->value('revoked'))->toBeFalse()
            ->and(SecurityLog::query()->where('event', SecurityEvent::AccountReclaimed->value)->exists())->toBeFalse();
    });
});

describe('a company invitation while verification is optional', function () {
    beforeEach(function () {
        config(['auth.require_email_verification' => false]);

        $this->company = Company::factory()->create();
        $this->invitation = CompanyInvitation::factory()->create([
            'company_id' => $this->company->id,
            'email' => 'invitee@example.com',
            'role' => CompanyRole::Accountant,
        ]);
    });

    it('can be accepted with the emailed link by an unverified account at the invited address', function () {
        $invitee = unverifiedAccountFor('invitee@example.com');

        $this->actingAs($invitee)
            ->get(route('invitations.accept', $this->invitation))
            ->assertRedirect("/{$this->company->slug}/dashboard");

        expect($invitee->fresh()->belongsToCompany($this->company))->toBeTrue();
    });

    it('can’t be reached without the code the invitation emailed', function () {
        // Registering the invited address isn't enough: the code is the proof.
        $squatter = unverifiedAccountFor('invitee@example.com');

        $this->actingAs($squatter)
            ->get('/invitations/'.Str::random(64).'/accept')
            ->assertNotFound();

        expect($squatter->fresh()->belongsToCompany($this->company))->toBeFalse();
    });

    it('still refuses an account at any other address, even with the link', function () {
        $other = unverifiedAccountFor('someone-else@example.com');

        $this->actingAs($other)->get(route('invitations.accept', $this->invitation));

        expect($other->fresh()->belongsToCompany($this->company))->toBeFalse()
            ->and($this->invitation->fresh()->accepted_at)->toBeNull();
    });
});

describe('restoring a backup with instance-wide user matching', function () {
    it('matches only accounts whose address is verified', function (bool $required) {
        config(['auth.require_email_verification' => $required, 'backup.restore_user_matching' => 'instance']);

        $importer = User::factory()->create(['email' => 'importer@example.com']);
        $colleague = User::factory()->create(['email' => 'colleague@example.com']);
        // Registered the bookkeeper's address, never verified it.
        $squatter = User::factory()->unverified()->create(['email' => 'bookkeeper@example.com']);
        // Both work with the importer, so only the address decides.
        Company::factory()->create()->members()->attach([$importer->id, $colleague->id, $squatter->id], ['role' => CompanyRole::Accountant->value]);

        $result = (new UserRemapBuilder)->build([
            ['id' => 1, 'email' => 'colleague@example.com', 'name' => 'Colleague'],
            ['id' => 2, 'email' => 'bookkeeper@example.com', 'name' => 'Bookkeeper'],
        ], $importer);

        // The squatter isn't matched, so the restore neither makes them a
        // member of the copy nor attributes the bookkeeper's work to them.
        expect($result['map'])->toBe([1 => $colleague->id, 2 => $importer->id])
            ->and(collect($result['matches'])->firstWhere('old_id', 2)['match'])->toBe('fallback');
    })->with('verification modes');

    it('still matches the person restoring by their own address, verified or not', function () {
        config(['auth.require_email_verification' => false, 'backup.restore_user_matching' => 'instance']);

        $importer = User::factory()->unverified()->create(['email' => 'importer@example.com']);

        $result = (new UserRemapBuilder)->build([
            ['id' => 5, 'email' => 'Importer@Example.com', 'name' => 'Me'],
        ], $importer);

        expect($result['matches'][0])->toMatchArray(['match' => 'email', 'target_user_id' => $importer->id]);
    });
});

describe('telling a member’s address from an outsider’s', function () {
    it('counts only a member’s verified address as the organization’s own', function (bool $required) {
        config(['auth.require_email_verification' => $required]);

        $company = Company::factory()->create();
        $verified = User::factory()->create(['email' => 'staff@example.com']);
        // A member who switched their address to a customer's.
        $switched = User::factory()->unverified()->create(['email' => 'customer@example.com']);

        $company->members()->attach($verified, ['role' => CompanyRole::Accountant->value]);
        $company->members()->attach($switched, ['role' => CompanyRole::Accountant->value]);

        expect($company->nonMemberEmails(['Staff@Example.com', 'customer@example.com']))
            ->toBe(['customer@example.com']);
    })->with('verification modes');
});
