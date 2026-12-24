<?php

use App\Actions\Portal\IssuePortalLoginToken;
use App\Actions\Portal\RequestEmployeePortalLoginLink;
use App\Actions\Portal\RequestPortalLoginLink;
use App\Enums\PortalAudience;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmployeePayrollProfile;
use App\Models\PayrollSchedule;
use App\Models\PortalLoginLink;
use App\Notifications\Portal\EmployeePortalLoginLinkNotification;
use App\Notifications\Portal\PortalLoginLinkNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * The two portals share a guard. Each sign-in records which portal it was for
 * and the address it was made with, and the pages hold it to both.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true, 'slug' => 'maple']);
    app()->instance('current_company', $this->company);
    $this->schedule = PayrollSchedule::factory()->create();

    $this->person = function (string $name, string $email, array $attributes = []): Contact {
        $contact = Contact::create(['display_name' => $name, 'email' => $email, 'is_employee' => true, 'is_active' => true, ...$attributes]);
        EmployeePayrollProfile::factory()->create(['contact_id' => $contact->id, 'payroll_schedule_id' => $this->schedule->id, 'is_active' => true]);

        return $contact->refresh();
    };

    $this->both = ($this->person)('Dana', 'dana@example.test', ['is_customer' => true]);

    // Follow a link as a browser would: the next request reads the contact
    // from the session, not from the guard.
    $this->follow = function (string $url) {
        $response = $this->get(parse_url($url, PHP_URL_PATH));
        Auth::forgetGuards();

        return $response;
    };
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('opens only the customer pages with a customer link', function () {
    ($this->follow)(app(IssuePortalLoginToken::class)->handle($this->company, $this->both))->assertRedirect('/pay/maple');

    $this->get('/pay/maple')->assertOk();
    Auth::forgetGuards();

    foreach (['/my-pay/maple', '/my-pay/maple/info', '/my-pay/maple/time', '/my-pay/maple/t4/2025/pdf'] as $page) {
        $this->get($page)->assertRedirect(route('employee-portal.login', ['company' => 'maple']));
        Auth::forgetGuards();
    }

    // The sign-in page is offered rather than bounced back to the dashboard.
    $this->get('/my-pay/maple/login')->assertOk();
});

it('opens both portals with an employee link when the person is a customer too', function () {
    ($this->follow)(app(IssuePortalLoginToken::class)->handle($this->company, $this->both, audience: PortalAudience::Employee))
        ->assertRedirect('/my-pay/maple');

    $this->get('/my-pay/maple')->assertOk();
    Auth::forgetGuards();
    $this->get('/pay/maple')->assertOk();
});

it('refuses each portal\'s link at the other\'s sign-in address', function (PortalAudience $issued, string $consume, string $login) {
    $url = app(IssuePortalLoginToken::class)->handle($this->company, $this->both, audience: $issued);

    $this->get(route($consume, ['company' => 'maple', 'token' => basename($url)]))
        ->assertRedirect(route($login, ['company' => 'maple']));

    $this->assertGuest('customer');
    expect(PortalLoginLink::query()->sole()->used_at)->toBeNull();
})->with([
    [PortalAudience::Customer, 'employee-portal.login.consume', 'employee-portal.login'],
    [PortalAudience::Employee, 'portal.login.consume', 'portal.login'],
]);

it('treats links and sessions from before the portal was recorded as a customer\'s', function () {
    $link = fn (string $token) => PortalLoginLink::create([
        'contact_id' => $this->both->id, 'token_hash' => PortalLoginLink::hashToken($token), 'expires_at' => now()->addMinutes(10),
    ]);
    $link('oldone');

    $this->get('/my-pay/maple/login/oldone')->assertRedirect(route('employee-portal.login', ['company' => 'maple']));
    $this->assertGuest('customer');

    $this->withSession([Auth::guard('customer')->getName() => $this->both->id]);
    Auth::forgetGuards();
    $this->get('/my-pay/maple')->assertRedirect(route('employee-portal.login', ['company' => 'maple']));
    Auth::forgetGuards();
    $this->get('/pay/maple')->assertOk();

    // From its first use it is held to the address like any other.
    $this->both->update(['email' => 'moved@example.test']);
    Auth::forgetGuards();
    $this->get('/pay/maple')->assertRedirect(route('portal.login', ['company' => 'maple']));
});

