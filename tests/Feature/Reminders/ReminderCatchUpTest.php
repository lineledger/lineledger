<?php

use App\Actions\Recurring\SaveRecurringDocument;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceReminderLog;
use App\Models\RecurringDocument;
use App\Models\ReminderTier;
use App\Notifications\Sales\InvoiceReminderNotification;
use App\Notifications\Sales\InvoiceSharedNotification;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/*
 * A recurring schedule can post an invoice after its due date: it caught up on
 * missed dates, or a draft waited. The reminder steps then count from the day
 * the invoice was posted, in the organization's calendar.
 */

beforeEach(function () {
    Notification::fake();
    CarbonImmutable::setTestNow('2026-07-01 12:00:00');

    $this->organization = function (string $timezone): void {
        $this->company = Company::factory()->create(['timezone' => $timezone]);
        app()->instance('current_company', $this->company);
        $this->customer = Contact::create(['display_name' => 'Acme', 'email' => 'ap@acme.test', 'is_customer' => true, 'invoice_emails_enabled' => true, 'reminder_emails_enabled' => true]);
        // Due the day it is dated, as an invoice without terms is.
        $this->schedule = app(SaveRecurringDocument::class)->handle([
            'document_type' => 'invoice', 'contact_id' => $this->customer->id, 'name' => 'Weekly', 'frequency' => 'weekly',
            'start_date' => '2026-07-01', 'end_type' => 'never', 'automation_mode' => 'post_and_email',
            'lines' => [[
                'account_id' => Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail()->id,
                'description' => 'Service', 'quantity' => '1', 'unit_price_cents' => 5000,
            ]],
        ]);
    };

    // Both morning commands, at the times the scheduler runs them in UTC.
    $this->morning = function (string $date): void {
        app()->forgetInstance('current_company');
        CarbonImmutable::setTestNow($date.' 02:00:00');
        $this->artisan('recurring:generate', ['company' => $this->company->id, '--sync' => true])->assertSuccessful();
        CarbonImmutable::setTestNow($date.' 07:30:00');
        $this->artisan('reminders:send', ['company' => $this->company->id, '--sync' => true])->assertSuccessful();
        app()->instance('current_company', $this->company);
    };

    $this->invoices = fn () => Invoice::query()->where('recurring_document_id', $this->schedule->id)->orderBy('id')->get();

    // offset_days => when, for one invoice.
    $this->steps = fn (Invoice $invoice): array => InvoiceReminderLog::query()->where('invoice_id', $invoice->id)->orderBy('id')->get()
        ->mapWithKeys(fn (InvoiceReminderLog $log): array => [
            ReminderTier::query()->find($log->reminder_tier_id)->offset_days => CarbonImmutable::parse($log->sent_at)->setTimezone($this->company->timezone)->toDateString(),
        ])->all();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    CarbonImmutable::setTestNow();
});

it('starts a caught-up invoice at the first overdue step, the day after it was posted', function (string $timezone, string $catchUp, array $sameRun, array $expected) {
    ($this->organization)($timezone);

    // Four weeks at once; the first was due three weeks ago.
    ($this->morning)($catchUp);
    $first = ($this->invoices)()->first();
    expect(($this->invoices)())->toHaveCount(4)
        ->and($first->due_date->toDateString())->toBe('2026-07-01')
        ->and(($this->steps)($first))->toBe($sameRun);
    Notification::assertSentOnDemandTimes(InvoiceSharedNotification::class, 1);

    $this->schedule->fresh()->update(['is_active' => false]);
    foreach (range(1, 16) as $day) {
        ($this->morning)(CarbonImmutable::parse($catchUp)->addDays($day)->toDateString());
    }

    expect(($this->steps)($first))->toBe($expected);
})->with([
    'London in summer' => ['Europe/London', '2026-07-22', [], [1 => '2026-07-23', 7 => '2026-07-29', 14 => '2026-08-05']],
    'Tokyo' => ['Asia/Tokyo', '2026-07-22', [], [1 => '2026-07-23', 7 => '2026-07-29', 14 => '2026-08-05']],
    // Posted on the evening of the 22nd (02:00 UTC); by 07:30 UTC it is the 23rd there.
    'Vancouver' => ['America/Vancouver', '2026-07-23', [1 => '2026-07-23'], [1 => '2026-07-23', 7 => '2026-07-29', 14 => '2026-08-05']],
]);

it('sends the invoice itself with the reminder of one that was never emailed', function () {
    ($this->organization)('UTC');
    ($this->morning)('2026-07-08');
    [$older, $newest] = ($this->invoices)()->all();
    Notification::assertSentOnDemandTimes(InvoiceSharedNotification::class, 1);
    Notification::assertSentOnDemand(InvoiceSharedNotification::class, fn (InvoiceSharedNotification $mail): bool => $mail->invoice->is($newest));

    ($this->morning)('2026-07-09');

    Notification::assertSentOnDemand(InvoiceReminderNotification::class, function (InvoiceReminderNotification $reminder) use ($older): bool {
        if (! $reminder->invoice->is($older)) {
            return false;
        }
        $mail = $reminder->toMail(new AnonymousNotifiable);

        return $mail->subject === "Invoice {$older->invoice_no} is past due"
            && str_contains($mail->viewData['detailLine'], "Invoice {$older->invoice_no} — 50.00 CAD outstanding, due 2026-07-01.")
            && count($mail->rawAttachments) === 1
            && str_ends_with($mail->rawAttachments[0]['name'], '.pdf');
    });
});

it('counts an invoice posted on time from its due date, as before', function () {
    ($this->organization)('UTC');
    ($this->morning)('2026-07-01');
    $invoice = ($this->invoices)()->sole();
    $this->schedule->fresh()->update(['is_active' => false]);

    foreach (range(2, 16) as $day) {
        ($this->morning)(sprintf('2026-07-%02d', $day));
    }

    expect(($this->steps)($invoice))->toBe([-3 => '2026-07-01', 1 => '2026-07-02', 7 => '2026-07-08', 14 => '2026-07-15']);
});

it('counts an invoice entered by hand from its due date, however late it was posted', function () {
    ($this->organization)('UTC');
    RecurringDocument::query()->delete();
    CarbonImmutable::setTestNow('2026-07-22 02:00:00');
    $invoice = overpaymentInvoice($this->customer, 10000, '2026-07-01');

    ($this->morning)('2026-07-22');

    expect(($this->steps)($invoice))->toBe([14 => '2026-07-22']);
});

it('never goes back to an earlier step than one already sent', function () {
    ($this->organization)('UTC');
    ($this->morning)('2026-07-22');
    $first = ($this->invoices)()->first();
    $final = ReminderTier::query()->where('offset_days', 14)->sole();
    InvoiceReminderLog::create(['company_id' => $this->company->id, 'invoice_id' => $first->id, 'reminder_tier_id' => $final->id, 'sent_to' => 'ap@acme.test', 'sent_at' => now()]);

    ($this->morning)('2026-07-23');

    expect(array_keys(($this->steps)($first)))->toBe([14]);
});
