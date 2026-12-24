<?php

use App\Actions\Companies\Joining\ApproveJoinRequest;
use App\Actions\Companies\Joining\RequestToJoin;
use App\Actions\Companies\Joining\SaveJoinDomain;
use App\Actions\Companies\Members\AcceptInvitation;
use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Enums\PermissionAction;
use App\Enums\PredefinedRole;
use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Models\CompanyInvitation;
use App\Models\CompanyJoinDomain;
use App\Models\CompanyJoinRequest;
use App\Models\Role;
use App\Models\SecurityLog;
use App\Models\User;
use App\Notifications\Companies\JoinRequestApproved;
use App\Notifications\Companies\JoinRequestReceived;
use App\Support\Access\Grant;
use App\Support\Mail\EmailDomain;
use App\Support\Mail\PublicMailDomains;
use App\Support\Sso\JoinableCompanies;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Sso\FakeOidcProvider;

/*
| People who log in with single sign-on and belong to no organization ask to
| join one that accepts their email domain, instead of setting up their own.
| Asking grants nothing until someone there approves it and picks the roles.
*/

/** An organization, with its owner, that lets people at acme.test ask to join. */
function joinableCompany(string $name = 'Acme Ltd.', string $domain = 'acme.test'): Company
{
    $company = Company::factory()->create(['name' => $name]);
    $owner = User::factory()->create(['email' => fake()->unique()->userName().'@'.$domain]);
    $company->memberships()->create(['user_id' => $owner->id, 'role' => CompanyRole::Owner]);
    CompanyJoinDomain::query()->create(['company_id' => $company->id, 'domain' => $domain]);

    return $company;
}

function joinRoleId(Company $company, PredefinedRole $role): int
{
    return (int) Role::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('system_key', $role->value)->value('id');
}

beforeEach(function () {
    Notification::fake();
    $this->provider = FakeOidcProvider::install();
    $this->company = joinableCompany();
    $this->person = connectedSsoUser(['email' => 'Robin@Acme.test']);
    // The factory gives everyone an organization of their own.
    $this->person->companies()->detach();
    $this->person->forceFill(['current_company_id' => null])->save();
    app()->forgetInstance('current_company');
});

afterEach(fn () => app()->forgetInstance('current_company'));

