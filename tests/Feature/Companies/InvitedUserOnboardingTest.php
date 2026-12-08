<?php

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\CompanyInvitation;
use App\Models\User;
use App\Support\Legal\LegalDocuments;
use App\Support\SiteSettings;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

/**
 * Someone invited to an organization joins it; they are never sent to the
 * new-organization wizard first. Before this, the invitation lived only in the
 * session's intended URL, so signing up at the site directly, confirming the
 * email address in another browser, or a link that couldn't be used all ended
 * on "Setup your organization".
 */

/**
 * A person with an account and no organization, as a fresh sign-up has.
 * make()->save() skips the factory's afterCreating hook, which would give them
 * a personal organization; the legal terms are recorded as registration does.
 */
function companylessInvitee(string $email = 'invitee@example.com', bool $verified = true): User
{
    $user = User::factory()
        ->when(! $verified, fn ($factory) => $factory->unverified())
        ->make(['email' => $email]);
    $user->save();

    app(LegalDocuments::class)->record($user, ['terms', 'privacy']);

    return $user->fresh();
}

function invitationTo(Company $company, string $email = 'invitee@example.com', array $attributes = []): CompanyInvitation
{
    $owner = User::factory()->create(['name' => 'Terry Owner']);
    $company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);

    return CompanyInvitation::factory()->create([
        'company_id' => $company->id,
        'email' => $email,
        'role' => CompanyRole::Accountant,
        'invited_by' => $owner->id,
        ...$attributes,
    ]);
}

describe('a signed-in person with no organization and a pending invitation', function () {
    beforeEach(function () {
        $this->company = Company::factory()->create(['name' => 'Coastal Books Ltd.']);
        $this->invitation = invitationTo($this->company);
        $this->invitee = companylessInvitee();
    });

    it('starts on their invitations, not the wizard', function () {
        $this->actingAs($this->invitee)->get(route('home'))
            ->assertRedirect(route('invitations.index'));

        // Any other page a company-less user opens (EnsureUserHasCompany).
        $this->actingAs($this->invitee)->get(route('companies.picker'))
            ->assertRedirect(route('invitations.index'));
    });

    it('is sent from the wizard to their invitations unless they chose a new organization', function () {
        $this->actingAs($this->invitee)->get(route('welcome.create-company'))
            ->assertRedirect(route('invitations.index'));

        $this->actingAs($this->invitee)->get(route('welcome.create-company', ['new' => 1]))
            ->assertOk()
            ->assertSee(__('Setup your organization'));
    });

    it('lands on their invitations after logging in', function () {
        $this->post(route('login.store'), ['email' => $this->invitee->email, 'password' => 'password'])
            ->assertRedirect(route('invitations.index'));
    });

    it('sees who invited them and joins with the invitation’s access', function () {
        $this->actingAs($this->invitee)->get(route('invitations.index'))
            ->assertOk()
            ->assertSee('Coastal Books Ltd.')
            ->assertSee(__(':inviterName invited you to join :companyName', ['inviterName' => 'Terry Owner', 'companyName' => 'Coastal Books Ltd.']))
            ->assertSee(__('Set up a new organization instead'))
            // A bare join(…) in wire:click is Array.prototype.join in the browser.
            ->assertSee('wire:click="joinOrganization('.$this->invitation->id.')"', false);

        Livewire::actingAs($this->invitee)
            ->test('pages::companies.pending-invitations')
            ->call('joinOrganization', $this->invitation->id)
            ->assertHasNoErrors()
            ->assertRedirect(route('dashboard', ['company' => $this->company->slug]));

        expect($this->invitation->fresh()->accepted_at)->not->toBeNull()
            ->and($this->invitee->fresh()->companyRole($this->company))->toBe(CompanyRole::Accountant)
            ->and($this->invitee->fresh()->current_company_id)->toBe($this->company->id);
    });

    it('cannot join with someone else’s invitation', function () {
        $elsewhere = Company::factory()->create();
        $theirs = invitationTo($elsewhere, 'someone-else@example.com');

        Livewire::actingAs($this->invitee)
            ->test('pages::companies.pending-invitations')
            ->call('joinOrganization', $theirs->id)
            ->assertHasErrors(['invitation'])
            ->assertNoRedirect();

        expect($this->invitee->fresh()->belongsToCompany($elsewhere))->toBeFalse()
            ->and($theirs->fresh()->accepted_at)->toBeNull();
    });

    it('matches the invited address whatever its case', function () {
        $this->invitation->update(['email' => 'Invitee@Example.COM']);

        expect($this->invitee->pendingInvitations()->pluck('id')->all())->toBe([$this->invitation->id]);
    });
});

