<?php

use App\Enums\Country;
use App\Models\Company;
use App\Models\Contact;
use App\Models\InvoiceReminderLog;
use App\Models\ReminderTier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * The scheduler runs reminders:send at 07:30 UTC. Which tier an invoice has
 * reached is decided by the organization's own calendar day.
 */

beforeEach(function () {
    Notification::fake();
    CarbonImmutable::setTestNow('2026-07-01 12:00:00');

    $this->organization = function (string $timezone): void {
        $this->company = Company::factory()
            ->when($timezone === 'Europe/London', fn ($factory) => $factory->forCountry(Country::UnitedKingdom))
            ->create(['timezone' => $timezone]);
        app()->instance('current_company', $this->company);
        $this->customer = Contact::create(['display_name' => 'Customer', 'email' => 'ap@customer.test', 'is_customer' => true, 'reminder_emails_enabled' => true]);
        $this->invoice = overpaymentInvoice($this->customer, 10000, '2026-07-15');
        app()->forgetInstance('current_company');
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
    CarbonImmutable::setTestNow();
});

it('sends each reminder on the organization\'s own day', function (string $timezone) {
    ($this->organization)($timezone);

    $sentOn = [];
    // Every scheduled run from four days before the due date to fifteen after.
    foreach (range(-4, 16) as $offset) {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-15 07:30:00')->addDays($offset));
        $before = InvoiceReminderLog::withoutGlobalScopes()->count();
        $this->artisan('reminders:send', ['company' => $this->company->id, '--sync' => true])->assertSuccessful();

        if (InvoiceReminderLog::withoutGlobalScopes()->count() > $before) {
            $tier = ReminderTier::withoutGlobalScopes()->find(InvoiceReminderLog::withoutGlobalScopes()->latest('id')->value('reminder_tier_id'));
            $sentOn[$tier->offset_days] = $this->company->currentDateTime()->toDateString();
        }
    }

    expect($sentOn)->toBe([-3 => '2026-07-12', 1 => '2026-07-16', 7 => '2026-07-22', 14 => '2026-07-29']);
})->with([
    'London in summer' => ['Europe/London'],
    'Tokyo' => ['Asia/Tokyo'],
    'Vancouver' => ['America/Vancouver'],
]);

it('counts whole local days on the reminders page', function (string $timezone, string $utc, string $says) {
    ($this->organization)($timezone);
    CarbonImmutable::setTestNow($utc);
    app()->instance('current_company', $this->company);
    $this->actingAs(actAsCompanyOwner($this->company));

    Livewire::test('pages::reminders.index', ['company' => $this->company])->assertSee($says);
})->with([
    'Tokyo, the day after it is due' => ['Asia/Tokyo', '2026-07-15 23:00:00', '1 days overdue'],
    'Tokyo, two days before' => ['Asia/Tokyo', '2026-07-12 23:00:00', 'in 2 days'],
    'Vancouver, two days before' => ['America/Vancouver', '2026-07-13 18:00:00', 'in 2 days'],
    'Vancouver, the evening it is due' => ['America/Vancouver', '2026-07-16 04:00:00', 'today'],
]);