describe('who may ask', function () {
    it('offers the organizations that accept their domain, and no others', function () {
        $second = joinableCompany('Acme Holdings');
        joinableCompany('Elsewhere', 'elsewhere.test');
        joinableCompany('Subdomain', 'sub.acme.test');
        joinableCompany('Deleted Acme')->delete();

        expect(JoinableCompanies::for($this->person)->pluck('id')->all())->toBe([$second->id, $this->company->id]);
    });

    it('offers nothing to someone single sign-on doesn’t vouch for', function (Closure $arrange) {
        $person = $arrange($this->person) ?? $this->person;

        expect(JoinableCompanies::for($person->fresh())->all())->toBe([])
            ->and(fn () => app(RequestToJoin::class)->handle($person->fresh(), $this->company->id))->toThrow(ValidationException::class)
            ->and(CompanyJoinRequest::query()->count())->toBe(0);
    })->with([
        'an unverified address' => [function (User $u) {
            $u->forceFill(['email_verified_at' => null])->save();
        }],
        'a password account' => [fn () => User::factory()->create(['email' => 'other@acme.test'])],
        'a disabled account' => [function (User $u) {
            $u->forceFill(['disabled_at' => now()])->save();
        }],
        'single sign-on switched off' => [function () {
            config(['sso.enabled' => false]);
        }],
        'another client ID since' => [function () {
            FakeOidcProvider::install(['clientId' => 'another-client']);
        }],
    ]);

    it('compares domains exactly, whatever the database’s own comparison finds', function () {
        // MySQL compares without regard to accents, so asking it for acme.test
        // also finds acmé.test. Have the query find such a row on any database.
        $accented = joinableCompany('Acmé', 'acmé.test');
        CompanyJoinDomain::addGlobalScope('accent-insensitive', function ($query): void {
            $query->getQuery()->wheres = [];
            $query->getQuery()->setBindings([]);
        });

        try {
            expect(JoinableCompanies::for($this->person)->pluck('id')->all())->toBe([$this->company->id])
                ->and(JoinableCompanies::accepts($accented, $this->person))->toBeFalse()
                ->and(fn () => app(RequestToJoin::class)->handle($this->person, $accented->id))->toThrow(ValidationException::class);

            $this->person->forceFill(['email' => 'robin@acmé.test'])->save();
            expect(JoinableCompanies::for($this->person->fresh())->pluck('id')->all())->toBe([$accented->id]);
        } finally {
            CompanyJoinDomain::clearBootedModels();
        }
    });

    it('takes an international domain in either spelling as the same one', function () {
        $company = joinableCompany('Acmé', 'acmé.test');
        $owner = $company->owner();
        CompanyJoinDomain::query()->where('company_id', $company->id)->delete();
        app(SaveJoinDomain::class)->add($company, $owner);
        app(SaveJoinDomain::class)->add($company, $owner);

        expect(CompanyJoinDomain::query()->where('company_id', $company->id)->pluck('domain')->all())->toBe(['xn--acm-dma.test'])
            ->and(EmailDomain::of('a@ACMÉ.test.'))->toBe('xn--acm-dma.test')
            ->and(EmailDomain::of('a@xn--acm-dma.test'))->toBe('xn--acm-dma.test')
            ->and(EmailDomain::of('no address'))->toBeNull();

        foreach (['robin@acmé.test', 'robin@xn--acm-dma.test'] as $email) {
            $this->person->forceFill(['email' => $email])->save();
            expect(JoinableCompanies::for($this->person->fresh())->pluck('id')->all())->toBe([$company->id]);
        }
    });

    it('offers nothing for a domain where anyone can get an address, even one saved earlier', function () {
        $company = joinableCompany('Home business', 'gmail.com');
        $this->person->forceFill(['email' => 'robin@gmail.com'])->save();

        expect(JoinableCompanies::for($this->person->fresh())->all())->toBe([])
            ->and(fn () => app(RequestToJoin::class)->handle($this->person->fresh(), $company->id))->toThrow(ValidationException::class);
    });

    it('doesn’t offer one they already belong to', function () {
        $this->company->memberships()->create(['user_id' => $this->person->id, 'role' => CompanyRole::Accountant]);

        expect(JoinableCompanies::for($this->person)->all())->toBe([]);
    });
});

describe('where they land', function () {
    it('sends them to ask rather than to the wizard, unless they choose a new organization', function () {
        $this->provider->signIn(['email' => 'robin@acme.test'])->assertRedirect(route('companies.join', absolute: false));

        $this->get(route('home'))->assertRedirect(route('companies.join'));
        $this->get(route('companies.picker'))->assertRedirect(route('companies.join'));
        $this->get(route('welcome.create-company'))->assertRedirect(route('companies.join'));
        $this->get(route('companies.join'))->assertOk()->assertSee('Acme Ltd.')->assertSee(__('Set up a new organization instead'));
        $this->get(route('welcome.create-company', ['new' => 1]))->assertOk();
    });

    it('shows an invitation first', function () {
        CompanyInvitation::factory()->create(['company_id' => $this->company->id, 'email' => 'robin@acme.test']);

        $this->actingAs($this->person)->get(route('home'))->assertRedirect(route('invitations.index'));
    });

    it('leaves people with no match on the wizard', function () {
        CompanyJoinDomain::query()->delete();

        $this->actingAs($this->person)->get(route('home'))->assertRedirect(route('welcome.create-company'));
        $this->actingAs($this->person)->get(route('companies.join'))->assertRedirect(route('home'));
    });

    it('gives someone waiting no access', function () {
        app(RequestToJoin::class)->handle($this->person, $this->company->id);

        $this->actingAs($this->person)->get(route('dashboard', ['company' => $this->company->slug]))->assertForbidden();
        expect($this->person->belongsToCompany($this->company))->toBeFalse();

        // Nor does belonging to another organization help.
        $elsewhere = joinableCompany('Elsewhere', 'elsewhere.test');
        $elsewhere->memberships()->create(['user_id' => $this->person->id, 'role' => CompanyRole::Accountant]);
        $this->actingAs($this->person->fresh())->get(route('dashboard', ['company' => $this->company->slug]))->assertForbidden();
    });
});

