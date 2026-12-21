<?php

use App\Actions\Accounting\SaveRecurringJournalEntry;
use App\Actions\Recurring\SaveRecurringDocument;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRestoreStatus;
use App\Enums\PredefinedRole;
use App\Enums\ScheduledWork;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyRestore;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\MemorizedReport;
use App\Models\RecurringDocument;
use App\Models\RecurringJournalEntry;
use App\Models\ReportEmailSchedule;
use App\Models\User;
use App\Notifications\Reports\ReportEmailNotification;
use App\Notifications\Sales\InvoiceReminderNotification;
use App\Services\Backup\Verification\BackupVerifier;
use App\Services\Posting\InvoicePoster;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Backup\BackupRoundTrip;

/*
 * A copy restored next to its original must not run what the original runs:
 * customers would be invoiced and reminded twice. On an installation without
 * the original (a move to a new server) the schedules go on as they were.
 */

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    Notification::fake();
    CarbonImmutable::setTestNow('2026-06-15 15:00:00');

    $this->company = Company::factory()->create(['name' => 'Busy Books', 'timezone' => 'UTC', 'created_at' => '2024-02-03 04:05:06']);
    $this->owner = actAsCompanyOwner($this->company);
    $this->everything = array_column(ScheduledWork::cases(), 'value');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    CarbonImmutable::setTestNow();
});

/** Give an organization one of everything that runs on its own, due today. */
function scheduleEverythingIn(Company $company, User $owner): void
{
    app()->instance('current_company', $company);
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true, 'email' => 'buyer@acme.test', 'reminder_emails_enabled' => true]);
    $schedule = ['name' => 'Retainer', 'memo' => null, 'frequency' => 'monthly', 'start_date' => '2026-06-15', 'day_of_month' => 15, 'end_type' => 'never'];

    app(SaveRecurringDocument::class)->handle([...$schedule, 'document_type' => 'invoice', 'contact_id' => $customer->id, 'terms_id' => null, 'lines' => [[
        'item_id' => null, 'account_id' => $income->id, 'description' => 'Service', 'quantity' => '1', 'unit_price_cents' => 10_000, 'tax_code_id' => null,
    ]]]);
    app(SaveRecurringJournalEntry::class)->handle([...$schedule, 'lines' => [
        ['account_id' => $bank->id, 'debit_cents' => 5_000, 'credit_cents' => 0],
        ['account_id' => $income->id, 'debit_cents' => 0, 'credit_cents' => 5_000],
    ]]);

    $overdue = Invoice::create(['contact_id' => $customer->id, 'invoice_no' => 'INV-LATE', 'invoice_date' => '2026-04-01', 'due_date' => '2026-05-01']);
    $overdue->lines()->create([
        'account_id' => $income->id, 'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 1_000,
        'line_subtotal_cents' => 1_000, 'line_tax_cents' => 0, 'line_total_cents' => 1_000, 'line_order' => 0,
    ]);
    app(InvoicePoster::class)->post($overdue);

    ReportEmailSchedule::create([
        'company_id' => $company->id, 'user_id' => $owner->id,
        'memorized_report_id' => MemorizedReport::create(['company_id' => $company->id, 'user_id' => $owner->id, 'report_key' => 'reports.income-statement', 'name' => 'Monthly P&L', 'settings' => ['preset' => 'last_month']])->id,
        'recipients' => ['boss@example.com'], 'frequency' => 'monthly', 'start_date' => '2026-06-15', 'day_of_month' => 15,
        'end_type' => 'never', 'next_run_date' => '2026-06-15', 'is_active' => true,
    ]);

    app()->forgetInstance('current_company');
}

/**
 * Run the daily schedules for one organization and say what came of them.
 *
 * @return array{invoices: int, entries: int, reminders: int, reports: int}
 */
function runDailyScheduleOf(Company $company): array
{
    $drafts = fn (): array => [
        'invoices' => Invoice::query()->withoutGlobalScopes()->where('company_id', $company->id)->whereNotNull('recurring_document_id')->count(),
        'entries' => JournalEntry::query()->withoutGlobalScopes()->where('company_id', $company->id)->whereNotNull('recurring_journal_entry_id')->count(),
    ];
    $before = $drafts();

    foreach (['recurring:generate', 'reminders:send', 'reports:send-scheduled'] as $command) {
        test()->artisan($command, ['company' => $company->slug, '--sync' => true])->assertSuccessful();
    }

    $sent = fn (string $notification): int => collect(Notification::sentNotifications())->flatten(3)
        ->filter(fn (array $sent): bool => $sent['notification'] instanceof $notification && $sent['notification']->company->is($company))->count();

    return [
        'invoices' => $drafts()['invoices'] - $before['invoices'],
        'entries' => $drafts()['entries'] - $before['entries'],
        'reminders' => $sent(InvoiceReminderNotification::class),
        'reports' => $sent(ReportEmailNotification::class),
    ];
}

