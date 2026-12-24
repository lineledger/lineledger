<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\SaveAccount;
use App\Actions\Accounting\SaveRecurringJournalEntry;
use App\Actions\Recurring\SaveRecurringDocument;
use App\Actions\Webhooks\SaveWebhookEndpoint;
use App\Enums\AccountSubtype;
use App\Enums\BankStatementFormat;
use App\Enums\BankStatementImportStatus;
use App\Enums\CompanyRestoreStatus;
use App\Enums\CompanyRole;
use App\Enums\DataMigrationMode;
use App\Enums\DataMigrationStatus;
use App\Enums\WebhookEndpointStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Jobs\DeliverWebhook;
use App\Jobs\ReplayGeneralLedgerImport;
use App\Jobs\RestoreCompanyDataJob;
use App\Jobs\SendScheduledReportEmailsForCompany;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\BankStatementImport;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\CompanyRestore;
use App\Models\Contact;
use App\Models\DataMigrationRun;
use App\Models\MemorizedReport;
use App\Models\OpeningBalanceRow;
use App\Models\OpeningBalanceState;
use App\Models\RecurringDocument;
use App\Models\ReportEmailSchedule;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\Banking\Import\StatementImportProcessor;
use App\Services\OpeningBalances\OpeningBalanceJournalSynchronizer;
use App\Services\Posting\InvoicePoster;
use App\Services\Recurring\NextRunDateCalculator;
use App\Services\Recurring\RecurringDocumentGenerator;
use App\Services\Recurring\RecurringJournalEntryGenerator;
use App\Services\Security\AccessRevoker;
use App\Services\Webhooks\WebhookDeliveries;
use App\Support\Locales;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * A reason kept on a record (a paused schedule, a failed import) is read later
 * by people other than whoever set it off. One that quotes a name, a date or an
 * amount is written in the organization's document language. One made of fixed
 * words is kept in English and translated for each reader. Neither follows the
 * language of the person, or the server, that happened to run it.
 */

beforeEach(function () {
    Http::fake(['*' => Http::response(['rates' => []])]);

    $this->user = User::factory()->create(['email_verified_at' => now()]);
    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    Locales::apply('en');
});

it('writes why opening balances could not be applied in the organization’s language', function (string $organization, string $viewer, string $expected) {
    $this->company->update(['locale' => $organization, 'lock_date' => '2026-12-31']);
    $state = OpeningBalanceState::create(['company_id' => $this->company->id, 'as_of_date' => '2026-06-30']);
    OpeningBalanceRow::create([
        'opening_balance_state_id' => $state->id, 'company_id' => $this->company->id,
        'account_id' => $this->bank->id, 'debit_cents' => 100000, 'credit_cents' => 0,
    ]);
    Locales::apply($viewer);

    expect(app(OpeningBalanceJournalSynchronizer::class)->applyQuietly($state->refresh()))->toBeNull()
        ->and($state->refresh()->apply_error)->toBe($expected)
        ->and(app()->getLocale())->toBe($viewer);
})->with([
    'a French organization, an English reader' => ['fr', 'en', 'La date d’écriture 2026-06-30 est antérieure ou égale à la date de verrouillage de l’organisation, 2026-12-31; la comptabilisation est bloquée.'],
    'an English organization, a French reader' => ['en', 'fr', 'Entry date 2026-06-30 is on or before the organization’s lock date 2026-12-31; posting is blocked.'],
]);

