<?php

use App\Actions\Portal\RequestPortalLoginLink;
use App\Actions\Sales\SendCustomerStatement;
use App\Actions\Sales\SendInvoiceReminder;
use App\Actions\Sales\SendInvoiceToCustomer;
use App\Enums\CustomerStatementType;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmployeePayrollProfile;
use App\Models\InvoiceReminderLog;
use App\Models\PayrollSchedule;
use App\Models\ReminderTier;
use App\Models\User;
use App\Notifications\Portal\PortalLoginLinkNotification;
use App\Notifications\Sales\InvoiceReminderNotification;
use App\Notifications\Sales\InvoiceSharedNotification;
use App\Services\Posting\InvoicePoster;
use App\Support\Mail\Recipients;
use App\Support\Security\PortalLinkThrottle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * The portals' sign-in forms are public: what they let a stranger do is
 * limited by who it is done to, not by the stranger's address.
 */

beforeEach(function () {
    Notification::fake();

    $this->company = Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true]);
    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'email' => 'buyer@acme.test', 'is_customer' => true, 'is_active' => true]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('sends one contact a few sign-in links an hour, whatever address asks', function () {
    foreach (range(1, 8) as $i) {
        request()->server->set('REMOTE_ADDR', "203.0.113.{$i}");
        app(RequestPortalLoginLink::class)->handle($this->company, 'BUYER@acme.test');
    }

    Notification::assertSentToTimes($this->customer, PortalLoginLinkNotification::class, PortalLinkThrottle::PER_CONTACT_PER_HOUR);

    $this->travel(61)->minutes();
    app(RequestPortalLoginLink::class)->handle($this->company, 'buyer@acme.test');
    Notification::assertSentToTimes($this->customer, PortalLoginLinkNotification::class, PortalLinkThrottle::PER_CONTACT_PER_HOUR + 1);
});

it('limits an organization\'s sign-in links an hour across its contacts', function () {
    $contacts = collect(range(1, 25))->map(fn (int $i) => Contact::create(['display_name' => "C{$i}", 'email' => "c{$i}@acme.test", 'is_customer' => true, 'is_active' => true]));

    foreach ($contacts as $contact) {
        foreach (range(1, 3) as $again) {
            app(RequestPortalLoginLink::class)->handle($this->company, $contact->email);
        }
    }

    expect(Notification::sentNotifications())->not->toBeEmpty();
    $sent = $contacts->sum(fn (Contact $contact) => Notification::sent($contact, PortalLoginLinkNotification::class)->count());
    expect($sent)->toBe(PortalLinkThrottle::PER_COMPANY_PER_HOUR);
});

it('answers the same over the limit as under it', function () {
    foreach (range(1, 4) as $i) {
        request()->server->set('REMOTE_ADDR', "203.0.113.{$i}");
        Livewire::test('pages::portal.login', ['company' => $this->company])
            ->set('email', 'buyer@acme.test')->call('submit')
            ->assertHasNoErrors()->assertSet('sent', true);
    }
});

it('limits password guesses at one employee account across addresses', function () {
    $employee = Contact::create(['display_name' => 'Alice', 'email' => 'alice@emp.test', 'is_employee' => true, 'is_active' => true]);
    EmployeePayrollProfile::factory()->create(['contact_id' => $employee->id, 'payroll_schedule_id' => PayrollSchedule::factory()->create()->id, 'is_active' => true]);
    $employee->portal_password = 'right-password-1';
    $employee->save();

    $attempt = function (int $i, string $password) {
        $page = Livewire::test('pages::employee-portal.login', ['company' => $this->company]);
        request()->server->set('REMOTE_ADDR', "198.51.100.{$i}");
        RateLimiter::clear('employee-portal-password:'.$this->company->id.'|alice@emp.test|'.request()->ip());

        return $page->set('email', 'alice@emp.test')->set('password', $password)->call('login');
    };

    foreach (range(1, 10) as $i) {
        $attempt($i, 'wrong')->assertHasErrors('email');
    }

    $attempt(11, 'right-password-1')->assertHasErrors('email');
    $this->assertGuest('customer');
    expect(Hash::check('right-password-1', $employee->fresh()->portal_password))->toBeTrue();
});

