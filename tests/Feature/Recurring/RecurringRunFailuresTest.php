<?php

use App\Actions\Accounting\SaveRecurringJournalEntry;
use App\Actions\Recurring\SaveRecurringDocument;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\InvoiceStatus;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Jobs\GenerateRecurringDocumentsForCompany;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\RecurringDocument;
use App\Models\RecurringJournalEntry;
use App\Models\StockMovement;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\User;
use App\Notifications\Companies\RecurringScheduleProblemNotification;
use App\Notifications\Sales\InvoiceSharedNotification;
use App\Services\Posting\InvoicePaymentLineSync;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    CarbonImmutable::setTestNow('2026-07-16 12:00:00');

    $this->company = Company::factory()->create(['timezone' => 'UTC']);
    $this->owner = User::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $this->company);

    $this->customer = Contact::create(['display_name' => 'Acme', 'email' => 'ap@acme.test', 'is_customer' => true, 'invoice_emails_enabled' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();

    $this->invoiceSchedule = fn (array $line = [], array $data = []): RecurringDocument => app(SaveRecurringDocument::class)->handle([
        'document_type' => 'invoice', 'contact_id' => $this->customer->id, 'terms_id' => null, 'memo' => null,
        'name' => 'Retainer', 'frequency' => 'monthly', 'start_date' => '2026-07-16', 'day_of_month' => 16,
        'end_type' => 'never', 'automation_mode' => 'post',
        'lines' => [[
            'item_id' => null, 'account_id' => $this->income->id, 'description' => 'Service',
            'quantity' => '1', 'unit_price_cents' => 5000, 'tax_code_id' => null, ...$line,
        ]],
        ...$data,
    ]);

    $this->journalSchedule = fn (array $data = []): RecurringJournalEntry => app(SaveRecurringJournalEntry::class)->handle([
        'name' => 'Rent accrual', 'memo' => 'Rent', 'frequency' => 'monthly', 'start_date' => '2026-07-16', 'day_of_month' => 16,
        'end_type' => 'never',
        'lines' => [
            ['account_id' => $this->expense->id, 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 5000],
        ],
        ...$data,
    ]);

    // A tracked item with none on hand.
    $this->widget = Item::factory()->tracked()->create([
        'name' => 'Widget',
        'inventory_asset_account_id' => Account::query()->where('subtype', AccountSubtype::Inventory->value)->value('id'),
        'cogs_account_id' => Account::query()->where('subtype', AccountSubtype::CostOfGoodsSold->value)->value('id'),
    ]);

    // As the scheduler runs it: no organization bound.
    $this->runOn = function (string $date): void {
        CarbonImmutable::setTestNow($date.' 12:00:00');
        app()->forgetInstance('current_company');
        $this->artisan('recurring:generate', ['company' => $this->company->id, '--sync' => true])->assertSuccessful();
        app()->instance('current_company', $this->company);
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
    CarbonImmutable::setTestNow();
});

it('leaves an out-of-stock invoice as a draft and goes on to the other schedules', function () {
    $blocked = ($this->invoiceSchedule)(['item_id' => $this->widget->id], ['name' => 'Widgets monthly', 'automation_mode' => 'post_and_email']);
    $healthy = ($this->invoiceSchedule)();
    $journal = ($this->journalSchedule)();

    ($this->runOn)('2026-07-16');

    $draft = Invoice::query()->where('recurring_document_id', $blocked->id)->sole();
    expect($draft->status)->toBe(InvoiceStatus::Draft)
        ->and($draft->journal_entry_id)->toBeNull()
        ->and($draft->posted_at)->toBeNull()
        ->and((int) $draft->total_cents)->toBe(5000)
        ->and(StockMovement::query()->count())->toBe(0)
        ->and(Invoice::query()->where('recurring_document_id', $healthy->id)->sole()->status)->toBe(InvoiceStatus::Posted)
        ->and(JournalEntry::query()->where('recurring_journal_entry_id', $journal->id)->count())->toBe(1)
        // The healthy invoice's entry and the journal draft, and nothing of the refused posting.
        ->and(JournalEntry::query()->count())->toBe(2);

    $blocked->refresh();
    expect($blocked->is_active)->toBeTrue()
        ->and($blocked->next_run_date->toDateString())->toBe('2026-08-16')
        ->and($blocked->occurrences_generated)->toBe(1)
        ->and($blocked->post_problem)->toContain('Insufficient stock for Widget');

    Notification::assertNotSentTo($this->customer, InvoiceSharedNotification::class);
    Notification::assertSentOnDemandTimes(InvoiceSharedNotification::class, 0);
});

it('leaves an invoice dated in a filed tax period as a draft and goes on', function () {
    $gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    TaxReturn::create([
        'tax_agency_id' => $gst->agency_id, 'tax_return_no' => 'TAX-1', 'filed_at' => now(),
        'period_start' => '2026-07-01', 'period_end' => '2026-07-31', 'status' => TaxReturnStatus::Filed,
    ]);
    $blocked = ($this->invoiceSchedule)(['tax_code_id' => $gst->id]);
    $healthy = ($this->invoiceSchedule)();

    ($this->runOn)('2026-07-16');

    expect(Invoice::query()->where('recurring_document_id', $blocked->id)->sole()->status)->toBe(InvoiceStatus::Draft)
        ->and(Invoice::query()->where('recurring_document_id', $healthy->id)->sole()->status)->toBe(InvoiceStatus::Posted)
        ->and($blocked->fresh()->post_problem)->toContain('has been filed');
});

it('keeps no trace of a posting that was refused halfway, and does not email the invoice', function () {
    // The last step of posting, after the entry is posted and the invoice stamped.
    $this->mock(InvoicePaymentLineSync::class, fn ($mock) => $mock->shouldReceive('sync')->andThrow(new PostingValidationException('The payment could not be recorded.')));
    $schedule = ($this->invoiceSchedule)([], ['automation_mode' => 'post_and_email']);

    ($this->runOn)('2026-07-16');

    expect(Invoice::query()->where('recurring_document_id', $schedule->id)->sole()->status)->toBe(InvoiceStatus::Draft)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and($this->income->fresh()->recomputeBalance())->toBe(0);
    Notification::assertSentOnDemandTimes(InvoiceSharedNotification::class, 0);
});

it('tells the owner once, and again only after the draft was dealt with', function () {
    $schedule = ($this->invoiceSchedule)(['item_id' => $this->widget->id], ['name' => 'Widgets weekly', 'frequency' => 'weekly', 'day_of_month' => null]);

    ($this->runOn)('2026-07-16');
    Notification::assertSentToTimes($this->owner, RecurringScheduleProblemNotification::class, 1);

    // The same problem, week after week, with the drafts left where they are.
    ($this->runOn)('2026-07-17');
    ($this->runOn)('2026-07-23');
    ($this->runOn)('2026-07-30');
    expect(Invoice::query()->where('recurring_document_id', $schedule->id)->count())->toBe(3);
    Notification::assertSentToTimes($this->owner, RecurringScheduleProblemNotification::class, 1);

    // The owner clears them away; the next refusal is news.
    Invoice::query()->where('recurring_document_id', $schedule->id)->get()->each->delete();
    ($this->runOn)('2026-08-06');
    Notification::assertSentToTimes($this->owner, RecurringScheduleProblemNotification::class, 2);
});

it('writes to the owners who can still sign in, and to nobody else', function () {
    $disabled = User::factory()->create();
    $disabled->forceFill(['disabled_at' => now()])->save();
    $this->company->members()->attach($disabled, ['role' => CompanyRole::Owner->value]);
    $bookkeeper = User::factory()->create();
    $this->company->members()->attach($bookkeeper, ['role' => CompanyRole::Accountant->value]);
    ($this->invoiceSchedule)(['item_id' => $this->widget->id], ['name' => 'Widgets monthly']);

    ($this->runOn)('2026-07-16');

    Notification::assertSentTo($this->owner, RecurringScheduleProblemNotification::class, function ($notification) {
        $mail = $notification->toMail($this->owner);
        $text = implode("\n", [$mail->subject, $mail->greeting, ...$mail->introLines]);

        return str_contains($text, 'Widgets monthly')
            && str_contains($text, 'Insufficient stock for Widget')
            && str_contains($mail->actionUrl, '/recurring/');
    });
    Notification::assertNotSentTo($disabled, RecurringScheduleProblemNotification::class);
    Notification::assertNotSentTo($bookkeeper, RecurringScheduleProblemNotification::class);
});

it('drops the problem once an invoice posts by itself again', function () {
    $schedule = ($this->invoiceSchedule)(['item_id' => $this->widget->id], ['frequency' => 'weekly', 'day_of_month' => null]);
    ($this->runOn)('2026-07-16');
    expect($schedule->fresh()->post_problem)->not->toBeNull();

    $this->widget->update(['track_inventory' => false]);
    ($this->runOn)('2026-07-23');

    expect($schedule->fresh()->post_problem)->toBeNull()
        ->and(Invoice::query()->where('recurring_document_id', $schedule->id)->latest('id')->first()->status)->toBe(InvoiceStatus::Posted);
});

it('shows the reason on the schedule and the list while the draft is waiting', function () {
    $schedule = ($this->invoiceSchedule)(['item_id' => $this->widget->id]);
    ($this->runOn)('2026-07-16');
    $this->actingAs($this->owner);

    Livewire::test('pages::recurring.show', ['company' => $this->company, 'recurring' => $schedule->fresh()])
        ->assertSee('Insufficient stock for Widget')
        ->assertSee('Needs attention');
    Livewire::test('pages::recurring.index', ['company' => $this->company])->assertSee('Needs attention');

    Invoice::query()->where('recurring_document_id', $schedule->id)->sole()->delete();

    Livewire::test('pages::recurring.show', ['company' => $this->company, 'recurring' => $schedule->fresh()])
        ->assertDontSee('Insufficient stock for Widget');
    Livewire::test('pages::recurring.index', ['company' => $this->company])->assertDontSee('Needs attention');
});

it('says why when Generate now leaves the invoice as a draft, without an email', function () {
    $schedule = ($this->invoiceSchedule)(['item_id' => $this->widget->id]);
    $this->actingAs($this->owner);

    Livewire::test('pages::recurring.show', ['company' => $this->company, 'recurring' => $schedule])
        ->call('generateNow')
        ->assertHasNoErrors()
        ->assertRedirect();

    expect(Invoice::query()->where('recurring_document_id', $schedule->id)->sole()->status)->toBe(InvoiceStatus::Draft)
        ->and($schedule->fresh()->post_problem)->toContain('Insufficient stock for Widget');
    Notification::assertNothingSent();
});

it('pauses a journal schedule whose draft cannot be built, tells the owner once, and goes on', function () {
    $blocked = ($this->journalSchedule)(['name' => 'Refused']);
    $healthy = ($this->journalSchedule)();
    // Refused once its draft is written, so there is something to undo.
    JournalEntry::updating(function (JournalEntry $entry) use ($blocked): void {
        if ((int) $entry->recurring_journal_entry_id === (int) $blocked->id) {
            throw new PostingValidationException('That entry is not allowed.');
        }
    });

    ($this->runOn)('2026-07-16');
    ($this->runOn)('2026-07-17');

    $blocked->refresh();
    expect($blocked->is_active)->toBeFalse()
        ->and($blocked->paused_reason)->toBe('That entry is not allowed.')
        // Still owed, so resuming drafts it.
        ->and($blocked->next_run_date->toDateString())->toBe('2026-07-16')
        ->and($blocked->occurrences_generated)->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(1)
        ->and(JournalEntry::query()->where('recurring_journal_entry_id', $healthy->id)->count())->toBe(1);

    Notification::assertSentToTimes($this->owner, RecurringScheduleProblemNotification::class, 1);
    Notification::assertSentTo($this->owner, RecurringScheduleProblemNotification::class, function ($notification) {
        $mail = $notification->toMail($this->owner);

        return str_contains(implode("\n", $mail->introLines), 'That entry is not allowed.')
            && str_contains($mail->actionUrl, '/recurring-journal/');
    });
});

it('reports an unexpected error, undoes that schedule only, and tries it again on the next run', function () {
    Exceptions::fake();
    $broken = ($this->invoiceSchedule)([], ['frequency' => 'weekly', 'day_of_month' => null, 'start_date' => '2026-07-09']);
    $healthy = ($this->invoiceSchedule)();
    $journal = ($this->journalSchedule)();

    // The second of the two weeks it has to catch up on goes wrong.
    $this->mock(InvoicePaymentLineSync::class, fn ($mock) => $mock->shouldReceive('sync')->andReturnUsing(function () use (&$calls) {
        if (++$calls === 2) {
            throw new LogicException('A bug.');
        }
    }));

    app()->forgetInstance('current_company');
    expect(fn () => GenerateRecurringDocumentsForCompany::dispatchSync($this->company->id))
        ->toThrow(RuntimeException::class);
    app()->instance('current_company', $this->company);

    Exceptions::assertReported(fn (LogicException $e): bool => $e->getMessage() === 'A bug.');

    $broken->refresh();
    expect(Invoice::query()->where('recurring_document_id', $broken->id)->count())->toBe(0)
        ->and($broken->next_run_date->toDateString())->toBe('2026-07-09')
        ->and($broken->occurrences_generated)->toBe(0)
        ->and($broken->is_active)->toBeTrue()
        ->and($broken->post_problem)->toBeNull()
        ->and(Invoice::query()->where('recurring_document_id', $healthy->id)->count())->toBe(1)
        ->and(JournalEntry::query()->where('recurring_journal_entry_id', $journal->id)->count())->toBe(1);

    GenerateRecurringDocumentsForCompany::dispatchSync($this->company->id);

    expect(Invoice::query()->where('recurring_document_id', $broken->id)->pluck('invoice_date')->map->toDateString()->all())->toBe(['2026-07-09', '2026-07-16'])
        ->and(Invoice::query()->where('recurring_document_id', $healthy->id)->count())->toBe(1);
});

it('fails the command after an unexpected error, once every organization has had its turn', function () {
    Exceptions::fake();
    ($this->invoiceSchedule)();
    $other = Company::factory()->create(['timezone' => 'UTC']);
    app()->instance('current_company', $other);
    $otherSchedule = app(SaveRecurringJournalEntry::class)->handle([
        'name' => 'Other', 'memo' => 'Other', 'frequency' => 'monthly', 'start_date' => '2026-07-16', 'day_of_month' => 16, 'end_type' => 'never',
        'lines' => [
            ['account_id' => Account::query()->where('subtype', AccountSubtype::Expense->value)->value('id'), 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => Account::query()->where('subtype', AccountSubtype::Bank->value)->value('id'), 'debit_cents' => 0, 'credit_cents' => 5000],
        ],
    ]);
    app()->forgetInstance('current_company');
    $this->mock(InvoicePaymentLineSync::class, fn ($mock) => $mock->shouldReceive('sync')->andThrow(new LogicException('A bug.')));

    $this->artisan('recurring:generate', ['--sync' => true])->assertFailed();

    Exceptions::assertReported(LogicException::class);
    expect(JournalEntry::withoutGlobalScopes()->where('recurring_journal_entry_id', $otherSchedule->id)->count())->toBe(1);
});

it('generates nothing for a deleted schedule', function () {
    $invoices = ($this->invoiceSchedule)();
    $journal = ($this->journalSchedule)();
    $invoices->delete();
    $journal->delete();

    ($this->runOn)('2026-07-16');

    expect(Invoice::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});