it('keeps why a statement could not be read in a form every reader gets in their language', function () {
    Storage::fake('local');
    $this->user->update(['locale' => 'fr']);
    Locales::apply('fr');

    $import = BankStatementImport::create([
        'account_id' => $this->bank->id, 'source_format' => BankStatementFormat::Pdf->value,
        'original_filename' => 'statement.pdf', 'status' => BankStatementImportStatus::Uploaded->value,
    ]);
    $pdf = Pdf::loadHTML('<html><body><pre>Account summary. No itemised transaction rows here.</pre></body></html>')->output();
    $path = "attachments/{$this->company->id}/bank_statement_imports/{$import->id}/statement.pdf";
    Storage::disk('local')->put($path, $pdf);
    $import->update(['attachment_id' => Attachment::create([
        'attachable_type' => $import->getMorphClass(), 'attachable_id' => $import->id, 'disk' => 'local',
        'path' => $path, 'original_filename' => 'statement.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => strlen($pdf),
    ])->id]);

    app(StatementImportProcessor::class)->process($import->fresh());

    $stored = $import->refresh()->error_message;

    expect($import->status)->toBe(BankStatementImportStatus::Failed)
        ->and($stored)->toStartWith('We could not pick out transactions')
        ->and(Locales::name($stored))->not->toBe($stored);
});

it('keeps why a recurring schedule stopped in a form every reader gets in their language', function () {
    $today = $this->company->currentDateTime()->toDateString();
    $customer = Contact::factory()->create(['is_customer' => true]);
    $lines = [['account_id' => $this->expense->id, 'description' => 'Rent', 'quantity' => '1', 'unit_price_cents' => 5000, 'tax_code_id' => null]];

    $document = app(SaveRecurringDocument::class)->handle([
        'document_type' => 'invoice', 'contact_id' => $customer->id, 'name' => 'Rent', 'frequency' => 'monthly',
        'start_date' => $today, 'day_of_month' => 1, 'end_type' => 'never', 'lines' => $lines,
    ]);
    $journal = app(SaveRecurringJournalEntry::class)->handle([
        'name' => 'Accrual', 'memo' => 'Accrual', 'frequency' => 'monthly', 'start_date' => $today, 'day_of_month' => 1, 'end_type' => 'never',
        'lines' => [
            ['account_id' => $this->expense->id, 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 5000],
        ],
    ]);

    Account::query()->whereKey($this->expense->id)->delete();
    Locales::apply('fr');

    app(RecurringDocumentGenerator::class)->generateDue($document, CarbonImmutable::parse($today)->addMonths(2));
    app(RecurringJournalEntryGenerator::class)->generateDue($journal, CarbonImmutable::parse($today)->addMonths(2));

    foreach ([RecurringDocument::query()->findOrFail($document->id), $journal->fresh()] as $schedule) {
        expect($schedule->paused_reason)->toBe('A line account no longer exists.')
            ->and(Locales::name($schedule->paused_reason))->toBe('Le compte d’une ligne n’existe plus.');
    }
});

it('keeps why a schedule’s invoice could not be posted in a form every reader gets in their language', function () {
    $this->company->update(['locale' => 'fr']);
    $this->mock(InvoicePoster::class, fn ($mock) => $mock->shouldReceive('post')
        ->andReturnUsing(fn () => throw new PostingValidationException(__('The invoice total is below zero, so it can\'t be posted. Use a credit memo for a net credit.'))));
    $today = $this->company->currentDateTime()->toDateString();

    $schedule = app(SaveRecurringDocument::class)->handle([
        'document_type' => 'invoice', 'contact_id' => Contact::factory()->create(['is_customer' => true])->id, 'name' => 'Rent',
        'frequency' => 'monthly', 'start_date' => $today, 'end_type' => 'never', 'automation_mode' => 'post',
        'lines' => [['account_id' => $this->expense->id, 'description' => 'Rent', 'quantity' => '1', 'unit_price_cents' => 5000, 'tax_code_id' => null]],
    ]);
    app(RecurringDocumentGenerator::class)->generateDue($schedule, CarbonImmutable::parse($today));

    $stored = $schedule->fresh()->waitingPostProblem();
    expect($stored)->toStartWith('The invoice total is below zero');

    Livewire::test('pages::recurring.show', ['company' => $this->company, 'recurring' => $schedule->fresh()])
        ->assertSee('The invoice total is below zero');
    Locales::apply('fr');
    Livewire::test('pages::recurring.show', ['company' => $this->company, 'recurring' => $schedule->fresh()])
        ->assertSee(Locales::name($stored))->assertDontSee('The invoice total is below zero');
});

