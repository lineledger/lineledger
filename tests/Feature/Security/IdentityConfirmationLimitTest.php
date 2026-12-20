<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\PeriodLockMode;
use App\Models\Account;
use App\Models\ApiConnectCode;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\Security\IdentityConfirmation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Connect\ConnectLink;
use Tests\Support\Sso\FakeOidcProvider;

/*
 * "Enter your password to do this" on a page that is already open: six tries a
 * minute per person, the same as the Confirm password page, whichever of the
 * prompts they are made on.
 */

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $this->company);
    $this->actingAs($this->user);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/** The consent page of a connect link, with $password typed into it. */
function identityLimitConsent(Company $company, string $password): Testable
{
    return Livewire::withQueryParams(['request' => ConnectLink::pending()])
        ->test('pages::settings.api-key-connect', ['company' => $company])
        ->set('password', $password)
        ->call('approve');
}

/** Use up every try the person has this minute. */
function identityLimitUseUp(User $user): void
{
    for ($i = 0; $i < IdentityConfirmation::MAX_ATTEMPTS; $i++) {
        expect(IdentityConfirmation::passes($user, 'wrong'))->toBeFalse()
            ->and(IdentityConfirmation::refusal($user))->toBe('The password is incorrect.');
    }
}

it('allows as many tries as the Confirm password page', function () {
    $statuses = [];

    do {
        $statuses[] = $this->postJson(route('password.confirm.store'), ['password' => 'wrong'])->status();
    } while (end($statuses) !== 429 && count($statuses) < 50);

    expect(count($statuses) - 1)->toBe(IdentityConfirmation::MAX_ATTEMPTS);

    $this->travel(IdentityConfirmation::ATTEMPTS_DECAY_SECONDS + 1)->seconds();

    $this->postJson(route('password.confirm.store'), ['password' => 'password'])->assertSuccessful();
});