describe('the wizard and the invitations page for someone with nothing waiting', function () {
    it('keeps the wizard for a company-less person who was not invited', function () {
        $user = companylessInvitee();

        $this->actingAs($user)->get(route('home'))
            ->assertRedirect(route('welcome.create-company', absolute: false));

        $this->actingAs($user)->get(route('welcome.create-company'))
            ->assertOk()
            ->assertSee('data-test="wizard-invitation-hint"', false);
    });

    it('sends someone with no invitations away from the invitations page', function () {
        Livewire::actingAs(companylessInvitee())
            ->test('pages::companies.pending-invitations')
            ->assertRedirect(route('home'));
    });

    it('does not point an existing member to their invitation email when they add an organization', function () {
        $member = User::factory()->create();

        $this->actingAs($member)->get(route('companies.setup'))
            ->assertOk()
            ->assertDontSee('data-test="wizard-invitation-hint"', false);
    });
});

describe('invitations that are not offered', function () {
    it('leaves out invitations that can no longer be accepted', function (Closure $spoil) {
        $company = Company::factory()->create();
        $invitation = invitationTo($company);
        $spoil($invitation, $company);
        $invitee = companylessInvitee();

        expect($invitee->pendingInvitations())->toBeEmpty();

        $this->actingAs($invitee)->get(route('home'))
            ->assertRedirect(route('welcome.create-company', absolute: false));
    })->with([
        // A Closure-typed parameter receives the dataset's closure unevaluated.
        'expired' => fn (CompanyInvitation $invitation) => $invitation->update(['expires_at' => now()->subMinute()]),
        'accepted' => fn (CompanyInvitation $invitation) => $invitation->update(['accepted_at' => now()]),
        'organization deleted' => fn (CompanyInvitation $invitation, Company $company) => $company->delete(),
    ]);

    it('leaves out an organization they already belong to', function () {
        $company = Company::factory()->create();
        $invitation = invitationTo($company);
        $member = companylessInvitee();
        $company->members()->attach($member, ['role' => CompanyRole::Admin->value]);

        expect($invitation->fresh()->isPending())->toBeTrue()
            ->and($member->pendingInvitations())->toBeEmpty();
    });

    it('never lists invitations for an address nobody has proven, even where verification is optional', function () {
        // Anyone can register any address. Listing invitations by an unproven one
        // would let them join without the code that was emailed to its owner.
        config(['auth.require_email_verification' => false]);

        invitationTo(Company::factory()->create());
        $impostor = companylessInvitee(verified: false);

        expect($impostor->pendingInvitations())->toBeEmpty();

        $this->actingAs($impostor)->get(route('home'))
            ->assertRedirect(route('welcome.create-company', absolute: false));

        Livewire::actingAs($impostor)
            ->test('pages::companies.pending-invitations')
            ->assertRedirect(route('home'));
    });
});

describe('confirming the email address', function () {
    beforeEach(function () {
        $this->company = Company::factory()->create();
        invitationTo($this->company);
        $this->invitee = companylessInvitee(verified: false);
        $this->verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $this->invitee->id, 'hash' => sha1($this->invitee->email)],
        );
    });

    it('lands an invited person on their invitations', function () {
        $this->actingAs($this->invitee)->get($this->verificationUrl)
            ->assertRedirect('/invitations?verified=1');
    });

    it('still reaches the invitations when the remembered page is the wizard', function () {
        // Signed up at /register directly: the `verified` gate remembered /welcome.
        $this->actingAs($this->invitee)
            ->withSession(['url.intended' => url('/welcome')])
            ->get($this->verificationUrl)
            ->assertRedirect(url('/welcome'));

        $this->actingAs($this->invitee->fresh())->get(url('/welcome'))
            ->assertRedirect(route('invitations.index'));
    });
});