it('writes why a recurring journal entry could not be drafted in the organization’s language', function (string $organization, string $server, string $expected) {
    $this->company->update(['locale' => $organization]);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $usd = app(SaveAccount::class)->handle(['code' => '1015', 'name' => 'USD Chequing', 'subtype' => AccountSubtype::Bank->value, 'currency_code' => 'USD']);

    $journal = app(SaveRecurringJournalEntry::class)->handle([
        'name' => 'Old fee', 'memo' => 'Old fee', 'frequency' => 'monthly', 'start_date' => '2025-12-15', 'day_of_month' => 15, 'end_type' => 'never',
        'lines' => [
            ['account_id' => $this->expense->id, 'debit_cents' => 1350, 'credit_cents' => 0],
            ['account_id' => $usd->id, 'debit_cents' => 0, 'credit_cents' => 1350],
        ],
    ]);
    Locales::apply($server);

    app(RecurringJournalEntryGenerator::class)->generateDue($journal, CarbonImmutable::parse('2025-12-15'));

    expect($journal->fresh()->paused_reason)->toStartWith($expected);
})->with([
    'a French organization on an English server' => ['fr', 'en', 'Aucun taux de change'],
    'an English organization on a French server' => ['en', 'fr', 'No USD exchange rate'],
]);

it('writes why a ledger import failed in the organization’s language', function () {
    Storage::fake('local');
    $this->company->update(['locale' => 'fr']);
    Storage::disk('local')->put('gl.csv', "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Deposit,2024-01-01,,,,Compte inconnu,750.00,\n"
        .",,,,,,{$this->bank->name},,750.00\n");
    $run = DataMigrationRun::create([
        'company_id' => $this->company->id, 'status' => DataMigrationStatus::InProgress, 'mode' => DataMigrationMode::FullHistory,
        'conversion_date' => CarbonImmutable::create(2026, 7, 31), 'current_step' => 5, 'step_results' => [], 'started_at' => now(),
    ]);

    app()->call([new ReplayGeneralLedgerImport(
        companyId: (int) $this->company->id, runId: (int) $run->id, storedPaths: ['gl.csv'], sourceFormat: 'csv',
        autoCreateAccounts: false, linkContactNames: false,
    ), 'handle']);

    expect($run->fresh()->step_results['general_ledger']['errors'][0]['message'])->toStartWith('Compte « Compte inconnu » introuvable')
        ->and(app()->getLocale())->toBe('en');
});

it('writes why a restore failed in the language of the person who asked for it', function () {
    Storage::fake('local');
    Storage::disk('local')->put('restores/broken.zip', '');
    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path('restores/broken.zip'), ZipArchive::OVERWRITE);
    $zip->addFromString('../notes.txt', 'outside the backup');
    $zip->close();
    $this->user->update(['locale' => 'fr']);
    $restore = CompanyRestore::create([
        'requested_by_user_id' => $this->user->id, 'status' => CompanyRestoreStatus::Pending, 'disk' => 'local', 'file_path' => 'restores/broken.zip',
    ]);

    rescue(fn () => app()->call([new RestoreCompanyDataJob($restore), 'handle']), report: false);

    expect($restore->refresh()->status)->toBe(CompanyRestoreStatus::Failed)
        ->and($restore->error_message)->toStartWith('Extraction refusée');
});

