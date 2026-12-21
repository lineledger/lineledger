<?php

use App\Actions\Accounting\SaveRecurringJournalEntry;
use App\Actions\Recurring\SaveRecurringDocument;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\MemorizedReport;
use App\Models\ReportEmailSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

/*
 * The scheduler runs recurring:generate at 02:00 UTC. What is due is decided by
 * the organization's own calendar day, whichever side of UTC it is on.
 */

afterEach(function () {
    app()->forgetInstance('current_company');
    CarbonImmutable::setTestNow();
});

dataset('local days', [
    // timezone, the run before its 16 July begins or ends, the run on its 16 July
    'London in summer' => ['Europe/London', '2026-07-15 02:00:00', '2026-07-16 02:00:00'],
    'Tokyo' => ['Asia/Tokyo', '2026-07-15 02:00:00', '2026-07-16 02:00:00'],
    'Vancouver' => ['America/Vancouver', '2026-07-16 02:00:00', '2026-07-17 02:00:00'],
]);

it('generates invoices and journal entries on the organization\'s own due day', function (string $timezone, string $dayBefore, string $dueDay) {
    CarbonImmutable::setTestNow('2026-07-01 12:00:00');
    $company = Company::factory()
        ->when($timezone === 'Europe/London', fn ($factory) => $factory->forCountry(Country::UnitedKingdom))
        ->create(['timezone' => $timezone]);
    app()->instance('current_company', $company);
    $account = fn (AccountSubtype $subtype): int => Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail()->id;
    $cadence = ['frequency' => 'monthly', 'start_date' => '2026-07-16', 'day_of_month' => 16, 'end_type' => 'never'];

    $invoices = app(SaveRecurringDocument::class)->handle([
        'document_type' => 'invoice', 'name' => 'Retainer', 'automation_mode' => 'post', ...$cadence,
        'contact_id' => Contact::create(['display_name' => 'Customer', 'is_customer' => true])->id,
        'lines' => [['item_id' => null, 'account_id' => $account(AccountSubtype::Income), 'description' => 'Service', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => null]],
    ]);
    $journal = app(SaveRecurringJournalEntry::class)->handle([
        'name' => 'Accrual', 'memo' => 'Accrual', ...$cadence,
        'lines' => [
            ['account_id' => $account(AccountSubtype::Expense), 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => $account(AccountSubtype::Bank), 'debit_cents' => 0, 'credit_cents' => 5000],
        ],
    ]);
    app()->forgetInstance('current_company');

    $run = function (string $utc) use ($company): void {
        CarbonImmutable::setTestNow($utc);
        test()->artisan('recurring:generate', ['company' => $company->id, '--sync' => true])->assertSuccessful();
    };
    $dates = fn (): array => [
        Invoice::withoutGlobalScopes()->where('recurring_document_id', $invoices->id)->orderBy('id')->get()->map(fn (Invoice $i) => $i->invoice_date->toDateString())->all(),
        JournalEntry::withoutGlobalScopes()->where('recurring_journal_entry_id', $journal->id)->orderBy('id')->get()->map(fn (JournalEntry $e) => $e->entry_date->toDateString())->all(),
    ];

    $run($dayBefore);
    expect($dates())->toBe([[], []]);

    $run($dueDay);
    expect($dates())->toBe([['2026-07-16'], ['2026-07-16']]);

    // The same day again, and the next: nothing twice.
    $run($dueDay);
    $run(CarbonImmutable::parse($dueDay)->addDay()->toDateTimeString());
    expect($dates())->toBe([['2026-07-16'], ['2026-07-16']])
        ->and($invoices->fresh()->next_run_date->toDateString())->toBe('2026-08-16')
        ->and($journal->fresh()->next_run_date->toDateString())->toBe('2026-08-16');
})->with('local days');

it('sends a report email once when its next turn after a missed run is today, east of UTC', function () {
    Notification::fake();
    CarbonImmutable::setTestNow('2026-07-16 07:00:00');
    $company = Company::factory()->create(['timezone' => 'Asia/Tokyo']);
    $owner = actAsCompanyOwner($company);
    $report = MemorizedReport::create(['company_id' => $company->id, 'user_id' => $owner->id, 'name' => 'P&L', 'report_key' => 'reports.income-statement', 'settings' => ['preset' => 'last_month']]);
    $schedule = ReportEmailSchedule::create([
        'company_id' => $company->id, 'user_id' => $owner->id, 'memorized_report_id' => $report->id,
        'recipients' => ['owner@example.test'], 'subject' => 'Report', 'frequency' => 'weekly',
        'start_date' => '2026-07-09', 'next_run_date' => '2026-07-09', 'end_type' => 'never', 'is_active' => true,
    ]);

    $this->artisan('reports:send-scheduled', ['company' => $company->id, '--sync' => true])->assertSuccessful();

    expect($schedule->fresh()->next_run_date->toDateString())->toBe('2026-07-23');
});