it('checks the portal again on every Livewire update', function () {
    ($this->follow)(app(IssuePortalLoginToken::class)->handle($this->company, $this->both, audience: PortalAudience::Employee));
    $html = $this->get('/my-pay/maple/info')->assertOk()->getContent();
    livewireReplayEndRequest();
    $snapshot = livewireReplaySnapshotIn($html, 'pages::employee-portal.edit-info');

    Auth::forgetGuards();
    livewireReplay($snapshot, [['$refresh']])->assertOk();

    // The same browser, now signed in through a customer link.
    app()->instance('current_company', $this->company);
    ($this->follow)(app(IssuePortalLoginToken::class)->handle($this->company, $this->both));
    livewireReplayEndRequest();

    expect(livewireReplay($snapshot, [['savePassword']], [
        'password' => 'Correct-Horse-9-battery', 'password_confirmation' => 'Correct-Horse-9-battery',
    ])->status())->not->toBe(200)
        ->and($this->both->refresh()->portal_password)->toBeNull();
});

it('ends an open session when the contact\'s email changes', function (PortalAudience $audience, string $page) {
    ($this->follow)(app(IssuePortalLoginToken::class)->handle($this->company, $this->both, audience: $audience));
    $this->get($page)->assertOk();

    // The same address in another case, and other details, leave it open.
    $this->both->update(['email' => 'DANA@example.test', 'phone' => '555-0100']);
    Auth::forgetGuards();
    $this->get($page)->assertOk();

    $this->both->update(['email' => 'someone.else@example.test']);
    Auth::forgetGuards();
    $this->get($page)->assertRedirect(route($audience->loginRoute(), ['company' => 'maple']));
    Auth::forgetGuards();
    $this->get(route($audience->loginRoute(), ['company' => 'maple']))->assertOk();
})->with([
    [PortalAudience::Customer, '/pay/maple'],
    [PortalAudience::Employee, '/my-pay/maple'],
]);

it('emails everyone who shares an address a link of their own, naming them', function () {
    Notification::fake();
    $ann = ($this->person)('Ann Shared', 'shared@example.test', ['is_customer' => true]);
    $bea = ($this->person)('Bea Shared', 'shared@example.test', ['is_customer' => true]);

    app(RequestEmployeePortalLoginLink::class)->handle($this->company, 'shared@example.test');
    app(RequestPortalLoginLink::class)->handle($this->company, 'shared@example.test');

    foreach ([$ann, $bea] as $contact) {
        foreach ([EmployeePortalLoginLinkNotification::class, PortalLoginLinkNotification::class] as $class) {
            Notification::assertSentTo($contact, $class, function ($notification) use ($contact): bool {
                $link = PortalLoginLink::query()->where('token_hash', PortalLoginLink::hashToken(basename($notification->url)))->sole();

                return $link->contact_id === $contact->id
                    && str_contains((string) $notification->toMail($contact)->render(), $contact->display_name);
            });
        }
    }
});

it('signs in the person whose password it is when an address is shared', function () {
    $ann = ($this->person)('Ann Shared', 'shared@example.test');
    $bea = ($this->person)('Bea Shared', 'shared@example.test');
    $ann->forceFill(['portal_password' => 'password-of-ann-1'])->save();
    $bea->forceFill(['portal_password' => 'password-of-bea-2'])->save();

    $signIn = fn (string $password) => Livewire::test('pages::employee-portal.login', ['company' => $this->company])
        ->set('email', 'shared@example.test')->set('password', $password)->call('login');

    $signIn('neither-of-them-3')->assertHasErrors('email');
    $this->assertGuest('customer');

    $signIn('password-of-bea-2')->assertHasNoErrors();
    $this->assertAuthenticatedAs($bea, 'customer');

    // It is an employee sign-in: the pages open.
    Auth::forgetGuards();
    $this->get('/my-pay/maple')->assertOk()->assertSee('Bea Shared');
    Auth::guard('customer')->logout();

    // With the same password they can't be told apart, so neither is guessed.
    $ann->forceFill(['portal_password' => 'password-of-bea-2'])->save();
    $signIn('password-of-bea-2')->assertHasErrors('email');
    $this->assertGuest('customer');
});