it('keeps why a person’s endpoints and report emails were paused in a form every reader gets in their language', function () {
    Queue::fake([DeliverWebhook::class]);
    $leaving = User::factory()->create(['email_verified_at' => now()]);
    $this->company->members()->attach($leaving, ['role' => CompanyRole::Admin->value]);
    $endpoint = makeWebhookEndpoint($this->company, ['created_by_user_id' => $leaving->id]);
    app(WebhookDeliveries::class)->queuePing($endpoint);
    $report = MemorizedReport::create([
        'company_id' => $this->company->id, 'user_id' => $leaving->id, 'report_key' => 'reports.income-statement',
        'name' => 'Monthly', 'settings' => ['preset' => 'last_month'],
    ]);
    $schedule = ReportEmailSchedule::create([
        'company_id' => $this->company->id, 'user_id' => $leaving->id, 'memorized_report_id' => $report->id,
        'recipients' => ['board@example.com'], 'frequency' => 'monthly', 'start_date' => '2026-01-01', 'day_of_month' => 1,
        'end_type' => 'never', 'next_run_date' => '2026-01-01', 'is_active' => true,
    ]);

    $this->user->update(['locale' => 'fr']);
    Locales::apply('fr');
    app(AccessRevoker::class)->revokeForRemoval($leaving, $this->company);

    expect($endpoint->refresh()->paused_reason)->toBe('The person who set this endpoint up is no longer a member of this organization.')
        ->and($schedule->refresh()->paused_reason)->toBe('The schedule’s owner is no longer a member of this organization.');

    // The French reader still gets French: the reason and what it dropped.
    session(['auth.password_confirmed_at' => time()]);
    Livewire::test('pages::settings.webhooks', ['company' => $this->company])
        ->assertSee(Locales::name($endpoint->paused_reason))
        ->assertDontSee($endpoint->paused_reason);
});

it('keeps why a delivery was dropped in a form every reader gets in their language', function () {
    Queue::fake([DeliverWebhook::class]);
    fakeWebhookDns();
    $endpoint = makeWebhookEndpoint($this->company, ['created_by_user_id' => $this->user->id]);
    app(WebhookDeliveries::class)->queuePing($endpoint);
    ['key' => $key] = CompanyApiKey::mint($this->company, 'Shop', $this->user->id);
    $registered = makeWebhookEndpoint($this->company, ['created_by_api_key_id' => $key->id, 'url' => 'https://hooks.example.com/shop']);
    Locales::apply('fr');

    $key->revoke();
    app(SaveWebhookEndpoint::class)->handle($this->company, ['status' => WebhookEndpointStatus::Paused->value], $endpoint, actor: $this->user);

    expect($registered->refresh()->paused_reason)->toBe('The API key that registered this endpoint was revoked or replaced.')
        ->and(WebhookDelivery::query()->where('webhook_endpoint_id', $endpoint->id)->sole()->error)->toBe('The endpoint was paused before this could be sent.');
});

it('keeps why a scheduled report stopped in a form every reader gets in their language', function () {
    Notification::fake();
    $report = MemorizedReport::create([
        'company_id' => $this->company->id, 'user_id' => $this->user->id, 'report_key' => 'reports.membership-roster',
        'name' => 'Monthly', 'settings' => ['preset' => 'last_month'],
    ]);
    $today = $this->company->currentDateTime()->startOfDay();
    $schedule = fn (): ReportEmailSchedule => ReportEmailSchedule::create([
        'company_id' => $this->company->id, 'user_id' => $this->user->id, 'memorized_report_id' => $report->id,
        'recipients' => ['board@example.com'], 'frequency' => 'monthly', 'start_date' => $today->toDateString(), 'day_of_month' => 1,
        'end_type' => 'never', 'next_run_date' => $today->toDateString(), 'is_active' => true,
    ]);
    $run = fn () => (new SendScheduledReportEmailsForCompany($this->company->id))->sendDue($this->company, app(NextRunDateCalculator::class));
    Locales::apply('fr');

    $unopenable = $schedule();
    $run();
    $this->user->forceFill(['disabled_at' => now()])->save();
    $disabled = $schedule();
    $run();

    expect($unopenable->refresh()->paused_reason)->toBe('This schedule includes a report its owner can no longer open.')
        ->and($disabled->refresh()->paused_reason)->toBe('The schedule’s owner’s account is disabled.');
});