it('does not say which organizations exist when nobody could sign in to their portal', function () {
    $empty = Company::factory()->create();
    app()->forgetInstance('current_company');

    $this->get('/pay/'.$empty->slug.'/login')->assertNotFound();
    $this->get('/pay/no-such-organization/login')->assertNotFound();
    $this->get('/pay/'.$empty->slug)->assertNotFound();
    $this->get('/my-pay/'.$this->company->slug.'/login')->assertNotFound();
    $this->get('/pay/'.$this->company->slug.'/login')->assertOk();
});

it('keeps the organization\'s id out of the public sign-in pages', function () {
    $html = Livewire::test('pages::portal.login', ['company' => $this->company])->snapshot['data'];

    expect($html)->not->toHaveKey('company')->toHaveKey('companySlug');
});

it('answers a password reset request the same whether or not the address has an account', function () {
    $known = User::factory()->create();

    $responses = collect([$known->email, $known->email, 'nobody@example.test'])->map(function (string $email) {
        $response = $this->post(route('password.email'), ['email' => $email]);

        return [$response->status(), $response->getSession()->get('status'), $response->getSession()->get('errors')?->all()];
    });

    expect($responses->unique()->count())->toBe(1)
        ->and($responses->first()[1])->not->toBeNull();
});

it('sends a document to at most ten addresses, To, CC and BCC together', function () {
    $invoice = editLockDraftInvoice($this->company);
    $many = collect(range(1, Recipients::MAX))->map(fn (int $i) => "r{$i}@acme.test")->all();

    expect(fn () => app(SendInvoiceToCustomer::class)->handle($this->company, $invoice, $many, 'Hi', ['one-more@acme.test'], bypassOptIn: true))
        ->toThrow(ValidationException::class);
    expect(fn () => app(SendCustomerStatement::class)->handle($this->company, $this->customer, CustomerStatementType::cases()[0], null, CarbonImmutable::now(), [...$many, 'x@acme.test'], 'Hi'))
        ->toThrow(ValidationException::class);

    app(SendInvoiceToCustomer::class)->handle($this->company, $invoice, $many, 'Hi', bypassOptIn: true);
    Notification::assertSentOnDemandTimes(InvoiceSharedNotification::class, 1);
});

it('shows the limit on the invoice form', function () {
    $invoice = editLockDraftInvoice($this->company);

    Livewire::actingAs(actAsCompanyOwner($this->company))
        ->test('pages::invoices.show', ['company' => $this->company, 'invoice' => $invoice])
        ->set('sendToEmail', 'a@acme.test')
        ->set('sendCc', collect(range(1, 6))->map(fn (int $i) => "c{$i}@acme.test")->implode(','))
        ->set('sendBcc', collect(range(1, 6))->map(fn (int $i) => "b{$i}@acme.test")->implode(','))
        ->call('sendToClient')
        ->assertHasErrors('sendToEmail');

    Notification::assertNothingSent();
});

it('gives a reminder\'s claim back when the mail is cancelled', function () {
    $invoice = editLockDraftInvoice($this->company);
    $invoice->contact->update(['email' => 'buyer2@acme.test', 'reminder_emails_enabled' => true]);
    $invoice->update(['reminders_enabled' => true]);
    app(InvoicePoster::class)->post($invoice);
    $tier = ReminderTier::create(['name' => 'First', 'offset_days' => 1, 'subject' => 'Overdue', 'body' => 'Please pay.', 'is_active' => true]);

    expect(app(SendInvoiceReminder::class)->handle($this->company, $invoice->refresh(), $tier))->toBeTrue();
    expect(InvoiceReminderLog::query()->count())->toBe(1);

    Notification::assertSentOnDemand(InvoiceReminderNotification::class, function (InvoiceReminderNotification $notification): bool {
        $notification->releaseClaim();

        return true;
    });

    expect(InvoiceReminderLog::query()->count())->toBe(0);
});
