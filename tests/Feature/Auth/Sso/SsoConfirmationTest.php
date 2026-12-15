<?php

use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\PeriodLockMode;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\UserIdentity;
use App\Support\Security\IdentityConfirmation;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Sso\FakeOidcProvider;

/*
| People who sign in through the identity provider have no password to enter
| where LineLedger asks for one. They confirm with the provider instead, and it
| must be them, just now.
*/

function passwordlessSsoUser(): User
{
    $user = connectedSsoUser();
    $user->forceFill(['password' => null])->save();

    return $user;
}

it('confirms with the provider and goes on to the page', function () {
    $provider = FakeOidcProvider::install();
    $this->actingAs(passwordlessSsoUser());

    $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
    $this->get(route('password.confirm'))->assertOk()
        ->assertSee('Confirm with Example ID')
        ->assertDontSee('data-test="confirm-password-button"', false);

    $provider->return($this->get(route('sso.confirm')), ['auth_time' => now()->timestamp])
        ->assertRedirect(route('security.edit'));

    expect($provider->authorization)->toMatchArray(['prompt' => 'login', 'max_age' => '0']);
    $this->get(route('security.edit'))->assertOk()->assertSee('Your account has no LineLedger password');
});

it('confirms in a tab of its own', function () {
    $provider = FakeOidcProvider::install();
    $this->actingAs(passwordlessSsoUser());

    $provider->return($this->get(route('sso.confirm', ['tab' => 1])), ['auth_time' => now()->timestamp])
        ->assertOk()->assertSee('Close this tab');

    expect(session('auth.password_confirmed_at'))->toBe(now()->timestamp);
});

it('does not take these for a confirmation', function (array $claims, string $message) {
    $provider = FakeOidcProvider::install();
    $this->actingAs(passwordlessSsoUser());

    $provider->return($this->get(route('sso.confirm')), $claims)->assertRedirect(route('password.confirm'));

    $this->get(route('password.confirm'))->assertSee($message);
    $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
})->with([
    'someone else' => [fn () => ['sub' => 'another', 'auth_time' => now()->timestamp], 'You signed in as someone else'],
    'a sign-in from earlier' => [fn () => ['auth_time' => now()->subMinutes(30)->timestamp], 'ask you to sign in again'],
    'a provider that does not say when' => [fn () => ['auth_time' => null], 'working right now'],
]);

it('does not confirm for an account that signed in during the trip', function () {
    $provider = FakeOidcProvider::install();
    $this->actingAs(passwordlessSsoUser());
    $leaving = $this->get(route('sso.confirm'));

    $this->actingAs(User::factory()->create());
    $provider->return($leaving, ['auth_time' => now()->timestamp]);

    expect(session('auth.password_confirmed_at'))->toBeNull();
});

it('keeps asking people with a password for their password', function () {
    FakeOidcProvider::install();
    $user = connectedSsoUser();
    $this->actingAs($user);
    session(['auth.password_confirmed_at' => now()->timestamp]);

    expect(IdentityConfirmation::usesProvider($user))->toBeFalse()
        ->and(IdentityConfirmation::passes($user, 'wrong'))->toBeFalse()
        ->and(IdentityConfirmation::passes($user, ''))->toBeFalse()
        ->and(IdentityConfirmation::passes($user, 'password'))->toBeTrue();
});

it('counts a confirmation elsewhere for five minutes', function () {
    FakeOidcProvider::install();
    $user = passwordlessSsoUser();
    $this->actingAs($user);

    expect(IdentityConfirmation::passes($user, ''))->toBeFalse();

    session(['auth.password_confirmed_at' => now()->timestamp]);
    expect(IdentityConfirmation::passes($user, ''))->toBeTrue();

    $this->travel(6)->minutes();
    expect(IdentityConfirmation::passes($user, ''))->toBeFalse();
});

