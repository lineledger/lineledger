<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\RecurrenceDayAnchor;
use App\Models\Account;
use App\Models\Classification;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Fund;
use App\Models\JournalEntry;
use App\Models\Location;
use App\Models\RecurringJournalEntry;
use App\Models\User;
use App\Services\Recurring\RecurringJournalEntryGenerator;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-05-24 12:00:00');

    $this->user = User::factory()->create();
    $this->company = Company::factory()->create(['timezone' => 'UTC']);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->firstOrFail();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    CarbonImmutable::setTestNow();
});

it('creates a memorized journal entry through the form', function () {
    Livewire::test('pages::recurring-journal.form', ['company' => $this->company])
        ->set('name', 'Monthly depreciation')
        ->set('frequency', 'monthly')
        ->set('start_date', '2026-05-24')
        ->set('day_of_month', 24)
        ->set('lines.0.account_id', $this->expense->id)
        ->set('lines.0.debit', '50.00')
        ->set('lines.1.account_id', $this->bank->id)
        ->set('lines.1.credit', '50.00')
        ->call('save')
        ->assertHasNoErrors();

    $schedule = RecurringJournalEntry::query()->firstOrFail();
    expect($schedule->lines)->toHaveCount(2)
        ->and($schedule->next_run_date->toDateString())->toBe('2026-05-24');
});

it('rejects an unbalanced template', function () {
    Livewire::test('pages::recurring-journal.form', ['company' => $this->company])
        ->set('frequency', 'monthly')
        ->set('start_date', '2026-05-24')
        ->set('lines.0.account_id', $this->expense->id)
        ->set('lines.0.debit', '50.00')
        ->set('lines.1.account_id', $this->bank->id)
        ->set('lines.1.credit', '40.00')
        ->call('save')
        ->assertHasErrors('lines');

    expect(RecurringJournalEntry::query()->count())->toBe(0);
});

