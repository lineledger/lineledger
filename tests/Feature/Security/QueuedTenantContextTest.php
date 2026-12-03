<?php

use App\Enums\DataMigrationMode;
use App\Enums\DataMigrationStatus;
use App\Jobs\GenerateDailyInsightForCompany;
use App\Jobs\ReplayGeneralLedgerImport;
use App\Models\Account;
use App\Models\Company;
use App\Models\DataMigrationRun;
use App\Models\JournalEntry;
use App\Services\Migration\ContactLinkBackfiller;
use App\Services\Migration\Importers\GeneralLedgerReplayImporter;
use Carbon\CarbonImmutable;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Storage;

/*
 * One queue worker runs every organization's jobs in one process. Whatever one
 * job leaves bound, the next would read and write as.
 */

afterEach(fn () => app()->forgetInstance('current_company'));

it('leaves nothing bound after the daily insight', function () {
    dispatch_sync(new GenerateDailyInsightForCompany(Company::factory()->create()->id));

    expect(app()->bound('current_company'))->toBeFalse();
});

it('puts back what a synchronous dispatch was made with', function () {
    $current = Company::factory()->create();
    app()->instance('current_company', $current);

    dispatch_sync(new GenerateDailyInsightForCompany(Company::factory()->create()->id));

    expect(app('current_company')->is($current))->toBeTrue();
});

it('starts every job of a worker with nothing bound', function () {
    app()->instance('current_company', Company::factory()->create());

    event(new Looping('database', 'default'));

    expect(app()->bound('current_company'))->toBeFalse();
});

it('imports a ledger into its own organization whatever an earlier job left bound', function () {
    Storage::fake('local');

    $importing = Company::factory()->create();
    $other = Company::factory()->create();

    $run = DataMigrationRun::withoutGlobalScopes()->create([
        'company_id' => $importing->id,
        'status' => DataMigrationStatus::InProgress,
        'mode' => DataMigrationMode::FullHistory,
        'conversion_date' => CarbonImmutable::create(2026, 7, 31),
        'current_step' => 5,
        'step_results' => [],
        'started_at' => now(),
    ]);

    Storage::disk('local')->put('migrations/gl.csv', "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Deposit,2024-01-01,,,Opening,Zeta Clearing,750.00,\n"
        .",,,,,,Zeta Revenue,,750.00\n");

    app()->instance('current_company', $other);

    (new ReplayGeneralLedgerImport(
        companyId: $importing->id,
        runId: $run->id,
        storedPaths: ['migrations/gl.csv'],
        sourceFormat: 'csv',
        autoCreateAccounts: true,
        linkContactNames: true,
    ))->handle(app(GeneralLedgerReplayImporter::class), app(ContactLinkBackfiller::class));

    expect(JournalEntry::withoutGlobalScopes()->where('source_type', 'qbd_import')->pluck('company_id')->all())->toBe([$importing->id])
        ->and(Account::withoutGlobalScopes()->where('name', 'like', 'Zeta%')->distinct()->pluck('company_id')->all())->toBe([$importing->id])
        ->and(app('current_company')->is($other))->toBeTrue();
});

it('restores the binding in every job that makes one', function () {
    $jobs = glob(app_path('Jobs/{,*/}*.php'), GLOB_BRACE);
    expect($jobs)->not->toBeEmpty();

    foreach ($jobs as $job) {
        $source = (string) file_get_contents($job);

        if (! str_contains($source, "instance('current_company'")) {
            continue;
        }

        expect(preg_match('/finally\s*\{[^}]*(?:\}[^}]*)*forgetInstance\(\'current_company\'\)/', $source))
            ->toBe(1, basename($job).' binds current_company without a finally that forgets it. Use CurrentCompany::during().');
    }
});
