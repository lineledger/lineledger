<?php

use App\Enums\CompanyRole;
use App\Enums\DataMigrationMode;
use App\Enums\DataMigrationStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\DataMigrationRun;
use App\Models\Invoice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

beforeEach(function () {
    app()->forgetInstance('current_company');

    // The importer is only reachable by a member of the company (route middleware
    // in production; an explicit mount() check for the embedded/wizard path). Every
    // test acts as an owner of the company it drives.
    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    $this->ownedCompany = function (): Company {
        $company = Company::factory()->create();
        $company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
        app()->instance('current_company', $company);

        return $company;
    };
});

it('renders the opening-balance wizard by default', function () {
    $company = ($this->ownedCompany)();

    Livewire::test('pages::migration.import', ['company' => $company])
        ->assertOk()
        ->assertSee('Conversion date')
        ->assertSet('run.mode', DataMigrationMode::OpeningBalance);
});

it('forbids a user who is not a member of the target company', function () {
    // Regression for the setup-wizard cross-tenant IDOR: the importer must refuse
    // to mount against a company the authenticated user does not belong to, even
    // when the Company model is handed in directly (the embedded wizard path).
    $victim = Company::factory()->create();

    Livewire::test('pages::migration.import', ['company' => $victim])
        ->assertForbidden();
});

it('switches to full-history mode and exposes the general ledger step', function () {
    $company = ($this->ownedCompany)();

    Livewire::test('pages::migration.import', ['company' => $company])
        ->call('switchMode', 'full_history')
        ->assertSet('run.mode', DataMigrationMode::FullHistory)
        ->call('jumpTo', 6)
        ->assertSet('stepKey', 'general_ledger')
        ->assertSee('Source format')
        ->assertSee('Import history');
});

it('shows the GL bulk upload when an action advances onto the step in the same request', function () {
    // Regression: advancing from another step onto general_ledger (here by skipping
    // vendors) reads the stale stepKey memo unless it is busted, which made the GL
    // bulk drag-and-drop fall back to the generic single-file "Upload CSV" branch
    // until a full page reload.
    $company = ($this->ownedCompany)();

    Livewire::test('pages::migration.import', ['company' => $company])
        ->call('switchMode', 'full_history')
        ->call('jumpTo', 5) // vendors
        ->assertSet('stepKey', 'vendors')
        ->call('skipStep') // advances onto general_ledger within this request
        ->assertSet('stepKey', 'general_ledger')
        ->assertSee('Source format')
        ->assertSee('Import history')
        ->assertDontSee('Upload CSV');
});

it('warns on the GL step when reconstruction is on but the chart was skipped', function () {
    $company = ($this->ownedCompany)();

    DataMigrationRun::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'status' => DataMigrationStatus::InProgress,
        'mode' => DataMigrationMode::FullHistory,
        'conversion_date' => CarbonImmutable::now(),
        'current_step' => 6, // general_ledger
        'reconstruct_documents' => true,
        'step_results' => ['chart_of_accounts' => ['skipped' => true, 'committed_at' => now()->toIso8601String()]],
        'started_at' => now(),
    ]);

    Livewire::test('pages::migration.import', ['company' => $company])
        ->assertSet('stepKey', 'general_ledger')
        ->assertSee('Import your chart of accounts first');

    app()->forgetInstance('current_company');
});

it('saves nothing when one row of the file has a problem', function () {
    $company = ($this->ownedCompany)();
    Contact::factory()->customer()->create(['company_id' => $company->id, 'display_name' => 'Acme Co']);

    $csv = "customer_display_name,invoice_no,invoice_date,balance_remaining\n"
        ."Acme Co,INV-1,2026-06-15,100.00\n"
        ."Acme Co,INV-2,2026-06-15,1OO.00\n";

    Livewire::test('pages::migration.import', ['company' => $company])
        ->call('jumpTo', 7)
        ->assertSet('stepKey', 'open_invoices')
        ->set('upload', UploadedFile::fake()->createWithContent('invoices.csv', $csv))
        ->call('commitUpload')
        ->assertSet('previewErrors', [['row' => 3, 'message' => "Could not read balance_remaining '1OO.00' as a number."]])
        ->assertSet('stepKey', 'open_invoices');

    expect(Invoice::query()->count())->toBe(0);
});

it('shows how ambiguous dates were read before it commits them', function () {
    $company = ($this->ownedCompany)();
    Contact::factory()->customer()->create(['company_id' => $company->id, 'display_name' => 'Acme Co']);

    $csv = fn (string $date): UploadedFile => UploadedFile::fake()->createWithContent('invoices.csv', "customer_display_name,invoice_no,invoice_date,balance_remaining\nAcme Co,INV-1,{$date},100.00\n");

    $page = Livewire::test('pages::migration.import', ['company' => $company])
        ->call('jumpTo', 7)
        ->set('upload', $csv('05/06/2026'))
        ->call('commitUpload')
        ->assertSet('stepKey', 'open_invoices')
        ->assertSee('Dates such as 05/06/2026 can be read two ways')
        ->assertSee('May 6, 2026');

    expect(Invoice::query()->count())->toBe(0);

    // Another file starts over; the same one, now seen, goes in.
    $page->set('upload', $csv('07/06/2026'))
        ->assertSet('previewRows', null)
        ->assertDontSee('can be read two ways')
        ->call('commitUpload')
        ->assertSee('Jul 6, 2026')
        ->call('commitUpload')
        ->assertSet('stepKey', 'open_bills');

    expect(Invoice::query()->sole()->invoice_date->toDateString())->toBe('2026-07-06');
});

it('lists what the history import left out on the review step', function () {
    $company = ($this->ownedCompany)();

    $run = DataMigrationRun::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'status' => DataMigrationStatus::InProgress,
        'mode' => DataMigrationMode::FullHistory,
        'conversion_date' => CarbonImmutable::now(),
        'current_step' => 1,
        'step_results' => ['general_ledger' => ['status' => 'done', 'warnings' => [['row' => 12, 'message' => "Could not read '1OO.00' as an amount."]]]],
        'started_at' => now(),
    ]);

    Livewire::test('pages::migration.import', ['company' => $company])
        ->call('jumpTo', $run->lastStep())
        ->assertSee('Check the imported history')
        ->assertSee("Row 12: Could not read '1OO.00' as an amount.");
});
