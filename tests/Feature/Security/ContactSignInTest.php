<?php

use App\Actions\Contacts\MergeContacts;
use App\Enums\PredefinedRole;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmployeePayrollProfile;
use App\Models\PayrollSchedule;
use App\Models\PortalLoginLink;
use App\Notifications\Portal\PortalEmailChangedNotification;
use App\Support\Access\ApiViewer;
use App\Support\Access\PermissionSet;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * A contact's email signs them in to a portal. A role that can't edit a
 * person's record must not reach it from another list page, nor change the
 * address another area's portal depends on.
 */

beforeEach(function () {
    Notification::fake();

    $this->company = Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true]);
    app()->instance('current_company', $this->company);

    $this->employee = Contact::create(['display_name' => 'Alice', 'email' => 'alice@emp.test', 'is_employee' => true, 'is_active' => true]);
    EmployeePayrollProfile::factory()->create([
        'contact_id' => $this->employee->id,
        'payroll_schedule_id' => PayrollSchedule::factory()->create()->id,
        'is_active' => true,
    ]);

    $this->sales = predefinedRoleMember($this->company, PredefinedRole::Sales);
    $this->purchasing = predefinedRoleMember($this->company, PredefinedRole::Purchasing);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance(ApiViewer::BINDING);
});

it('does not open another kind of contact on a list page', function (string $page, PredefinedRole $role) {
    $member = predefinedRoleMember($this->company, $role);

    Livewire::actingAs($member)->test($page, ['company' => $this->company])
        ->call('openEdit', $this->employee->id)
        ->assertNotFound();

    Livewire::withQueryParams(['edit' => $this->employee->id])->actingAs($member)
        ->test($page, ['company' => $this->company])
        ->assertSet('editingId', null)
        ->assertSet('f_email', '');
})->with([
    ['pages::customers.index', PredefinedRole::Sales],
    ['pages::vendors.index', PredefinedRole::Purchasing],
]);

it('does not list another contact\'s attachments for an id the browser set', function () {
    Livewire::actingAs($this->sales)->test('pages::customers.index', ['company' => $this->company])
        ->set('editingId', $this->employee->id)
        ->assertOk()
        ->assertSet('attachments', fn ($files) => $files->isEmpty());
});

it('refuses a role outside Employees changing an employee\'s email, whatever else they are', function () {
    $this->employee->update(['is_customer' => true]);
    $lock = Livewire::actingAs($this->sales)->test('pages::customers.index', ['company' => $this->company])
        ->call('openEdit', $this->employee->id);

    $lock->set('f_email', 'mallory@evil.test')->call('save')->assertHasErrors('f_email');

    expect($this->employee->refresh()->email)->toBe('alice@emp.test');
    Notification::assertNothingSent();

    // Everything else on the record the role can reach still saves.
    $lock->set('f_email', 'Alice@emp.test')->set('f_phone', '555-1234')->call('save')->assertHasNoErrors();
    expect($this->employee->refresh()->phone)->toBe('555-1234');
});

it('refuses it however the model is written, and from an API key whose creator may not', function () {
    Auth::login($this->purchasing);
    expect(fn () => $this->employee->update(['email' => 'mallory@evil.test']))->toThrow(ValidationException::class);
    Auth::logout();

    app()->instance(ApiViewer::BINDING, PermissionSet::none());
    expect(fn () => $this->employee->refresh()->update(['email' => 'mallory@evil.test']))->toThrow(ValidationException::class);
});

it('drops the portal password and unused links and tells the old address', function () {
    $this->employee->portal_password = 'a-long-password-1';
    $this->employee->save();
    PortalLoginLink::create(['contact_id' => $this->employee->id, 'token_hash' => hash('sha256', 'x'), 'expires_at' => now()->addMinutes(5)]);

    actAsCompanyOwner($this->company);
    $this->employee->update(['email' => 'alice@new.test']);

    expect($this->employee->refresh()->portal_password)->toBeNull()
        ->and(PortalLoginLink::query()->count())->toBe(0);

    Notification::assertSentOnDemand(
        PortalEmailChangedNotification::class,
        fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === ['alice@emp.test'],
    );
});

it('leaves the password alone when only the case of the address changes', function () {
    $this->employee->portal_password = 'a-long-password-1';
    $this->employee->save();

    actAsCompanyOwner($this->company);
    $this->employee->update(['email' => 'ALICE@emp.test']);

    expect($this->employee->refresh()->portal_password)->not->toBeNull();
    Notification::assertNothingSent();
});

it('refuses merging an employee away without Employees permission', function () {
    $target = Contact::create(['display_name' => 'Mallory', 'email' => 'mallory@evil.test', 'is_customer' => true, 'is_active' => true]);
    $ar = predefinedRoleMember($this->company, PredefinedRole::AccountsReceivable);

    $page = Livewire::actingAs($ar)->test('pages::customers.index', ['company' => $this->company]);
    $page->call('openMerge', $target->id)->set('mergeTargetId', $this->employee->id)->set('mergeConfirmed', true)
        ->call('merge')
        ->assertNotFound();

    expect(fn () => app(MergeContacts::class)->handle($this->employee, $target))->toThrow(ValidationException::class);
    expect($this->employee->refresh()->trashed())->toBeFalse();
});

it('still lets the owner merge an employee', function () {
    $target = Contact::create(['display_name' => 'Alice (customer)', 'is_customer' => true, 'is_active' => true]);
    actAsCompanyOwner($this->company);

    app(MergeContacts::class)->handle($this->employee, $target);

    expect($target->refresh()->is_employee)->toBeTrue();
});

it('names neither the new address nor who changed it in the notice', function () {
    $mail = (new PortalEmailChangedNotification($this->company))->toMail((object) []);

    expect((string) $mail->render())->toContain($this->company->brand_name ?: $this->company->name)
        ->not->toContain('@new.test');
});
