<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\DataMigrationMode;
use App\Enums\DataMigrationStatus;
use App\Jobs\ReplayGeneralLedgerImport;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\DataMigrationRun;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\User;
use App\Services\Migration\ImportContext;
use App\Services\Migration\Importers\GeneralLedgerReplayImporter;
use App\Support\Storage\StorageDisks;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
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
        ->assertSee('Some transactions were left out')
        ->assertSee("Transaction 12: Could not read '1OO.00' as an amount.");

    // A date that could be read two ways left nothing out.
    $run->forceFill(['step_results' => ['general_ledger' => ['status' => 'done', 'warnings' => [], 'date_warnings' => ['Dates such as 05/06/2024 can be read two ways.']]]])->save();

    Livewire::test('pages::migration.import', ['company' => $company])
        ->assertSee('Dates such as 05/06/2024 can be read two ways.')
        ->assertDontSee('Some transactions were left out');
});

describe('the transaction history step', function () {
    beforeEach(function () {
        Queue::fake();
        Storage::fake(StorageDisks::backups());

        $this->company = ($this->ownedCompany)();
        $this->run = DataMigrationRun::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'status' => DataMigrationStatus::InProgress,
            'mode' => DataMigrationMode::FullHistory,
            'conversion_date' => CarbonImmutable::now(),
            'current_step' => 6,
            'step_results' => [],
            'started_at' => now(),
        ]);

        $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->value('name');
        $income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->value('name');
        $this->history = fn (string $date): UploadedFile => UploadedFile::fake()->createWithContent('gl.csv', "trans_no,type,date,num,name,memo,account,debit,credit\n1,Deposit,{$date},,,,{$bank},750.00,\n,,,,,,{$income},,750.00\n");
        $this->page = fn () => Livewire::test('pages::migration.import', ['company' => $this->company])->assertSet('stepKey', 'general_ledger');
    });

    it('shows how ambiguous dates were read before it imports them', function () {
        ($this->page)()
            ->set('glFiles', [($this->history)('05/06/2024')])
            ->call('commitUpload')
            ->assertSee('Dates such as 05/06/2024 can be read two ways')
            ->assertSee('May 6, 2024')
            ->assertSet('generalLedgerRunning', false)
            ->tap(fn () => Queue::assertNothingPushed())
            ->call('commitUpload')
            ->assertSet('generalLedgerRunning', true);

        Queue::assertPushed(ReplayGeneralLedgerImport::class, 1);
    });

    it('looks at the dates of every file', function () {
        ($this->page)()
            ->set('glFiles', [($this->history)('2024-01-15'), ($this->history)('05/06/2024')])
            ->call('commitUpload')
            ->assertSee('Dates such as 05/06/2024 can be read two ways');

        Queue::assertNothingPushed();
    });

    it('replaces the chosen files when others are chosen, and names them', function () {
        $html = ($this->page)()->set('glFiles', [($this->history)('2024-01-15')])->assertSee('gl.csv')->html();

        // The last argument of uploadMultiple() is whether to add to the files already there.
        expect(preg_match_all('/uploadMultiple\(\'glFiles\', \$event\.(dataTransfer|target)\.files, (\(\) => \{\}, ){4}false\)/', html_entity_decode($html)))->toBe(2);
    });

    it('imports a file with clear dates at once', function () {
        ($this->page)()->set('glFiles', [($this->history)('2024-01-15')])->call('commitUpload')->assertSet('generalLedgerRunning', true);

        Queue::assertPushed(ReplayGeneralLedgerImport::class, fn (ReplayGeneralLedgerImport $job): bool => ! $job->importOverConflict);
    });

    it('asks before it imports a history the books seem to hold', function () {
        $earlier = ($this->history)('2024-05-06');
        app(GeneralLedgerReplayImporter::class)->commit($earlier->getRealPath(), new ImportContext($this->company, $this->run, CarbonImmutable::now()));

        $page = ($this->page)()
            ->set('glFiles', [($this->history)('2024-06-05')])
            ->call('commitUpload')
            ->assertSee('This history may already be in your books')
            ->assertSee('Jun 5, 2024 in the file and May 6, 2024 in your books')
            ->assertSee('abandon this migration first')
            ->call('commitUpload')
            ->assertSet('generalLedgerRunning', false);

        Queue::assertNothingPushed();

        // Confirming one file says nothing about the next.
        $page->set('importOverConflict', true)
            ->set('glFiles', [($this->history)('2024-06-05')])
            ->assertSet('importOverConflict', false)
            ->call('previewUpload')
            ->set('importOverConflict', true)
            ->call('commitUpload');

        Queue::assertPushed(ReplayGeneralLedgerImport::class, fn (ReplayGeneralLedgerImport $job): bool => $job->importOverConflict);
    });

    it('shows why the import stopped, with the files still chosen', function () {
        $page = ($this->page)()->set('glFiles', [($this->history)('2024-01-15')])->call('commitUpload');

        $this->run->fresh()->forceFill(['step_results' => ['general_ledger' => ['status' => 'failed', 'errors' => [], 'conflict' => 'Your books already hold 2 imported transactions.']]])->save();

        $page->call('tickGeneralLedger')
            ->assertSee('Your books already hold 2 imported transactions.')
            ->assertDontSee('fix and re-upload')
            ->assertCount('glFiles', 1)
            ->call('commitUpload')
            ->assertSee('Your books already hold 2 imported transactions.')
            ->tap(fn () => Queue::assertPushed(ReplayGeneralLedgerImport::class, 1))
            ->set('importOverConflict', true)
            ->call('commitUpload');

        Queue::assertPushed(ReplayGeneralLedgerImport::class, fn (ReplayGeneralLedgerImport $job): bool => $job->importOverConflict);
    });
});

it('imports a QuickBooks item list but for the rows there is no item for, and names them first', function () {
    $company = ($this->ownedCompany)();

    Livewire::test('pages::migration.import', ['company' => $company])
        ->call('jumpTo', 6)
        ->assertSet('stepKey', 'items')
        ->set('upload', UploadedFile::fake()->createWithContent('items.csv', "name,type,default_price\nConsulting,Service,150.00\nFuel surcharge,Other Charge,5.0%\nHST,Sales Tax Item,13.0%\nLoyalty,Discount,-10.0%\n"))
        ->call('commitUpload')
        ->assertSee('Fuel surcharge (5.0%)')
        ->assertSee('HST (Sales Tax Item)')
        ->assertSet('stepKey', 'items')
        ->call('commitUpload')
        ->assertSet('stepKey', 'open_invoices');

    expect(Item::query()->orderBy('id')->pluck('name')->all())->toBe(['Consulting', 'Loyalty']);
});
