<?php

use App\Enums\SecurityEvent;
use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * user:verify lets an operator past "verify your email" when the link can't
 * arrive, including for the site admin who would otherwise fix the mail.
 */
it('marks the account verified and records it in the security log', function () {
    $user = User::factory()->unverified()->create(['email' => 'pete@example.com']);

    $this->artisan('user:verify', ['email' => 'pete@example.com'])
        ->expectsOutputToContain('Verified pete@example.com')
        ->assertSuccessful();

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();

    $log = SecurityLog::query()->where('user_id', $user->id)->sole();

    expect($log->event)->toBe(SecurityEvent::UserUpdatedByAdmin)
        // toEqual, not toBe: MySQL's JSON column doesn't keep key order.
        ->and($log->metadata)->toEqual([
            'action' => 'email_marked_verified',
            'actor' => 'console (user:verify)',
        ]);
});

it('finds the account whatever case and spacing the address is typed in', function () {
    $user = User::factory()->unverified()->create(['email' => 'pete@example.com']);

    $this->artisan('user:verify', ['email' => '  Pete@Example.COM '])->assertSuccessful();

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('leaves an already verified account alone', function () {
    $verifiedAt = Carbon::parse('2026-01-02 03:04:05');
    $user = User::factory()->create(['email' => 'pete@example.com', 'email_verified_at' => $verifiedAt]);

    $this->artisan('user:verify', ['email' => 'pete@example.com'])
        ->expectsOutputToContain('already verified')
        ->assertSuccessful();

    expect($user->fresh()->email_verified_at->equalTo($verifiedAt))->toBeTrue()
        ->and(SecurityLog::query()->count())->toBe(0);
});

it('fails, and changes nothing, when no account uses the address', function () {
    $other = User::factory()->unverified()->create(['email' => 'someone@example.com']);

    $this->artisan('user:verify', ['email' => 'nobody@example.com'])
        ->expectsOutputToContain('No account signs in with nobody@example.com')
        ->assertFailed();

    expect($other->fresh()->hasVerifiedEmail())->toBeFalse()
        ->and(SecurityLog::query()->count())->toBe(0);
});

it('says when a verified account still cannot sign in because it is disabled', function () {
    User::factory()->unverified()->create(['email' => 'pete@example.com', 'disabled_at' => now()]);

    $this->artisan('user:verify', ['email' => 'pete@example.com'])
        ->expectsOutputToContain('This account is disabled')
        ->assertSuccessful();
});