describe('asking', function () {
    it('asks once, emails the owner, and can be withdrawn', function () {
        $page = Livewire::actingAs($this->person)->test('pages::companies.join')
            ->call('askToJoin', $this->company->id)
            ->call('askToJoin', $this->company->id)
            ->assertHasNoErrors()
            ->assertSee(__('Waiting for approval'));

        expect(CompanyJoinRequest::query()->count())->toBe(1)
            ->and(SecurityLog::query()->where('event', SecurityEvent::CompanyJoinRequested->value)->count())->toBe(1);
        Notification::assertSentToTimes($this->company->owner(), JoinRequestReceived::class, 1);

        $page->call('withdraw', $this->company->id)->assertSee(__('Ask to join'));
        expect(CompanyJoinRequest::query()->count())->toBe(0);
    });

    it('refuses an organization that wasn’t offered', function () {
        $elsewhere = joinableCompany('Elsewhere', 'elsewhere.test');

        Livewire::actingAs($this->person)->test('pages::companies.join')
            ->call('askToJoin', $elsewhere->id)
            ->assertHasErrors('join');

        expect(CompanyJoinRequest::query()->count())->toBe(0);
    });

    it('stops someone who keeps withdrawing and asking', function () {
        foreach (range(1, 5) as $ignored) {
            app(RequestToJoin::class)->handle($this->person, $this->company->id)->delete();
        }

        expect(fn () => app(RequestToJoin::class)->handle($this->person, $this->company->id))->toThrow(ValidationException::class);
    });
});

describe('answering', function () {
    beforeEach(function () {
        $this->request = app(RequestToJoin::class)->handle($this->person, $this->company->id);
        app()->instance('current_company', $this->company);
        $this->owner = $this->company->owner();
        session(['auth.password_confirmed_at' => now()->timestamp]);
        $this->page = fn (User $user) => Livewire::actingAs($user)->test('pages::settings.users-and-roles', ['company' => $this->company]);
    });

    it('lets them in with the roles chosen', function () {
        $sales = joinRoleId($this->company, PredefinedRole::Sales);

        ($this->page)($this->owner)
            ->assertSee('Robin@Acme.test')
            ->call('openApprove', $this->request->id)
            ->call('approveJoinRequest')
            ->assertHasErrors('approveRoleIds')
            ->set('approveRoleIds', [$sales])
            ->call('approveJoinRequest')
            ->assertHasNoErrors();

        $membership = $this->company->memberships()->where('user_id', $this->person->id)->sole();
        expect($membership->role)->toBe(CompanyRole::Custom)
            ->and(DB::table('company_member_roles')->where('company_member_id', $membership->id)->pluck('role_id')->all())->toBe([$sales])
            ->and(CompanyJoinRequest::query()->count())->toBe(0);
        Notification::assertSentTo($this->person, JoinRequestApproved::class);

        $this->actingAs($this->person->fresh())->get(route('home'))->assertRedirect('/'.$this->company->slug.'/dashboard');
    });

    it('declines for good, but still allows an invitation', function () {
        ($this->page)($this->owner)->call('declineJoinRequest', $this->request->id)->assertHasNoErrors()->assertDontSee('Robin@Acme.test');

        expect($this->request->fresh()->isDeclined())->toBeTrue()
            ->and(fn () => app(RequestToJoin::class)->handle($this->person, $this->company->id))->toThrow(ValidationException::class);
        Livewire::actingAs($this->person)->test('pages::companies.join')
            ->assertSee(__('Your request was declined. Ask the organization to invite you.'))
            ->call('withdraw', $this->company->id);
        expect(CompanyJoinRequest::query()->count())->toBe(1);

        $invitation = CompanyInvitation::factory()->create(['company_id' => $this->company->id, 'email' => 'robin@acme.test']);
        app(AcceptInvitation::class)->handle($invitation, $this->person);
        expect($this->person->belongsToCompany($this->company))->toBeTrue()
            ->and(CompanyJoinRequest::query()->count())->toBe(0);
    });

    it('never gives more than the person approving holds', function () {
        $manager = grantedMember($this->company, [Activity::Invitations->value => Grant::partial(PermissionAction::View, PermissionAction::Create)]);
        $full = joinRoleId($this->company, PredefinedRole::FullAccess);

        expect(fn () => app(ApproveJoinRequest::class)->handle($this->company, $manager, $this->request, [$full]))
            ->toThrow(ValidationException::class, 'You can only give someone permissions you hold yourself.');
        expect($this->person->belongsToCompany($this->company))->toBeFalse();
    });

    it('is refused to someone who may not invite people', function () {
        $sales = predefinedRoleMember($this->company, PredefinedRole::Sales);

        ($this->page)($sales)->assertDontSee('Robin@Acme.test')->call('declineJoinRequest', $this->request->id)->assertForbidden();

        expect($this->request->fresh()->isDeclined())->toBeFalse();
    });

    it('can’t answer another organization’s request', function () {
        $other = joinableCompany('Other', 'other.test');

        expect(fn () => app(ApproveJoinRequest::class)->handle($other, $other->owner(), $this->request, [joinRoleId($other, PredefinedRole::Sales)]))
            ->toThrow(HttpException::class);
    });

    it('refuses an account disabled, or a request withdrawn, since it was made', function () {
        $roles = [joinRoleId($this->company, PredefinedRole::Sales)];
        $approve = fn () => app(ApproveJoinRequest::class)->handle($this->company, $this->owner, $this->request, $roles);

        $this->person->forceFill(['disabled_at' => now()])->save();
        expect($approve)->toThrow(ValidationException::class);

        // Or an address that has moved to a domain the organization doesn't accept.
        $this->person->forceFill(['disabled_at' => null, 'email' => 'robin@elsewhere.test'])->save();
        expect($approve)->toThrow(ValidationException::class, 'isn’t at a domain that may ask to join')
            ->and($this->request->fresh())->not->toBeNull();

        $this->person->forceFill(['email' => 'robin@acme.test'])->save();
        CompanyJoinRequest::query()->delete();
        expect($approve)->toThrow(ValidationException::class)
            ->and($this->person->belongsToCompany($this->company))->toBeFalse();
    });
});