function scheduledCopy(string $zip, User $owner): Company
{
    return Company::query()->findOrFail(BackupRoundTrip::restore($zip, $owner)->companyId);
}

/** The original and its people gone, as on another server. */
function leaveOriginalBehind(Company $company): void
{
    $company->delete();
    DB::table('companies')->where('id', $company->id)->update(['created_at' => '2001-01-01 00:00:00']);
}

it('starts a copy with everything that runs on its own paused while the original is here', function () {
    scheduleEverythingIn($this->company, $this->owner);

    $zip = BackupRoundTrip::bundle($this->company);
    $trace = BackupRoundTrip::restore($zip, $this->owner);
    $copy = Company::query()->findOrFail($trace->companyId);
    $report = app(BackupVerifier::class)->verifyRestored($zip, $trace);
    $restore = CompanyRestore::query()->latest('id')->firstOrFail();

    expect(runDailyScheduleOf($copy))->toBe(['invoices' => 0, 'entries' => 0, 'reminders' => 0, 'reports' => 0])
        ->and(array_column($copy->pausedScheduledWork(), 'value'))->toBe($this->everything)
        ->and(array_column($restore->pausedScheduledWork(), 'value'))->toBe($this->everything)
        ->and($restore->liveScheduledWork())->toBe([])
        // As the backup has them, so nothing is lost when they are turned on.
        ->and(RecurringDocument::query()->withoutGlobalScopes()->where('company_id', $copy->id)->sole()->is_active)->toBeTrue()
        ->and(RecurringJournalEntry::query()->withoutGlobalScopes()->where('company_id', $copy->id)->sole()->is_active)->toBeTrue()
        ->and($report->passed())->toBeTrue('Restore differs:'.BackupRoundTrip::failures($report))
        // The original runs on.
        ->and($this->company->fresh()->pausedScheduledWork())->toBe([])
        ->and(runDailyScheduleOf($this->company))->toBe(['invoices' => 1, 'entries' => 1, 'reminders' => 1, 'reports' => 1]);
});

it('leaves the schedules as they were where the original is not here, and says they are live', function () {
    scheduleEverythingIn($this->company, $this->owner);
    $zip = BackupRoundTrip::bundle($this->company);
    leaveOriginalBehind($this->company);

    $copy = scheduledCopy($zip, $this->owner);
    $restore = CompanyRestore::query()->latest('id')->firstOrFail();

    expect($copy->pausedScheduledWork())->toBe([])
        ->and($restore->pausedScheduledWork())->toBe([])
        ->and(array_column($restore->liveScheduledWork(), 'value'))->toBe($this->everything)
        ->and(runDailyScheduleOf($copy))->toBe(['invoices' => 1, 'entries' => 1, 'reminders' => 1, 'reports' => 1]);

    // A second copy next to the first would run everything twice again.
    expect(array_column(scheduledCopy($zip, $this->owner)->pausedScheduledWork(), 'value'))->toBe($this->everything);
});

it('pauses only what would run', function () {
    app()->instance('current_company', $this->company);
    Contact::create(['display_name' => 'Acme', 'is_customer' => true, 'email' => 'buyer@acme.test', 'reminder_emails_enabled' => true]);

    expect(scheduledCopy(BackupRoundTrip::bundle($this->company), $this->owner)->pausedScheduledWork())->toBe([ScheduledWork::PaymentReminders]);

    Contact::query()->withoutGlobalScopes()->update(['reminder_emails_enabled' => false]);
    $quiet = scheduledCopy(BackupRoundTrip::bundle($this->company), $this->owner);

    expect($quiet->pausedScheduledWork())->toBe([])
        ->and(CompanyRestore::query()->latest('id')->firstOrFail()->hasNotes())->toBeFalse();
});