it('generates a draft on demand and pauses/resumes', function () {
    $schedule = RecurringJournalEntry::create([
        'name' => 'Rent accrual',
        'frequency' => 'monthly',
        'start_date' => '2026-05-24',
        'day_of_month' => 24,
        'end_type' => 'never',
        'next_run_date' => '2026-05-24',
        'is_active' => true,
        'occurrences_generated' => 0,
    ]);
    $schedule->lines()->create(['company_id' => $this->company->id, 'account_id' => $this->expense->id, 'debit_cents' => 5000, 'credit_cents' => 0, 'line_order' => 0]);
    $schedule->lines()->create(['company_id' => $this->company->id, 'account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 5000, 'line_order' => 1]);

    Livewire::test('pages::recurring-journal.show', ['company' => $this->company, 'recurring' => $schedule])
        ->call('generateNow');

    expect(JournalEntry::query()->where('recurring_journal_entry_id', $schedule->id)->count())->toBe(1);

    Livewire::test('pages::recurring-journal.show', ['company' => $this->company, 'recurring' => $schedule])
        ->call('pauseSchedule');
    expect($schedule->fresh()->is_active)->toBeFalse();

    Livewire::test('pages::recurring-journal.show', ['company' => $this->company, 'recurring' => $schedule->fresh()])
        ->call('resumeSchedule');
    expect($schedule->fresh()->is_active)->toBeTrue();
});

it('memorizes from an existing journal entry via the from query param', function () {
    $entry = JournalEntry::create(['entry_no' => 'JE-000050', 'entry_date' => '2026-05-24', 'memo' => 'Source entry']);
    $entry->lines()->create(['account_id' => $this->expense->id, 'debit_cents' => 7500, 'credit_cents' => 0, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 7500, 'line_order' => 1]);

    $component = Livewire::withQueryParams(['from' => $entry->id])
        ->test('pages::recurring-journal.form', ['company' => $this->company]);

    $lines = $component->get('lines');
    expect($component->get('memo'))->toBe('Source entry')
        ->and($lines)->toHaveCount(2)
        ->and((int) $lines[0]['account_id'])->toBe($this->expense->id)
        ->and($lines[0]['debit'])->toBe('75.00');
});

it('shows a manually paused memorized entry as Paused, not Ended', function () {
    // Regression guard: same "Ended" badge bug as recurring documents — a paused
    // memorized entry is still resumable and must not read as finished.
    $schedule = RecurringJournalEntry::create([
        'name' => 'Rent accrual',
        'frequency' => 'monthly',
        'start_date' => '2026-05-24',
        'day_of_month' => 24,
        'end_type' => 'never',
        'next_run_date' => '2026-05-24',
        'is_active' => true,
        'occurrences_generated' => 0,
    ]);
    $schedule->lines()->create(['company_id' => $this->company->id, 'account_id' => $this->expense->id, 'debit_cents' => 5000, 'credit_cents' => 0, 'line_order' => 0]);
    $schedule->lines()->create(['company_id' => $this->company->id, 'account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 5000, 'line_order' => 1]);

    Livewire::test('pages::recurring-journal.show', ['company' => $this->company, 'recurring' => $schedule])
        ->call('pauseSchedule');

    $schedule->refresh();
    expect($schedule->is_active)->toBeFalse()
        ->and($schedule->hasEnded())->toBeFalse();

    Livewire::test('pages::recurring-journal.show', ['company' => $this->company, 'recurring' => $schedule])
        ->assertOk()
        ->assertSee('Paused')
        ->assertDontSee('Ended')
        ->assertSee('Resume');

    // A memorized entry that has genuinely run out still reads "Ended".
    $schedule->update(['next_run_date' => null]);
    Livewire::test('pages::recurring-journal.show', ['company' => $this->company, 'recurring' => $schedule->fresh()])
        ->assertOk()
        ->assertSee('Ended');
});

it('schedules on the last business day of each quarter', function () {
    Livewire::test('pages::recurring-journal.form', ['company' => $this->company])
        ->set('name', 'Quarterly rental income')
        ->set('frequency', 'quarterly')
        ->set('start_date', '2026-10-31')
        ->set('day_anchor', 'last_business_day')
        ->assertDontSeeHtml('data-test="recurring-day-of-month"')
        ->set('lines.0.account_id', $this->expense->id)
        ->set('lines.0.debit', '1.05')
        ->set('lines.1.account_id', $this->bank->id)
        ->set('lines.1.credit', '1.05')
        ->call('save')
        ->assertHasNoErrors();

    $schedule = RecurringJournalEntry::query()->firstOrFail();
    expect($schedule->day_anchor)->toBe(RecurrenceDayAnchor::LastBusinessDay)
        ->and($schedule->day_of_month)->toBeNull()
        // Oct 31 2026 is a Saturday, so the first run is Friday Oct 30.
        ->and($schedule->next_run_date->toDateString())->toBe('2026-10-30');

    Livewire::test('pages::recurring-journal.form', ['company' => $this->company, 'recurring' => $schedule])
        ->assertSet('day_anchor', 'last_business_day')
        ->assertSeeHtml('data-test="recurring-day-anchor"');

    Livewire::test('pages::recurring-journal.show', ['company' => $this->company, 'recurring' => $schedule])
        ->assertSeeInOrder(['Quarterly', '· last business day', 'Next run', '2026-10-30']);
});

it('keeps the fund, class, location and contact of a memorized entry, through an edit and into its drafts', function () {
    $this->company->forceFill([
        'organization_type' => 'charity', 'contribution_method' => 'restricted_fund', 'charity_registration_number' => '123456789RR0001',
        'features_funds' => true, 'features_classes' => true, 'features_locations' => true,
    ])->save();
    $building = Fund::create(['name' => 'Building Fund', 'fund_type' => 'restricted', 'is_active' => true]);
    $youth = Fund::create(['name' => 'Youth Fund', 'fund_type' => 'restricted', 'is_active' => true]);
    $dimensions = [
        'contact_id' => Contact::create(['display_name' => 'Insurer', 'is_vendor' => true])->id,
        'class_id' => Classification::create(['name' => 'Programs', 'is_active' => true])->id,
        'location_id' => Location::create(['name' => 'Hall', 'is_active' => true])->id,
    ];
    $of = fn ($lines): array => $lines->map(fn ($line): array => $line->only(['contact_id', 'class_id', 'location_id', 'fund_id']))->all();

    $entry = JournalEntry::create(['entry_no' => 'JE-F-1', 'entry_date' => '2026-05-24', 'memo' => 'Building insurance']);
    $entry->lines()->create(['account_id' => $this->expense->id, 'debit_cents' => 12_000, 'credit_cents' => 0, 'line_order' => 0, ...$dimensions, 'fund_id' => $building->id]);
    $entry->lines()->create(['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 12_000, 'line_order' => 1, ...$dimensions, 'fund_id' => $building->id]);

    Livewire::withQueryParams(['from' => $entry->id])
        ->test('pages::recurring-journal.form', ['company' => $this->company->fresh()])
        ->assertSeeHtml('data-test="line-fund"')
        ->set('start_date', '2026-05-24')
        ->call('save')
        ->assertHasNoErrors();

    $schedule = RecurringJournalEntry::query()->firstOrFail();
    expect($of($schedule->lines))->toBe(array_fill(0, 2, [...$dimensions, 'fund_id' => $building->id]));

    // One line moves to another fund, the other to none ("—" sends an empty string).
    Livewire::test('pages::recurring-journal.form', ['company' => $this->company->fresh(), 'recurring' => $schedule])
        ->set('lines.0.fund_id', $youth->id)
        ->set('lines.1.fund_id', '')
        ->set('lines.1.class_id', '')
        ->call('save')
        ->assertHasNoErrors();

    $expected = [[...$dimensions, 'fund_id' => $youth->id], [...$dimensions, 'class_id' => null, 'fund_id' => null]];
    expect($of($schedule->fresh()->lines))->toBe($expected)
        ->and($of(app(RecurringJournalEntryGenerator::class)->generateOne($schedule->fresh())->lines))->toBe($expected);
});

it('refuses a fund, class or location that is not the organization\'s own', function (string $field) {
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    $theirs = match ($field) {
        'fund_id' => Fund::create(['name' => 'Theirs', 'fund_type' => 'restricted']),
        'class_id' => Classification::create(['name' => 'Theirs', 'is_active' => true]),
        'location_id' => Location::create(['name' => 'Theirs', 'is_active' => true]),
    };
    app()->instance('current_company', $this->company);

    Livewire::test('pages::recurring-journal.form', ['company' => $this->company])
        ->set('start_date', '2026-05-24')
        ->set('lines.0.account_id', $this->expense->id)
        ->set('lines.0.debit', '50.00')
        ->set("lines.0.{$field}", $theirs->id)
        ->set('lines.1.account_id', $this->bank->id)
        ->set('lines.1.credit', '50.00')
        ->call('save')
        ->assertHasErrors("lines.0.{$field}");

    expect(RecurringJournalEntry::query()->count())->toBe(0);
})->with(['fund_id', 'class_id', 'location_id']);

it('leaves the fund picker out when the organization does not track funds', function () {
    Livewire::test('pages::recurring-journal.form', ['company' => $this->company])
        ->assertDontSeeHtml('data-test="line-fund"');
});

it('tells a paused memorized entry from an ended one in the list', function () {
    $schedule = RecurringJournalEntry::create([
        'name' => 'Rent accrual', 'frequency' => 'monthly', 'start_date' => '2026-05-24', 'day_of_month' => 24,
        'end_type' => 'never', 'next_run_date' => '2026-05-24', 'is_active' => false, 'occurrences_generated' => 0,
    ]);

    Livewire::test('pages::recurring-journal.index', ['company' => $this->company])
        ->assertSee('Paused')
        ->assertDontSee('Ended');

    $schedule->update(['next_run_date' => null]);

    Livewire::test('pages::recurring-journal.index', ['company' => $this->company])
        ->assertSee('Ended')
        ->assertDontSee('Paused');
});