describe('the domains an organization accepts', function () {
    it('lets the owner add and remove their own', function () {
        CompanyJoinDomain::query()->delete();
        app()->instance('current_company', $this->company);
        session(['auth.password_confirmed_at' => now()->timestamp]);

        $page = Livewire::actingAs($this->company->owner())->test('pages::settings.users-and-roles', ['company' => $this->company])
            ->assertSee(__('Who may ask to join'))
            ->call('addJoinDomain')->assertHasNoErrors();
        expect(CompanyJoinDomain::query()->pluck('domain')->all())->toBe(['acme.test']);

        $page->call('removeJoinDomain', 'acme.test');
        expect(CompanyJoinDomain::query()->count())->toBe(0);
    });

    it('refuses a domain where anyone can get an address, and says so', function () {
        $this->company->owner()->forceFill(['email' => 'boss@gmail.com'])->save();
        $owner = $this->company->owner()->fresh();

        expect(fn () => app(SaveJoinDomain::class)->add($this->company, $owner))->toThrow(ValidationException::class, 'Anyone can get an email address at gmail.com')
            ->and(CompanyJoinDomain::query()->pluck('domain')->all())->toBe(['acme.test']);

        app()->instance('current_company', $this->company);
        session(['auth.password_confirmed_at' => now()->timestamp]);
        Livewire::actingAs($owner)->test('pages::settings.users-and-roles', ['company' => $this->company])
            ->assertSee(PublicMailDomains::refusal('gmail.com'))
            ->assertDontSeeHtml('data-test="add-join-domain"')
            ->call('addJoinDomain')
            ->assertHasErrors('domain');
        expect(CompanyJoinDomain::query()->pluck('domain')->all())->toBe(['acme.test']);
    });

    it('knows the public mail domains from an organization’s own', function (string $domain, bool $public) {
        expect(PublicMailDomains::includes($domain))->toBe($public);
    })->with([
        ['gmail.com', true], ['GMail.com', true], ['outlook.com', true], ['hotmail.co.uk', true], ['hotmail.fr', true],
        ['live.ca', true], ['yahoo.ca', true], ['yahoo.com.au', true], ['icloud.com', true], ['me.com', true],
        ['proton.me', true], ['aol.com', true], ['gmx.de', true], ['mail.com', true], ['shaw.ca', true], ['telus.net', true],
        ['rogers.com', true], ['bell.net', true], ['nf.sympatico.ca', true], ['btinternet.com', true], ['comcast.net', true],
        ['acme.test', false], ['notgmail.com', false], ['gmail.com.acme.test', false], ['live.acme.ca', false], ['bell.ca', false],
    ]);

    it('is only the owner’s to change', function () {
        $manager = predefinedRoleMember($this->company, PredefinedRole::FullAccess);

        expect(fn () => app(SaveJoinDomain::class)->add($this->company, $manager))->toThrow(HttpException::class)
            ->and(fn () => app(SaveJoinDomain::class)->remove($this->company, $manager, 'acme.test'))->toThrow(HttpException::class);
    });

    it('isn’t shown without single sign-on', function () {
        config(['sso.enabled' => false]);
        app()->instance('current_company', $this->company);

        Livewire::actingAs($this->company->owner())->test('pages::settings.users-and-roles', ['company' => $this->company])
            ->assertDontSee(__('Who may ask to join'));
    });
});