it('stops taking passwords on the consent page after six wrong ones, the right one included', function () {
    for ($i = 0; $i < 6; $i++) {
        identityLimitConsent($this->company, "guess-{$i}")->assertHasErrors(['password' => 'The password is incorrect.']);
    }

    $refused = identityLimitConsent($this->company, 'password')->assertHasErrors('password')->assertNoRedirect();

    expect($refused->errors()->first('password'))->toMatch('/^Too many attempts\. Please try again in \d+ seconds\.$/')
        ->and(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse();

    // Trying on doesn't push the end of the wait back.
    $this->travel(40)->seconds();
    identityLimitConsent($this->company, 'password')->assertHasErrors('password');
    $this->travel(21)->seconds();

    identityLimitConsent($this->company, 'password')->assertHasNoErrors()->assertRedirect();

    expect(ApiConnectCode::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('gives every try back once the password is right', function () {
    foreach (range(1, 3) as $round) {
        for ($i = 0; $i < 5; $i++) {
            expect(IdentityConfirmation::passes($this->user, 'wrong'))->toBeFalse();
        }

        expect(IdentityConfirmation::passes($this->user, 'password'))->toBeTrue();
    }
});

it('counts each person\'s tries by themselves', function () {
    identityLimitUseUp($this->user);

    expect(IdentityConfirmation::passes($this->user, 'password'))->toBeFalse()
        ->and(IdentityConfirmation::passes(User::factory()->create(), 'password'))->toBeTrue();
});

it('counts the tries of every prompt together', function (Closure $try, string $field, Closure $done) {
    identityLimitUseUp($this->user);

    $page = $try($this->company)->assertHasErrors($field);

    expect($page->errors()->first($field))->toStartWith('Too many attempts.')
        ->and($done($this->user, $this->company))->toBeFalse();

    // The same prompt, with the same password, works again a minute later.
    $this->travel(61)->seconds();
    $try($this->company)->assertHasNoErrors();

    expect($done($this->user, $this->company))->toBeTrue();
})->with([
    'approving an app' => [
        fn (Company $company) => identityLimitConsent($company, 'password'),
        'password',
        fn (User $user, Company $company): bool => ApiConnectCode::query()->withoutGlobalScopes()->exists(),
    ],
    'closing the books' => [
        fn (Company $company) => Livewire::test('pages::companies.edit', ['company' => $company])
            ->set('lockDate', '2026-01-31')
            ->set('lockMode', PeriodLockMode::Block->value)
            ->set('lockPassword', 'password')
            ->call('confirmLockDate'),
        'lockPassword',
        fn (User $user, Company $company): bool => $company->fresh()->lock_date !== null,
    ],
    'changing a closed period' => [
        function (Company $company) {
            $company->update(['lock_date' => '2026-07-31', 'lock_mode' => PeriodLockMode::Block]);
            [$debit, $credit] = Account::query()->whereIn('subtype', [AccountSubtype::CurrentAsset->value, AccountSubtype::Expense->value])->orderBy('code')->get()->unique('subtype')->values();

            return Livewire::test('pages::journal.form', ['company' => $company])
                ->set('entryDate', '2026-07-31')
                ->set('lines.0.account_id', $debit->id)->set('lines.0.debit', '10.00')
                ->set('lines.1.account_id', $credit->id)->set('lines.1.credit', '10.00')
                ->call('postEntry')
                ->set('periodLockPassword', 'password')
                ->call('confirmPeriodLockOverride');
        },
        'periodLockPassword',
        fn (User $user, Company $company): bool => JournalEntry::query()->where('is_posted', true)->exists(),
    ],
    'signing out other sessions' => [
        function (Company $company) {
            config(['session.driver' => 'database']);
            DB::table('sessions')->updateOrInsert(['id' => 'elsewhere'], ['user_id' => auth()->id(), 'payload' => '', 'last_activity' => now()->timestamp]);

            return Livewire::test('pages::settings.security')->set('logoutPassword', 'password')->call('logoutOtherSessions');
        },
        'logoutPassword',
        fn (User $user, Company $company): bool => DB::table('sessions')->where('id', 'elsewhere')->doesntExist(),
    ],
    'deleting your account' => [
        function (Company $company) {
            auth()->user()->companies()->detach();

            return Livewire::test('pages::settings.delete-user-modal')->set('password', 'password')->call('deleteUser');
        },
        'password',
        fn (User $user, Company $company): bool => $user->fresh() === null,
    ],
]);

it('counts asking again without having confirmed with the identity provider', function () {
    FakeOidcProvider::install();
    $user = connectedSsoUser(['password' => null]);
    $this->company->members()->attach($user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($user);

    for ($i = 0; $i < IdentityConfirmation::MAX_ATTEMPTS; $i++) {
        expect(IdentityConfirmation::passes($user, ''))->toBeFalse()
            ->and(IdentityConfirmation::refusal($user))->toStartWith('Confirm it\'s you first');
    }

    // Confirmed now, but it has to wait out the minute like anybody else.
    session(['auth.password_confirmed_at' => now()->timestamp]);
    identityLimitConsent($this->company, '')->assertHasErrors('password');
    expect(IdentityConfirmation::refusal($user))->toStartWith('Too many attempts.');

    $this->travel(61)->seconds();
    identityLimitConsent($this->company, '')->assertHasNoErrors()->assertRedirect();

    // And a confirmation gives the tries back.
    expect(IdentityConfirmation::refusal($user))->toStartWith('Confirm it\'s you first');
});

it('still says what is missing when no password is typed to delete an account', function () {
    $this->user->companies()->detach();

    Livewire::test('pages::settings.delete-user-modal')->call('deleteUser')->assertHasErrors(['password' => 'required']);

    expect($this->user->fresh())->not->toBeNull();
});

it('counts tries at the current password on the change-password form with the others', function () {
    $change = fn (string $current, string $new = 'a-new-password-1') => Livewire::test('pages::settings.security')
        ->set('current_password', $current)->set('password', $new)->set('password_confirmation', $new)
        ->call('updatePassword');

    // A guess is told apart from the right password even when the new one is
    // refused, so that is a try too.
    for ($i = 0; $i < 3; $i++) {
        $change("guess-{$i}", 'x')->assertHasErrors(['current_password' => 'The password is incorrect.']);
        $change("guess-{$i}")->assertHasErrors(['current_password' => 'The password is incorrect.']);
    }

    expect($change('password')->assertHasErrors('current_password')->errors()->first('current_password'))->toStartWith('Too many attempts.')
        // The other prompts are out of tries as well.
        ->and(IdentityConfirmation::passes($this->user, 'password'))->toBeFalse()
        ->and(Hash::check('password', (string) $this->user->fresh()->password))->toBeTrue();

    $this->travel(IdentityConfirmation::ATTEMPTS_DECAY_SECONDS + 1)->seconds();
    $change('password')->assertHasNoErrors();

    expect(Hash::check('a-new-password-1', (string) $this->user->fresh()->password))->toBeTrue();
});

it('asks for the password itself to change it, not a confirmation made elsewhere', function () {
    session()->put('auth.password_confirmed_at', now()->timestamp);

    expect(IdentityConfirmation::knowsPassword($this->user, ''))->toBeFalse()
        ->and(IdentityConfirmation::knowsPassword(User::factory()->create(['password' => null]), ''))->toBeFalse()
        ->and(IdentityConfirmation::knowsPassword($this->user, 'password'))->toBeTrue();
});
