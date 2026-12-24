<?php

use App\Actions\Recurring\SaveRecurringDocument;
use App\Enums\AccountSubtype;
use App\Enums\RecurrenceDayAnchor;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\RecurringDocument;
use App\Models\TaxCode;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['timezone' => 'UTC']);
    app()->instance('current_company', $this->company);

    $this->customer = Contact::create(['display_name' => 'Acme Corp', 'is_customer' => true]);
    $this->incomeAccount = Account::query()->where('subtype', AccountSubtype::Income->value)->firstOrFail();

    // Livewire methods check the signed-in member's permissions.
    $this->owner = actAsCompanyOwner($this->company);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function buildInvoiceSchedule(): RecurringDocument
{
    return app(SaveRecurringDocument::class)->handle([
        'document_type' => 'invoice',
        'contact_id' => test()->customer->id,
        'name' => 'Acme retainer',
        'frequency' => 'monthly',
        'start_date' => test()->company->currentDateTime()->toDateString(),
        'day_of_month' => 1,
        'end_type' => 'never',
        'lines' => [[
            'item_id' => null,
            'account_id' => test()->incomeAccount->id,
            'description' => 'Service',
            'quantity' => '1',
            'unit_price_cents' => 10000,
            'tax_code_id' => null,
        ]],
    ]);
}

it('renders the recurring index', function () {
    buildInvoiceSchedule();

    Livewire::test('pages::recurring.index', ['company' => $this->company])
        ->assertOk()
        ->assertSee('Acme retainer');
});

it('creates a recurring invoice schedule through the form', function () {
    Livewire::test('pages::recurring.form', ['company' => $this->company])
        ->set('document_type', 'invoice')
        ->set('name', 'New retainer')
        ->call('selectContact', $this->customer->id)
        ->set('frequency', 'monthly')
        ->set('lines.0.account_id', $this->incomeAccount->id)
        ->set('lines.0.quantity', '1')
        ->set('lines.0.unit_price', '150.00')
        ->call('save')
        ->assertHasNoErrors();

    $schedule = RecurringDocument::query()->where('name', 'New retainer')->firstOrFail();
    expect($schedule->document_type->value)->toBe('invoice')
        ->and($schedule->next_run_date)->not->toBeNull()
        ->and($schedule->lines)->toHaveCount(1)
        ->and($schedule->lines->first()->unit_price_cents)->toBe(15000);
});

it('generates a draft immediately from the show page', function () {
    $schedule = buildInvoiceSchedule();

    Livewire::test('pages::recurring.show', ['company' => $this->company, 'recurring' => $schedule])
        ->call('generateNow');

    expect(Invoice::query()->where('recurring_document_id', $schedule->id)->count())->toBe(1);
    expect($schedule->fresh()->occurrences_generated)->toBe(1);
});

it('pauses and resumes a schedule from the show page', function () {
    $schedule = buildInvoiceSchedule();

    Livewire::test('pages::recurring.show', ['company' => $this->company, 'recurring' => $schedule])
        ->call('pauseSchedule');
    expect($schedule->fresh()->is_active)->toBeFalse();

    Livewire::test('pages::recurring.show', ['company' => $this->company, 'recurring' => $schedule->fresh()])
        ->call('resumeSchedule');
    expect($schedule->fresh()->is_active)->toBeTrue();
});

it('shows a manually paused schedule as Paused, not Ended', function () {
    // Regression guard: Pause sets is_active=false but leaves paused_reason null
    // and next_run_date intact, so the schedule is still resumable — the badge
    // must read "Paused", not "Ended" (which requires it to have run its course).
    $schedule = buildInvoiceSchedule();

    Livewire::test('pages::recurring.show', ['company' => $this->company, 'recurring' => $schedule])
        ->call('pauseSchedule');

    $schedule->refresh();
    expect($schedule->is_active)->toBeFalse()
        ->and($schedule->next_run_date)->not->toBeNull()
        ->and($schedule->hasEnded())->toBeFalse();

    Livewire::test('pages::recurring.show', ['company' => $this->company, 'recurring' => $schedule])
        ->assertOk()
        ->assertSee('Paused')
        ->assertDontSee('Ended')
        ->assertSee('Resume');
});

it('shows a schedule that has run its course as Ended', function () {
    $schedule = buildInvoiceSchedule();
    $schedule->update(['is_active' => false, 'next_run_date' => null, 'paused_reason' => null]);

    Livewire::test('pages::recurring.show', ['company' => $this->company, 'recurring' => $schedule->fresh()])
        ->assertOk()
        ->assertSee('Ended')
        ->assertDontSee('Paused');
});

it('schedules a recurring invoice on the last day of the month', function () {
    Livewire::test('pages::recurring.form', ['company' => $this->company])
        ->set('document_type', 'invoice')
        ->set('name', 'Month-end retainer')
        ->call('selectContact', $this->customer->id)
        ->set('frequency', 'monthly')
        ->set('start_date', '2026-02-10')
        ->set('day_anchor', 'last_day')
        ->set('lines.0.account_id', $this->incomeAccount->id)
        ->set('lines.0.quantity', '1')
        ->set('lines.0.unit_price', '150.00')
        ->call('save')
        ->assertHasNoErrors();

    $schedule = RecurringDocument::query()->where('name', 'Month-end retainer')->firstOrFail();
    expect($schedule->day_anchor)->toBe(RecurrenceDayAnchor::LastDay)
        ->and($schedule->day_of_month)->toBeNull()
        ->and($schedule->next_run_date->toDateString())->toBe('2026-02-28');
});

it('says when a schedule cannot post its invoices because a tax code has no agency', function () {
    $levy = TaxCode::create(['code' => 'LEVY', 'name' => 'Local levy', 'rate_basis_points' => 300, 'agency_id' => null]);
    $schedule = buildInvoiceSchedule();
    $schedule->update(['automation_mode' => 'post']);
    $schedule->lines()->update(['tax_code_id' => $levy->id]);

    Livewire::test('pages::recurring.index', ['company' => $this->company])->assertSee('Needs attention');
    Livewire::test('pages::recurring.show', ['company' => $this->company, 'recurring' => $schedule->fresh()])
        ->assertSee('Tax code LEVY has no tax agency')
        ->call('generateNow')
        ->assertRedirect();

    expect(Invoice::query()->where('recurring_document_id', $schedule->id)->sole()->journal_entry_id)->toBeNull();

    // Nothing to say about a schedule that only drafts.
    $schedule->update(['automation_mode' => 'draft']);
    Livewire::test('pages::recurring.index', ['company' => $this->company])->assertDontSee('Needs attention');
    Livewire::test('pages::recurring.show', ['company' => $this->company, 'recurring' => $schedule->fresh()])->assertDontSee('has no tax agency');
});

it('tells a paused schedule from an ended one in the list', function () {
    $schedule = RecurringDocument::create([
        'document_type' => 'invoice', 'name' => 'Monthly retainer', 'contact_id' => $this->customer->id,
        'frequency' => 'monthly', 'start_date' => '2026-05-24', 'day_of_month' => 24, 'end_type' => 'never',
        'next_run_date' => '2026-05-24', 'is_active' => false, 'occurrences_generated' => 0,
    ]);

    Livewire::test('pages::recurring.index', ['company' => $this->company])
        ->assertSee('Paused')
        ->assertDontSee('Ended');

    $schedule->update(['next_run_date' => null]);

    Livewire::test('pages::recurring.index', ['company' => $this->company])
        ->assertSee('Ended')
        ->assertDontSee('Paused');
});