describe('only site admins may set up organizations', function () {
    beforeEach(function () {
        FakeOidcProvider::install(['createOrganizations' => false]);
        CompanyJoinDomain::query()->delete();
    });

    it('tells someone with nothing to join whom to ask', function () {
        $this->actingAs($this->person)->get(route('home'))->assertRedirect(route('companies.join'));
        $this->actingAs($this->person)->get(route('welcome.create-company', ['new' => 1]))->assertRedirect(route('companies.join'));
        $this->actingAs($this->person)->get(route('companies.join'))->assertOk()
            ->assertSee(__('Ask your administrator to invite you to one.'))
            ->assertDontSee(__('Set up a new organization instead'));
    });

    it('refuses every way of making one, to members too', function () {
        $member = $this->company->owner();
        $this->actingAs($member)->get(route('companies.setup'))->assertRedirect(route('companies.picker'));
        $this->actingAs($member)->get(route('companies.restore'))->assertForbidden();
        $this->actingAs($member)->get(route('companies.picker'))->assertOk()->assertDontSee(__('New organization'));

        Livewire::actingAs($member)->test('pages::companies.index')->assertDontSee('companies-new-company-button')->call('createCompany')->assertForbidden();
    });

    it('stops a page that was open when it was turned off', function (string $component, string $method) {
        FakeOidcProvider::install();
        $page = Livewire::actingAs($this->company->owner())->test($component);
        FakeOidcProvider::install(['createOrganizations' => false]);

        $page->call($method)->assertForbidden();
    })->with([
        ['pages::welcome.setup-wizard', 'createCompany'],
        ['pages::welcome.setup-wizard', 'beginImport'],
        ['pages::companies.restore', 'inspect'],
        ['pages::companies.restore', 'confirm'],
    ]);

    it('still lets a site admin, and everyone once single sign-on is off', function () {
        expect(User::factory()->siteAdmin()->create()->can('create', Company::class))->toBeTrue()
            ->and($this->person->can('create', Company::class))->toBeFalse();

        config(['sso.enabled' => false]);
        expect($this->person->can('create', Company::class))->toBeTrue();
    });
});

it('sends emails that link to the organization', function () {
    $received = (new JoinRequestReceived($this->company, $this->person))->toMail($this->company->owner());
    $approved = (new JoinRequestApproved($this->company))->toMail($this->person);

    expect($received->actionUrl)->toEndWith('/'.$this->company->slug.'/settings/users-and-roles')
        ->and($approved->actionUrl)->toEndWith('/'.$this->company->slug.'/dashboard');
});