it('tells nobody through a restore that an organization they are not in is here', function () {
    scheduleEverythingIn($this->company, $this->owner);
    $genuine = BackupRoundTrip::bundle($this->company);

    // A bundle written by hand, naming an organization by id, name and date.
    $written = fn (Closure $origin): string => BackupRoundTrip::rewrite($genuine, function (string $dir) use ($origin): void {
        $manifest = json_decode((string) file_get_contents($dir.'/manifest.json'), true);
        $manifest['origin'] = $origin($manifest['origin']);
        file_put_contents($dir.'/manifest.json', json_encode($manifest));
    }, rehash: true);

    foreach ([fn () => null, fn () => str_repeat('0', 64), fn () => ['x'], fn () => ''] as $origin) {
        $copy = scheduledCopy($written($origin), User::factory()->create());
        $restore = CompanyRestore::query()->latest('id')->firstOrFail();

        expect($copy->pausedScheduledWork())->toBe([])
            ->and($restore->step_results['_schedules']['already_here'])->toBeFalse()
            ->and(array_column($restore->liveScheduledWork(), 'value'))->toBe($this->everything);
    }

    // The seal of one organization is no good for another.
    $other = Company::factory()->create(['created_at' => '2024-02-03 04:05:06']);
    $forged = $written(fn (): string => json_decode((string) file_get_contents('zip://'.BackupRoundTrip::bundle($other, $this->owner).'#manifest.json'), true)['origin']);

    expect(scheduledCopy($forged, User::factory()->create())->pausedScheduledWork())->toBe([])
        // Whoever holds a real backup made here already has the organization's whole books.
        ->and(array_column(scheduledCopy($genuine, User::factory()->create())->pausedScheduledWork(), 'value'))->toBe($this->everything);
});

it('recognizes its own organization in a backup from before backups were sealed', function () {
    scheduleEverythingIn($this->company, $this->owner);
    $old = BackupRoundTrip::asVersion(BackupRoundTrip::bundle($this->company), '1.5.0', function (string $dir): void {
        $manifest = json_decode((string) file_get_contents($dir.'/manifest.json'), true);
        unset($manifest['origin']);
        file_put_contents($dir.'/manifest.json', json_encode($manifest));
    });
    $this->company->update(['name' => 'Renamed Since']);

    expect(array_column(scheduledCopy($old, $this->owner)->pausedScheduledWork(), 'value'))->toBe($this->everything);
});

it('turns each one on from its own page, for whoever may change it', function (ScheduledWork $work, string $page, PredefinedRole $onlyLooks) {
    scheduleEverythingIn($this->company, $this->owner);
    $copy = scheduledCopy(BackupRoundTrip::bundle($this->company), $this->owner);
    app()->instance('current_company', $copy);

    Livewire::actingAs(predefinedRoleMember($copy, $onlyLooks))->test($page, ['company' => $copy])
        ->assertSeeHtml('data-test="paused-scheduled-work"')
        ->assertDontSeeHtml('data-test="turn-on-scheduled-work"')
        ->call('turnOnScheduledWork')
        ->assertForbidden();

    expect($copy->fresh()->pausesScheduledWork($work))->toBeTrue();

    Livewire::actingAs($this->owner)->test($page, ['company' => $copy->fresh()])
        ->assertSeeHtml('data-test="turn-on-scheduled-work"')
        ->call('turnOnScheduledWork')
        ->assertDontSeeHtml('data-test="paused-scheduled-work"');

    app()->forgetInstance('current_company');
    $ran = runDailyScheduleOf($copy->fresh());

    expect($copy->fresh()->pausedScheduledWork())->toHaveCount(3)
        ->not->toContain($work)
        ->and(array_keys(array_filter($ran)))->toBe([match ($work) {
            ScheduledWork::RecurringDocuments => 'invoices',
            ScheduledWork::RecurringJournalEntries => 'entries',
            ScheduledWork::PaymentReminders => 'reminders',
            ScheduledWork::ReportEmails => 'reports',
        }]);
})->with([
    [ScheduledWork::RecurringDocuments, 'pages::recurring.index', PredefinedRole::ViewOnly],
    [ScheduledWork::RecurringJournalEntries, 'pages::recurring-journal.index', PredefinedRole::ViewOnly],
    [ScheduledWork::PaymentReminders, 'pages::reminders.index', PredefinedRole::ViewOnly],
    [ScheduledWork::ReportEmails, 'pages::reports.memorized', PredefinedRole::ViewOnly],
]);