describe('following the invitation link while signed out', function () {
    beforeEach(function () {
        $this->company = Company::factory()->create(['name' => 'Coastal Books Ltd.']);
        $this->invitation = invitationTo($this->company);
    });

    it('goes to sign-up when nobody has the address, telling them who invited them', function () {
        $this->get(route('invitations.accept', $this->invitation))
            ->assertRedirect(route('register', ['invitation' => $this->invitation->code]));

        $this->get(route('register', ['invitation' => $this->invitation->code]))
            ->assertOk()
            ->assertSee('data-test="invitation-callout"', false)
            ->assertSee(__(':inviterName invited you to join :companyName', ['inviterName' => 'Terry Owner', 'companyName' => 'Coastal Books Ltd.']))
            ->assertSee('value="invitee@example.com"', false);
    });

    it('goes to log in when the address already has an account', function () {
        companylessInvitee('INVITEE@example.com');

        $this->get(route('invitations.accept', $this->invitation))
            ->assertRedirect(route('login', ['invitation' => $this->invitation->code]));

        $this->get(route('login', ['invitation' => $this->invitation->code]))
            ->assertOk()
            ->assertSee(__('Log in as :email to accept the invitation.', ['email' => 'invitee@example.com']))
            ->assertSee(route('register', ['invitation' => $this->invitation->code]), false);
    });

    it('goes to log in while sign-ups are closed', function () {
        SiteSettings::set('registrations_enabled', false);

        $this->get(route('invitations.accept', $this->invitation))
            ->assertRedirect(route('login', ['invitation' => $this->invitation->code]));
    });

    it('says nothing about an invitation that can no longer be used', function () {
        $this->invitation->update(['expires_at' => now()->subMinute()]);

        $this->get(route('invitations.accept', $this->invitation))
            ->assertRedirect(route('login'));

        $this->get(route('register', ['invitation' => $this->invitation->code]))
            ->assertOk()
            ->assertDontSee('data-test="invitation-callout"', false);
    });

    it('returns to the invitation once they sign in, and joins', function () {
        $invitee = companylessInvitee();

        $this->get(route('invitations.accept', $this->invitation));

        $this->post(route('login.store'), ['email' => $invitee->email, 'password' => 'password'])
            ->assertRedirect(route('invitations.accept', $this->invitation));

        $this->get(route('invitations.accept', $this->invitation))
            ->assertRedirect("/{$this->company->slug}/dashboard");

        expect($invitee->fresh()->belongsToCompany($this->company))->toBeTrue();
    });
});

describe('an invitation link that cannot be used', function () {
    it('says it has expired and what to do, instead of opening the wizard', function () {
        $invitation = invitationTo(Company::factory()->create(), attributes: ['expires_at' => now()->subDay()]);

        $this->actingAs(companylessInvitee())->get(route('invitations.accept', $invitation))
            ->assertOk()
            ->assertSee('data-test="invitation-problem"', false)
            ->assertSee(__('This invitation has expired.'))
            ->assertSee(__('Ask the person who invited you to send a new invitation.'));
    });

    it('tells someone signed in with another address which one they used', function () {
        $invitation = invitationTo(Company::factory()->create());

        $this->actingAs(companylessInvitee('personal@example.com'))->get(route('invitations.accept', $invitation))
            ->assertOk()
            ->assertSee(__('This invitation was sent to a different email address.'))
            ->assertSee(__('You’re signed in as :email. Log out, then log in or create an account with the address the invitation was sent to.', ['email' => 'personal@example.com']))
            ->assertDontSee('invitee@example.com');
    });

    it('refuses an invitation from a deleted organization', function () {
        $company = Company::factory()->create();
        $invitation = invitationTo($company);
        $company->delete();
        $invitee = companylessInvitee();

        $this->actingAs($invitee)->get(route('invitations.accept', $invitation))
            ->assertOk()
            ->assertSee(__('The organization that sent this invitation no longer exists.'));

        expect($invitation->fresh()->accepted_at)->toBeNull()
            ->and($invitee->companies()->withTrashed()->exists())->toBeFalse();
    });

    it('opens the organization when someone who already joined follows the link again', function () {
        $company = Company::factory()->create();
        $invitation = invitationTo($company);
        $invitee = companylessInvitee();

        $this->actingAs($invitee)->get(route('invitations.accept', $invitation))
            ->assertRedirect("/{$company->slug}/dashboard");

        $this->actingAs($invitee->fresh())->get(route('invitations.accept', $invitation))
            ->assertRedirect("/{$company->slug}/dashboard");
    });
});