it('lets someone without a password close the books', function () {
    FakeOidcProvider::install();
    $user = passwordlessSsoUser();
    $company = Company::factory()->create();
    $company->members()->attach($user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $company);

    $page = Livewire::actingAs($user)->test('pages::companies.edit', ['company' => $company])
        ->assertSee('Confirm with Example ID')
        ->set('lockDate', '2026-01-31')
        ->set('lockMode', PeriodLockMode::Block->value)
        ->call('confirmLockDate')
        ->assertHasErrors('lockPassword');
    expect($company->fresh()->lock_date)->toBeNull();

    session(['auth.password_confirmed_at' => now()->timestamp]);
    $page->call('confirmLockDate')->assertHasNoErrors();

    expect($company->fresh()->lock_date->toDateString())->toBe('2026-01-31')
        ->and(AccountingAuditLog::query()->where('action', AuditAction::PeriodLockChanged->value)->exists())->toBeTrue();
});

it('lets someone without a password override a closed period', function () {
    FakeOidcProvider::install();
    $user = passwordlessSsoUser();
    $company = Company::factory()->create(['lock_date' => '2026-07-31', 'lock_mode' => PeriodLockMode::Block]);
    $company->members()->attach($user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $company);
    [$debit, $credit] = Account::query()->whereIn('subtype', [AccountSubtype::CurrentAsset->value, AccountSubtype::Expense->value])->orderBy('code')->get()->unique('subtype')->values();

    $form = Livewire::actingAs($user)->test('pages::journal.form', ['company' => $company])
        ->set('entryDate', '2026-07-31')
        ->set('lines.0.account_id', $debit->id)->set('lines.0.debit', '10.00')
        ->set('lines.1.account_id', $credit->id)->set('lines.1.credit', '10.00')
        ->call('postEntry')
        ->assertSee('Confirm with Example ID')
        ->call('confirmPeriodLockOverride')
        ->assertHasErrors('periodLockPassword');
    expect(JournalEntry::query()->where('is_posted', true)->count())->toBe(0);

    session(['auth.password_confirmed_at' => now()->timestamp]);
    $form->call('confirmPeriodLockOverride')->assertHasNoErrors();

    expect(JournalEntry::query()->where('is_posted', true)->count())->toBe(1);
});

it('lets someone without a password sign out their other sessions', function () {
    config(['session.driver' => 'database']);
    FakeOidcProvider::install();
    $user = passwordlessSsoUser();
    DB::table('sessions')->insert(['id' => 'elsewhere', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);

    $page = Livewire::actingAs($user)->test('pages::settings.security')->call('logoutOtherSessions')->assertHasErrors('logoutPassword');
    expect(DB::table('sessions')->where('id', 'elsewhere')->exists())->toBeTrue();

    session(['auth.password_confirmed_at' => now()->timestamp]);
    $before = $user->fresh()->remember_token;
    $page->call('logoutOtherSessions')->assertHasNoErrors();

    expect(DB::table('sessions')->where('id', 'elsewhere')->exists())->toBeFalse()
        ->and($user->fresh()->remember_token)->not->toBe($before);
});

it('lets someone without a password delete their account', function () {
    FakeOidcProvider::install();
    $user = passwordlessSsoUser();
    $user->companies()->detach();

    $modal = Livewire::actingAs($user)->test('pages::settings.delete-user-modal')->call('deleteUser')->assertHasErrors('password');
    expect($user->fresh())->not->toBeNull();

    session(['auth.password_confirmed_at' => now()->timestamp]);
    $modal->call('deleteUser')->assertHasNoErrors();

    expect(User::query()->whereKey($user->id)->exists())->toBeFalse()
        ->and(UserIdentity::query()->count())->toBe(0);
});

it('says how to get a password when single sign-on is gone', function () {
    FakeOidcProvider::install();
    $user = passwordlessSsoUser();
    config(['sso.enabled' => false]);

    $this->actingAs($user)->get(route('password.confirm'))->assertOk()
        ->assertSee('data-test="no-password-hint"', false)
        ->assertDontSee('Confirm with Example ID');
});
