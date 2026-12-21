<?php

use App\Enums\AccountSubtype;
use App\Enums\DataMigrationMode;
use App\Enums\DataMigrationStatus;
use App\Jobs\ReplayGeneralLedgerImport;
use App\Models\Account;
use App\Models\Company;
use App\Models\DataMigrationRun;
use App\Services\Migration\ContactLinkBackfiller;
use App\Services\Migration\Importers\GeneralLedgerReplayImporter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $this->run = DataMigrationRun::withoutGlobalScopes()->create([
        'company_id' => $this->company->id,
        'status' => DataMigrationStatus::InProgress,
        'mode' => DataMigrationMode::FullHistory,
        'conversion_date' => CarbonImmutable::create(2026, 7, 31),
        'current_step' => 5,
        'step_results' => [],
        'started_at' => now(),
    ]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('runs the replay job, marks the step complete, and deletes the source file', function () {
    Storage::fake('local');

    $bank = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $income = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();

    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Deposit,2024-01-01,,,,{$bank->name},750.00,\n"
        .",,,,,,{$income->name},,750.00\n";

    Storage::disk('local')->put('migrations/gl.csv', $csv);

    (new ReplayGeneralLedgerImport(
        companyId: (int) $this->company->id,
        runId: (int) $this->run->id,
        storedPaths: ['migrations/gl.csv'],
        sourceFormat: 'csv',
        autoCreateAccounts: false,
        linkContactNames: true,
    ))->handle(app(GeneralLedgerReplayImporter::class), app(ContactLinkBackfiller::class));

    $run = $this->run->fresh();
    expect($run->isStepComplete('general_ledger'))->toBeTrue()
        ->and($run->step_results['general_ledger']['committed'])->toBe(1);

    Storage::disk('local')->assertMissing('migrations/gl.csv');

    $bank->recomputeBalance();
    expect((int) $bank->balance_cents)->toBe(75000);
});

it('reads source files staged on object storage and deletes them there', function () {
    // The web request that took the upload and the worker running this job
    // share no filesystem on a multi-container host; only the bucket.
    Storage::fake('local');
    Storage::fake('s3');

    $bank = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $income = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();

    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Deposit,2024-01-01,,,,{$bank->name},750.00,\n"
        .",,,,,,{$income->name},,750.00\n";

    Storage::disk('s3')->put('migrations/gl.csv', $csv);

    (new ReplayGeneralLedgerImport(
        companyId: (int) $this->company->id,
        runId: (int) $this->run->id,
        storedPaths: ['migrations/gl.csv'],
        sourceFormat: 'csv',
        autoCreateAccounts: false,
        linkContactNames: true,
        disk: 's3',
    ))->handle(app(GeneralLedgerReplayImporter::class), app(ContactLinkBackfiller::class));

    expect($this->run->fresh()->step_results['general_ledger']['committed'])->toBe(1);

    Storage::disk('s3')->assertMissing('migrations/gl.csv');
});

it('keeps what the import left out, and how it read ambiguous dates, for the review step', function () {
    Storage::fake('local');

    $bank = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $income = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();

    Storage::disk('local')->put('migrations/gl.csv', "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Deposit,05/06/2024,,,,{$bank->name},750.00,\n,,,,,,{$income->name},,750.00\n"
        ."2,Deposit,06/06/2024,,,,{$bank->name},75O.00,\n,,,,,,{$income->name},,75O.00\n");

    (new ReplayGeneralLedgerImport(
        companyId: (int) $this->company->id,
        runId: (int) $this->run->id,
        storedPaths: ['migrations/gl.csv'],
        sourceFormat: 'csv',
        autoCreateAccounts: false,
        linkContactNames: true,
    ))->handle(app(GeneralLedgerReplayImporter::class), app(ContactLinkBackfiller::class));

    $step = $this->run->fresh()->step_results['general_ledger'];

    expect($step['warnings'])->toBe([['row' => 2, 'message' => "Could not read '75O.00' as an amount."]])
        ->and($step['date_warnings'])->toHaveCount(1)
        ->and($step['date_warnings'][0])->toContain('Dates such as 05/06/2024 can be read two ways')
        ->and($step['date_warnings'][0])->toContain('abandon this migration first');
});

it('posts nothing and says why when the books seem to hold the history already', function () {
    Storage::fake('local');

    $bank = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $income = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();

    $import = function (string $date, bool $confirmed = false) use ($bank, $income): array {
        Storage::disk('local')->put('migrations/gl.csv', "trans_no,type,date,num,name,memo,account,debit,credit\n1,Deposit,{$date},,,,{$bank->name},750.00,\n,,,,,,{$income->name},,750.00\n");

        (new ReplayGeneralLedgerImport(
            companyId: (int) $this->company->id,
            runId: (int) $this->run->id,
            storedPaths: ['migrations/gl.csv'],
            sourceFormat: 'csv',
            autoCreateAccounts: false,
            linkContactNames: true,
            importOverConflict: $confirmed,
        ))->handle(app(GeneralLedgerReplayImporter::class), app(ContactLinkBackfiller::class));

        return [$this->run->fresh()->step_results['general_ledger'], $bank->fresh()->balance_cents];
    };

    $import('2024-05-03');
    [$step, $balance] = $import('2024-03-05');

    expect($step['status'])->toBe('failed')
        ->and($step['conflict'])->toContain('May 3, 2024 in your books')
        ->and($step['errors'])->toBe([])
        ->and((int) $balance)->toBe(75000);

    [, $balance] = $import('2024-03-05', confirmed: true);
    expect((int) $balance)->toBe(150000);
});