it('says on the organization\'s own pages what is paused', function () {
    scheduleEverythingIn($this->company, $this->owner);
    $copy = scheduledCopy(BackupRoundTrip::bundle($this->company), $this->owner);
    $this->actingAs($this->owner);

    $this->get(route('dashboard', ['company' => $copy->slug]))->assertOk()
        ->assertSee('data-test="paused-scheduled-work"', false)
        ->assertSee(route('recurring.index', ['company' => $copy->slug]))
        ->assertSee(route('reports.memorized', ['company' => $copy->slug]));

    foreach (['recurring' => RecurringDocument::class, 'recurring-journal' => RecurringJournalEntry::class] as $prefix => $model) {
        $schedule = $model::query()->withoutGlobalScopes()->where('company_id', $copy->id)->sole();
        $this->get(route("{$prefix}.show", ['company' => $copy->slug, 'recurring' => $schedule->id]))->assertOk()
            ->assertSee('data-test="paused-scheduled-work"', false);
    }

    $this->get(route('dashboard', ['company' => $this->company->slug]))->assertOk()
        ->assertDontSee('data-test="paused-scheduled-work"', false);
});

it('stops on the restore page when there is something to know, and goes on to the dashboard otherwise', function () {
    Queue::fake();
    $page = Livewire::actingAs($this->owner)->test('pages::companies.restore')
        ->set('upload', UploadedFile::fake()->createWithContent('backup.zip', (string) file_get_contents(BackupRoundTrip::bundle($this->company))))
        ->call('inspect')
        ->call('confirm')
        ->assertSet('mode', 'status');

    $company = Company::factory()->create(['name' => 'The Copy']);
    actAsCompanyOwner($company, $this->owner);
    $restoredWith = function (array $schedules, array $corrections = []) use ($page, $company) {
        CompanyRestore::query()->sole()->update([
            'status' => CompanyRestoreStatus::Completed,
            'company_id' => $company->id,
            'step_results' => ['_schedules' => $schedules, '_corrections' => $corrections],
        ]);

        return $page->call('maybeRedirect');
    };

    $restoredWith(['already_here' => true, 'paused' => ['recurring_documents', 'payment_reminders'], 'live' => []])
        ->assertNoRedirect()
        ->assertSeeHtml('data-test="restore-schedules-paused"')
        ->assertDontSeeHtml('data-test="restore-schedules-live"')
        ->assertSeeHtml(route('recurring.index', ['company' => $company->slug]))
        ->assertSeeHtml(route('reminders.index', ['company' => $company->slug]))
        ->assertSeeHtml(route('dashboard', ['company' => $company->slug]));

    $restoredWith(['already_here' => false, 'paused' => [], 'live' => ['report_emails']])
        ->assertNoRedirect()
        ->assertSeeHtml('data-test="restore-schedules-live"')
        ->assertDontSeeHtml('data-test="restore-schedules-paused"');

    $restoredWith(['already_here' => false, 'paused' => [], 'live' => []], [['command' => 'deletions:purge-soft-deleted', 'ok' => false]])
        ->assertNoRedirect()
        ->assertSeeHtml('data-test="restore-corrections-failed"');

    $restoredWith(['already_here' => true, 'paused' => [], 'live' => []], [['command' => 'deletions:purge-soft-deleted', 'ok' => true]])
        ->assertRedirect(route('dashboard', ['company' => $company->slug]));
});

it('says the same at the command line', function () {
    scheduleEverythingIn($this->company, $this->owner);
    $zip = BackupRoundTrip::bundle($this->company);

    $report = app(BackupVerifier::class)->verify($zip);
    expect($report->passed())->toBeTrue('Verification failed:'.BackupRoundTrip::failures($report));

    $this->artisan('backup:import', ['file' => $zip, '--owner' => $this->owner->id, '--verify' => true])
        ->expectsOutputToContain('verified.')
        ->expectsOutputToContain('Paused in the copy: Recurring invoices and bills, Recurring journal entries, Payment reminders, Scheduled report emails.')
        ->assertSuccessful();

    leaveOriginalBehind($this->company);
    Company::query()->whereHas('members', fn ($q) => $q->whereKey($this->owner->id))->where('name', 'Busy Books')->get()->each(fn (Company $copy) => leaveOriginalBehind($copy));

    $this->artisan('backup:import', ['file' => $zip, '--owner' => $this->owner->id, '--sync' => true])
        ->expectsOutputToContain('Live from now on: Recurring invoices and bills')
        ->assertSuccessful();
});
