<?php

use App\Enums\AccountSubtype;
use App\Enums\DataMigrationMode;
use App\Enums\DataMigrationStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\DataMigrationRun;
use App\Models\JournalEntry;
use App\Services\Migration\ImportContext;
use App\Services\Migration\Importers\GeneralLedgerReplayImporter;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $this->run = DataMigrationRun::withoutGlobalScopes()->create([
        'company_id' => $this->company->id,
        'status' => DataMigrationStatus::InProgress,
        'mode' => DataMigrationMode::FullHistory,
        'conversion_date' => CarbonImmutable::create(2026, 7, 31),
        'current_step' => 1,
        'step_results' => [],
        'started_at' => now(),
    ]);

    $this->ar = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::AccountsReceivable->value)->first();
    $this->income = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();
    $this->bank = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/**
 * @param  array<string, mixed>  $overrides
 */
function glContext($test, array $overrides = []): ImportContext
{
    return new ImportContext(
        company: $test->company,
        run: $test->run,
        conversionDate: CarbonImmutable::create(2026, 7, 31),
        sourceFormat: $overrides['sourceFormat'] ?? 'csv',
        autoCreateAccounts: $overrides['autoCreateAccounts'] ?? false,
        linkContactNames: $overrides['linkContactNames'] ?? true,
        accountTypesPath: $overrides['accountTypesPath'] ?? null,
        importOverConflict: $overrides['importOverConflict'] ?? false,
    );
}

function writeFile(string $contents, string $ext = 'csv'): string
{
    $path = tempnam(sys_get_temp_dir(), 'gl').'.'.$ext;
    file_put_contents($path, $contents);

    return $path;
}

it('replays a balanced transaction into one posted journal entry', function () {
    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1001,Invoice,2024-01-15,INV-1,Acme Co,Job 12,{$this->ar->name},1000.00,\n"
        .",,,,,,{$this->income->name},,1000.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this));

    expect($result->isOk())->toBeTrue()
        ->and($result->summary['committed'])->toBe(1)
        ->and($result->summary['transactions'])->toBe(1);

    $entry = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->first();
    expect($entry->is_posted)->toBeTrue()
        ->and($entry->source_type)->toBe('qbd_import')
        ->and($entry->source_external_id)->not->toBeNull()
        ->and($entry->lines)->toHaveCount(2);

    $this->ar->recomputeBalance();
    $this->income->recomputeBalance();
    expect((int) $this->ar->balance_cents)->toBe(100000)
        ->and((int) $this->income->balance_cents)->toBe(100000);
});

it('handles a multi-line split transaction', function () {
    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."2001,Deposit,2024-02-01,,,,{$this->bank->name},1500.00,\n"
        .",,,,,,{$this->income->name},,1000.00\n"
        .",,,,,,{$this->ar->name},,500.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this));

    expect($result->isOk())->toBeTrue();
    $entry = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->first();
    expect($entry->lines)->toHaveCount(3)
        ->and($entry->totalDebitsCents())->toBe(150000)
        ->and($entry->totalCreditsCents())->toBe(150000);
});

it('absorbs a one-cent imbalance into a variance account but rejects large imbalances', function () {
    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."3001,JE,2024-03-01,,,,{$this->bank->name},100.00,\n"
        .",,,,,,{$this->income->name},,99.99\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this));

    expect($result->isOk())->toBeTrue()
        ->and($result->summary['rounding_adjusted'])->toBe(1);

    $variance = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('name', 'Conversion Rounding Variance')->first();
    expect($variance)->not->toBeNull();

    // A large imbalance is rejected and nothing is posted.
    $bad = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."4001,JE,2024-03-02,,,,{$this->bank->name},100.00,\n"
        .",,,,,,{$this->income->name},,40.00\n";

    $result2 = app(GeneralLedgerReplayImporter::class)->commit(writeFile($bad), glContext($this));
    expect($result2->hasErrors())->toBeTrue()
        ->and($result2->errors[0]['message'])->toContain('does not balance');
});

it('is idempotent — re-running the same file imports nothing the second time', function () {
    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."5001,Invoice,2024-04-01,INV-9,Acme Co,,{$this->ar->name},250.00,\n"
        .",,,,,,{$this->income->name},,250.00\n";

    $first = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this));
    $second = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this));

    expect($first->summary['committed'])->toBe(1)
        ->and($second->summary['committed'])->toBe(0)
        ->and($second->summary['skipped_duplicate'])->toBe(1)
        ->and(JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(1);
});

it('rejects unknown accounts when auto-create is off', function () {
    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."6001,JE,2024-05-01,,,,Totally Made Up Account,100.00,\n"
        .",,,,,,{$this->income->name},,100.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->preview(writeFile($csv), glContext($this));

    expect($result->hasErrors())->toBeTrue()
        ->and($result->errors[0]['message'])->toContain('not found');
});

it('auto-creates accounts from an IIF file using its account types', function () {
    $iif = implode("\n", [
        implode("\t", ['!ACCNT', 'NAME', 'ACCNTTYPE']),
        implode("\t", ['ACCNT', 'Petty Cash', 'BANK']),
        implode("\t", ['ACCNT', 'Sales Revenue', 'INC']),
        implode("\t", ['!TRNS', 'TRNSID', 'TRNSTYPE', 'DATE', 'ACCNT', 'NAME', 'AMOUNT', 'DOCNUM', 'MEMO']),
        implode("\t", ['!SPL', 'SPLID', 'TRNSTYPE', 'DATE', 'ACCNT', 'NAME', 'AMOUNT', 'DOCNUM', 'MEMO']),
        implode("\t", ['!ENDTRNS']),
        implode("\t", ['TRNS', '1', 'DEPOSIT', '1/15/2024', 'Petty Cash', '', '500.00', 'D-1', 'Opening deposit']),
        implode("\t", ['SPL', '2', 'DEPOSIT', '1/15/2024', 'Sales Revenue', '', '-500.00', 'D-1', '']),
        implode("\t", ['ENDTRNS']),
    ])."\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(writeFile($iif, 'iif'), glContext($this, ['sourceFormat' => 'iif', 'autoCreateAccounts' => true]));

    expect($result->isOk())->toBeTrue()
        ->and($result->summary['committed'])->toBe(1);

    $cash = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('name', 'Petty Cash')->first();
    $sales = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('name', 'Sales Revenue')->first();

    expect($cash->subtype)->toBe(AccountSubtype::Bank)
        ->and($sales->subtype)->toBe(AccountSubtype::Income);

    $cash->recomputeBalance();
    expect((int) $cash->balance_cents)->toBe(50000);
});

it('types CSV-replayed auto-created accounts from an attached QuickBooks Account Listing', function () {
    // A QuickBooks "Account Listing" export: number · name, with a Type column.
    $listing = ",,Account,,Type,,Accnt. #\n"
        .",,820 · CANA,,Expense,,820\n"
        .",,440 · Investment in FCI,,Other Asset,,440\n";
    $listingPath = writeFile($listing);

    // GL labels the account the QuickBooks way ("820 · CANA"); it isn't in the seeded chart.
    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."9001,Check,2024-03-01,CHK-1,,Dues,820 · CANA,250.00,\n"
        .",,,,,,{$this->bank->name},,250.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(
        writeFile($csv),
        glContext($this, ['autoCreateAccounts' => true, 'accountTypesPath' => $listingPath]),
    );

    expect($result->isOk())->toBeTrue()
        ->and($result->summary['committed'])->toBe(1);

    $cana = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('name', 'CANA')->first();

    expect($cana)->not->toBeNull()
        ->and($cana->code)->toBe('820')
        ->and($cana->subtype)->toBe(AccountSubtype::Expense);
});

it('falls back to Other Asset for a CSV replay with no account listing', function () {
    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."9002,Check,2024-03-01,CHK-2,,Dues,820 · CANA,250.00,\n"
        .",,,,,,{$this->bank->name},,250.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(
        writeFile($csv),
        glContext($this, ['autoCreateAccounts' => true]),
    );

    expect($result->isOk())->toBeTrue();

    $cana = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('name', 'CANA')->first();

    expect($cana->subtype)->toBe(AccountSubtype::OtherAsset);
});

it('links journal lines to a matching contact and tolerates unmatched names', function () {
    $contact = Contact::withoutGlobalScopes()->create([
        'company_id' => $this->company->id,
        'display_name' => 'Acme Co',
        'is_customer' => true,
    ]);

    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."7001,Invoice,2024-06-01,INV-7,Acme Co,,{$this->ar->name},300.00,\n"
        .",,,,,,{$this->income->name},,300.00\n"
        ."7002,Invoice,2024-06-02,INV-8,Ghost LLC,,{$this->ar->name},100.00,\n"
        .",,,,,,{$this->income->name},,100.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this));

    expect($result->isOk())->toBeTrue()
        ->and($result->summary['committed'])->toBe(2)
        ->and($result->summary['unmatched_names'])->toBe(1);

    $arLine = JournalEntry::withoutGlobalScopes()
        ->where('company_id', $this->company->id)
        ->where('memo', 'like', '%INV-7%')
        ->first()
        ->lines()
        ->where('account_id', $this->ar->id)
        ->first();

    expect($arLine->contact_id)->toBe($contact->id)
        ->and($contact->fresh()->ar_balance_cents)->toBe(30000);
});

it('refuses to replay into a locked company', function () {
    $this->company->forceFill(['lock_date' => CarbonImmutable::create(2024, 12, 31)])->save();

    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."8001,JE,2024-01-01,,,,{$this->bank->name},100.00,\n"
        .",,,,,,{$this->income->name},,100.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this));

    expect($result->hasErrors())->toBeTrue()
        ->and($result->errors[0]['message'])->toContain('locked');
});

it('skips QuickBooks title/preamble rows above the column header', function () {
    $csv = "Acme Funeral Services,,,,,,,,\n"
        ."Journal,,,,,,,,\n"
        ."Accrual Basis,,,,,,,,\n"
        ."All Transactions,,,,,,,,\n"
        ."trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."9001,Invoice,2024-07-01,INV-7,Acme Co,,{$this->ar->name},425.00,\n"
        .",,,,,,{$this->income->name},,425.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this));

    expect($result->isOk())->toBeTrue()
        ->and($result->summary['committed'])->toBe(1);

    $this->ar->recomputeBalance();
    expect((int) $this->ar->balance_cents)->toBe(42500);
});

it('groups transactions by the start row when there is no Trans # column', function () {
    // Journal report without Trans #: a new transaction starts on the row carrying
    // Type/Date; split lines beneath it leave Type/Date blank.
    $csv = "type,date,num,name,memo,account,debit,credit\n"
        ."Invoice,2024-08-01,INV-1,Acme Co,,{$this->ar->name},600.00,\n"
        .",,,,,{$this->income->name},,600.00\n"
        ."Cheque,2024-08-02,101,Landlord,,{$this->bank->name},,200.00\n"
        .",,,,,{$this->income->name},200.00,\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this));

    expect($result->isOk())->toBeTrue()
        ->and($result->summary['committed'])->toBe(2)
        ->and($result->summary['transactions'])->toBe(2);
});

it('rejects a General Ledger report that has no Account column', function () {
    // The GL report carries a "Split" column, not "Account" — it can't be imported directly.
    $csv = "type,date,num,name,memo,split,amount,balance\n"
        ."General Journal,2024-07-31,YREN,,,102 · Cash,100.00,100.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->preview(writeFile($csv), glContext($this));

    expect($result->hasErrors())->toBeTrue()
        ->and($result->errors[0]['message'])->toContain('Journal');
});

it('imports multiple files into one chronological ledger and dedupes across them', function () {
    $fileA = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Invoice,2025-03-01,A-1,Acme,,{$this->ar->name},300.00,\n"
        .",,,,,,{$this->income->name},,300.00\n";
    // fileB repeats transaction 1 (overlap) and adds an earlier-dated transaction 2.
    $fileB = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Invoice,2025-03-01,A-1,Acme,,{$this->ar->name},300.00,\n"
        .",,,,,,{$this->income->name},,300.00\n"
        ."2,Invoice,2024-01-15,A-2,Acme,,{$this->ar->name},100.00,\n"
        .",,,,,,{$this->income->name},,100.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(
        [writeFile($fileA), writeFile($fileB)],
        glContext($this),
    );

    expect($result->isOk())->toBeTrue()
        ->and($result->summary['committed'])->toBe(2)          // 2 unique transactions
        ->and($result->summary['skipped_duplicate'])->toBe(1)  // the repeated A-1
        ->and($result->summary['date_min'])->toBe('2024-01-15')
        ->and($result->summary['date_max'])->toBe('2025-03-01');

    $this->ar->recomputeBalance();
    expect((int) $this->ar->balance_cents)->toBe(40000); // 300 + 100
});

it('matches an account by its QuickBooks number when the label is "NUMBER · NAME"', function () {
    // QuickBooks exports the account column as e.g. "301 · Due to PA Franchise Corp".
    // Even with a mismatched name, the number must resolve to the right account.
    $label = $this->bank->code.' · Totally Different Label';

    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Deposit,2024-11-01,,,,{$label},100.00,\n"
        .",,,,,,{$this->income->name},,100.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this));

    expect($result->isOk())->toBeTrue()
        ->and($result->summary['committed'])->toBe(1);

    $this->bank->recomputeBalance();
    expect((int) $this->bank->balance_cents)->toBe(10000);
});

it('auto-creates an account reusing the QuickBooks number and name from the label', function () {
    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,JE,2024-11-02,,,,{$this->bank->name},100.00,\n"
        .",,,,,,8888 · Due to PA Franchise Corp,,100.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this, ['autoCreateAccounts' => true]));

    expect($result->isOk())->toBeTrue()
        ->and($result->summary['committed'])->toBe(1);

    $created = Account::withoutGlobalScopes()->where('company_id', $this->company->id)->where('name', 'Due to PA Franchise Corp')->first();
    expect($created)->not->toBeNull()
        ->and($created->code)->toBe('8888');
});

it('skips zero-dollar transactions such as voided cheques', function () {
    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Cheque,2024-10-01,3,Void,,{$this->bank->name},0.00,\n"
        .",,,,,,{$this->income->name},0.00,\n"
        ."2,Invoice,2024-10-02,INV-1,Acme Co,,{$this->ar->name},100.00,\n"
        .",,,,,,{$this->income->name},,100.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this));

    expect($result->isOk())->toBeTrue()
        ->and($result->summary['committed'])->toBe(1)
        ->and($result->summary['skipped_zero'])->toBe(1);
});

it('converts Windows-1252 encoded cells to valid UTF-8', function () {
    // QuickBooks exports cp1252: 0xE9 = é, 0x97 = em dash. These are not valid UTF-8.
    $name = 'Caf'.chr(0xE9).' Society';
    $memo = 'paid'.chr(0x97).'in full';

    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Invoice,2024-09-01,INV-1,{$name},{$memo},{$this->ar->name},100.00,\n"
        .",,,,,,{$this->income->name},,100.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this));

    expect($result->isOk())->toBeTrue();

    $entry = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->first();
    expect(mb_check_encoding($entry->memo, 'UTF-8'))->toBeTrue()
        ->and($entry->memo)->toContain('Café');

    // The whole result must be JSON-encodable (this is what Livewire does with the preview).
    expect(json_encode($result->summary))->not->toBeFalse();
});

it('returns a bounded preview for a large file with file-wide aggregates', function () {
    $rows = "trans_no,type,date,num,name,memo,account,debit,credit\n";
    for ($i = 1; $i <= 300; $i++) {
        $rows .= "{$i},Invoice,2024-01-15,INV-{$i},Acme Co,,{$this->ar->name},10.00,\n";
        $rows .= ",,,,,,{$this->income->name},,10.00\n";
    }

    $result = app(GeneralLedgerReplayImporter::class)->preview(writeFile($rows), glContext($this));

    expect($result->summary['transactions'])->toBe(300)
        ->and(count($result->previewRows))->toBe(200)
        ->and($result->summary['date_min'])->toBe('2024-01-15');
});

it('reports a transaction with an amount it cannot read instead of posting it as zero', function () {
    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Invoice,2024-01-15,INV-1,,,{$this->ar->name},1OO.00,\n"
        .",,,,,,{$this->income->name},,1OO.00\n"
        ."2,Invoice,2024-01-16,INV-2,,,{$this->ar->name},200.00,\n"
        .",,,,,,{$this->income->name},,200.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this));

    expect($result->errors)->toBe([['row' => 1, 'message' => "Could not read '1OO.00' as an amount."]])
        ->and($result->summary['committed'])->toBe(1)
        ->and($result->summary['skipped_zero'])->toBe(0);
});

it('reads a history exported with day-first dates and decimal commas', function (string $format) {
    $accounts = [$this->ar->name, $this->income->name];

    $file = $format === 'csv'
        ? writeFile("\u{FEFF}\"trans_no\",\"type\",\"date\",\"num\",\"name\",\"memo\",\"account\",\"debit\",\"credit\"\n"
            ."1,Invoice,05/03/2024,INV-1,,,{$accounts[0]},\"1.250,00\",\n,,,,,,{$accounts[1]},,\"1.250,00\"\n"
            ."2,Invoice,25/03/2024,INV-2,,,{$accounts[0]},\"99,50\",\n,,,,,,{$accounts[1]},,\"99,50\"\n")
        : writeFile(implode("\n", array_map(fn (array $cells): string => implode("\t", $cells), [
            ['!TRNS', 'TRNSID', 'TRNSTYPE', 'DATE', 'ACCNT', 'AMOUNT', 'DOCNUM'],
            ['!SPL', 'SPLID', 'TRNSTYPE', 'DATE', 'ACCNT', 'AMOUNT', 'DOCNUM'],
            ['!ENDTRNS'],
            ['TRNS', '1', 'INVOICE', '05/03/2024', $accounts[0], '"1.250,00"', 'INV-1'],
            ['SPL', '2', 'INVOICE', '05/03/2024', $accounts[1], '"-1.250,00"', 'INV-1'],
            ['ENDTRNS'],
            ['TRNS', '3', 'INVOICE', '25/03/2024', $accounts[0], '"99,50"', 'INV-2'],
            ['SPL', '4', 'INVOICE', '25/03/2024', $accounts[1], '"-99,50"', 'INV-2'],
            ['ENDTRNS'],
        ]))."\n", 'iif');

    $result = app(GeneralLedgerReplayImporter::class)->commit($file, glContext($this, ['sourceFormat' => $format]));

    expect($result->errors)->toBe([])
        ->and($result->warnings)->toBe([]);

    $entries = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->orderBy('id')->get();

    expect($entries->map(fn (JournalEntry $entry): array => [$entry->entry_date->toDateString(), $entry->totalDebitsCents()])->all())
        ->toBe([['2024-03-05', 125000], ['2024-03-25', 9950]]);
})->with(['csv', 'iif']);

it('settles day or month first by the other files, and says so when none does', function () {
    $row = fn (string $no, string $date): string => "trans_no,type,date,num,name,memo,account,debit,credit\n{$no},Invoice,{$date},INV-{$no},,,{$this->ar->name},100.00,\n,,,,,,{$this->income->name},,100.00\n";
    $january = writeFile($row('1', '05/01/2024'));
    $february = writeFile($row('2', '25/02/2024'));

    $alone = app(GeneralLedgerReplayImporter::class)->preview($january, glContext($this));
    $previewed = app(GeneralLedgerReplayImporter::class)->preview([$january, $february], glContext($this));

    expect($alone->previewRows[0]['date'])->toBe('May 1, 2024')
        ->and($alone->warnings)->toHaveCount(1)
        ->and($alone->warnings[0])->toContain('05/01/2024')
        ->and($previewed->previewRows[0]['date'])->toBe('Jan 5, 2024')
        ->and($previewed->warnings)->toBe([]);

    $together = app(GeneralLedgerReplayImporter::class)->commit([$january, $february], glContext($this));

    expect($together->warnings)->toBe([])
        ->and($together->summary['date_min'])->toBe('2024-01-05')
        ->and($together->summary['date_max'])->toBe('2024-02-25');
});

it('refuses a date that does not exist instead of rolling it into the next month', function () {
    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Invoice,2024-02-30,INV-1,,,{$this->ar->name},100.00,\n"
        .",,,,,,{$this->income->name},,100.00\n";

    expect(app(GeneralLedgerReplayImporter::class)->preview(writeFile($csv), glContext($this))->errors)
        ->toBe([['row' => 1, 'message' => "Could not parse transaction date '2024-02-30'."]]);
});

describe('importing a history again', function () {
    beforeEach(function () {
        // One invoice per [trans no, date, num, amount]. Without numbers the file has no such column.
        $this->history = function (array $transactions): string {
            $numbered = $transactions[0][0] !== '';

            return writeFile(($numbered ? 'trans_no,' : '')."type,date,num,name,memo,account,debit,credit\n".implode('', array_map(
                fn (array $t): string => ($numbered ? "{$t[0]}," : '')."Invoice,{$t[1]},".($t[2] === '' ? '' : "INV-{$t[2]}").",,,{$this->ar->name},\"{$t[3]}\",\n"
                    .($numbered ? ',' : '').",,,,,{$this->income->name},,\"{$t[3]}\"\n",
                $transactions,
            )));
        };
        $this->importer = app(GeneralLedgerReplayImporter::class);
        $this->entries = fn (): array => JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->orderBy('id')->get()
            ->map(fn (JournalEntry $entry): array => [$entry->entry_date->toDateString(), $entry->totalDebitsCents()])->all();

        // An entry as LineLedger 1.5 left it: the key held the date as written and
        // the amounts it made of them.
        $this->importedBefore = function (string $no, string $written, string $num, string $bookedOn, int $cents): void {
            $num = $num === '' ? '' : "INV-{$num}";
            $key = $no !== '' ? $no : "Invoice|{$num}|{$written}";
            $lines = [mb_strtolower($this->ar->name).":{$cents}:0", mb_strtolower($this->income->name).":0:{$cents}"];
            sort($lines);

            $entry = JournalEntry::withoutGlobalScopes()->create([
                'company_id' => $this->company->id,
                'entry_no' => "OLD-{$no}{$num}",
                'entry_date' => $bookedOn,
                'source_type' => 'qbd_import',
                'source_external_id' => hash('sha256', implode('|', [$this->company->id, $key, 'Invoice', $num, $written, implode(';', $lines)])),
            ]);
            $entry->lines()->create(['account_id' => $this->ar->id, 'debit_cents' => $cents, 'credit_cents' => 0, 'line_order' => 0]);
            $entry->lines()->create(['account_id' => $this->income->id, 'debit_cents' => 0, 'credit_cents' => $cents, 'line_order' => 1]);
        };
    });

    it('skips the same transactions when the dates and amounts are written another way', function (string $no) {
        $this->importer->commit(($this->history)([[$no, '05/03/2024', 1, '1,250.00'], [$no, '03/15/2024', 2, '99.50']]), glContext($this));

        $rewritten = ($this->history)([[$no, '2024-05-03', 1, '1250.00'], [$no, '3/15/2024', 2, '99.50']]);
        $preview = $this->importer->preview($rewritten, glContext($this));
        $again = $this->importer->commit($rewritten, glContext($this));

        expect($preview->conflict)->toBeNull()
            ->and($preview->summary['skipped_duplicate'])->toBe(2)
            ->and(array_column($preview->previewRows, 'status'))->toBe(['skipped (already imported)', 'skipped (already imported)'])
            ->and($again->summary['committed'])->toBe(0)
            ->and(($this->entries)())->toBe([['2024-05-03', 125000], ['2024-03-15', 9950]]);
    })->with(['numbered' => '7', 'without a transaction number' => '']);

    it('skips what an earlier version imported', function (string $no, string $written) {
        ($this->importedBefore)($no, '01/15/2024', '1', '2024-01-15', 10000);

        $result = $this->importer->commit(($this->history)([[$no, $written, 1, '100.00'], [$no, '2024-01-16', 2, '20.00']]), glContext($this));

        expect($result->conflict)->toBeNull()
            ->and($result->summary['skipped_duplicate'])->toBe(1)
            ->and(($this->entries)())->toBe([['2024-01-15', 10000], ['2024-01-16', 2000]]);
    })->with(['7', ''])->with(['01/15/2024', '1/15/2024', '2024-01-15']);

    it('stops when the books hold the transactions with day and month swapped', function () {
        $this->importer->commit(($this->history)([['1', '05/03/2024', 1, '100.00'], ['2', '06/03/2024', 2, '50.00']]), glContext($this));
        $before = ($this->entries)();
        $corrected = ($this->history)([['1', '2024-03-05', 1, '100.00'], ['2', '2024-03-06', 2, '50.00']]);

        $result = $this->importer->commit($corrected, glContext($this));

        expect($result->conflict)->toContain('the other way around: 2. One is dated Mar 5, 2024 in the file and May 3, 2024 in your books.')
            ->and($this->importer->preview($corrected, glContext($this))->conflict)->toBe($result->conflict)
            ->and(($this->entries)())->toBe($before);

        $this->importer->commit($corrected, glContext($this, ['importOverConflict' => true]));
        expect(($this->entries)())->toHaveCount(4);
    });

    it('stops when an earlier version read the same file in the wrong order', function () {
        ($this->importedBefore)('1', '05/03/2024', '1', '2024-05-03', 10000);
        $file = ($this->history)([['1', '05/03/2024', 1, '100.00'], ['2', '25/03/2024', 2, '50.00']]);

        expect($this->importer->commit($file, glContext($this))->conflict)->toContain('Mar 5, 2024 in the file and May 3, 2024 in your books')
            ->and(($this->entries)())->toHaveCount(1);

        // It is the same transaction, so even then it isn't added a second time.
        $this->importer->commit($file, glContext($this, ['importOverConflict' => true]));
        expect(($this->entries)())->toBe([['2024-05-03', 10000], ['2024-03-25', 5000]]);
    });

    it('stops when the books hold other amounts for the same dates', function () {
        // "99,50" and "1.250,00" as 1.5 read them.
        ($this->importedBefore)('1', '03/15/2024', '1', '2024-03-15', 995000);
        ($this->importedBefore)('2', '03/20/2024', '2', '2024-03-20', 125);
        $file = ($this->history)([['1', '03/15/2024', 1, '99,50'], ['2', '03/20/2024', 2, '1.250,00']]);

        $result = $this->importer->commit($file, glContext($this));

        expect($result->conflict)->toBe('Your books already hold 2 imported transactions from Mar 15, 2024 to Mar 20, 2024, and this file has 0 of them. The rest may be the same transactions with other dates or amounts.')
            ->and($result->summary)->toBe([])
            ->and(($this->entries)())->toHaveCount(2);
    });

    it('does not stop for another period, or for a file that has what was left out', function () {
        $first = [['1', '2024-03-15', 1, '100.00'], ['2', '2024-03-16', 2, '2O.00'], ['3', '2024-03-17', 3, '3O.00'], ['4', '2024-03-18', 4, '4O.00']];
        $this->importer->commit(($this->history)($first), glContext($this));

        $fixed = array_map(fn (array $t): array => [$t[0], $t[1], $t[2], str_replace('O', '0', $t[3])], $first);
        $again = $this->importer->commit(($this->history)($fixed), glContext($this));
        $next = $this->importer->commit(($this->history)([['9', '2024-04-02', 9, '10.00']]), glContext($this));

        expect([$again->conflict, $again->summary['committed']])->toBe([null, 3])
            ->and([$next->conflict, $next->summary['committed']])->toBe([null, 1]);
    });

    it('keeps identical transactions of one day apart when the file has no transaction numbers', function () {
        $coffee = ['', '2024-03-15', '', '4.50'];
        $fileA = ($this->history)([$coffee, $coffee, ['', '2024-03-16', 2, '20.00']]);
        $fileB = ($this->history)([$coffee, $coffee, $coffee]);

        // Files that overlap are matched one for one, in one run and in the next.
        $first = $this->importer->commit([$fileA, ($this->history)([$coffee, $coffee])], glContext($this));
        $again = $this->importer->commit($fileA, glContext($this));
        $more = $this->importer->commit($fileB, glContext($this));

        expect([$first->summary['committed'], $first->summary['skipped_duplicate']])->toBe([3, 2])
            ->and([$again->conflict, $again->summary['committed'], $again->summary['skipped_duplicate']])->toBe([null, 0, 3])
            ->and([$more->conflict, $more->summary['committed'], $more->summary['skipped_duplicate']])->toBe([null, 1, 2])
            ->and(($this->entries)())->toBe([['2024-03-15', 450], ['2024-03-15', 450], ['2024-03-16', 2000], ['2024-03-15', 450]]);
    });

    it('does not take a like transaction on the swapped date for one the books hold', function (array $dates) {
        $coffee = fn (string $date): array => ['', $date, '', '4.50'];
        $this->importer->commit(($this->history)([$coffee('2024-05-03')]), glContext($this));

        $result = $this->importer->commit(($this->history)(array_map($coffee, $dates)), glContext($this));

        expect([$result->conflict, $result->summary['committed'], $result->summary['skipped_duplicate']])->toBe([null, 1, 1])
            ->and(($this->entries)())->toBe([['2024-05-03', 450], ['2024-03-05', 450]]);
    })->with([
        'after it in the file' => [['2024-05-03', '2024-03-05']],
        'before it in the file' => [['2024-03-05', '2024-05-03']],
    ]);

    it('finds an entry whose swapped date was corrected in the books', function () {
        $this->importer->commit(($this->history)([['1', '05/03/2024', 1, '4.50']]), glContext($this));
        JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->sole()->forceFill(['entry_date' => '2024-03-05'])->saveQuietly();

        $result = $this->importer->commit(($this->history)([['1', '2024-03-05', 1, '4.50']]), glContext($this));

        expect([$result->conflict, $result->summary['committed'], $result->summary['skipped_duplicate']])->toBe([null, 0, 1]);
    });

    it('still takes a transaction number that comes twice for the same transaction', function () {
        $result = $this->importer->commit(($this->history)([['7', '2024-03-15', 1, '4.50'], ['7', '2024-03-15', 1, '4.50']]), glContext($this));

        expect([$result->summary['committed'], $result->summary['skipped_duplicate']])->toBe([1, 1]);
    });

    it('adds the identical transactions an earlier version left out, and says so', function () {
        // Entries of another file, and the first of three coffees.
        foreach (range(1, 6) as $n) {
            ($this->importedBefore)('', '03/15/2024', (string) (100 + $n), '2024-03-15', 1000 * $n);
        }
        ($this->importedBefore)('', '03/15/2024', '', '2024-03-15', 450);

        $coffee = ['', '03/15/2024', '', '4.50'];
        $file = ($this->history)([$coffee, $coffee, $coffee]);
        $preview = $this->importer->preview($file, glContext($this));
        $result = $this->importer->commit($file, glContext($this));

        expect($preview->conflict)->toBeNull()
            ->and($preview->warnings)->toBe(['This file has more of some identical transactions than your books do. An earlier version may have left them out. This import adds them: 2.'])
            ->and(array_column($preview->previewRows, 'status'))->toBe(['skipped (already imported)', 'ok (repeated in this file)', 'ok (repeated in this file)'])
            ->and([$result->conflict, $result->summary['committed'], $result->warnings])->toBe([null, 2, []])
            ->and($this->importer->preview($file, glContext($this))->warnings)->toBe([]);
    });

    it('still stops for identical transactions on swapped dates', function () {
        $this->importer->commit(($this->history)([['', '05/03/2024', '', '4.50'], ['', '05/03/2024', '', '4.50']]), glContext($this));

        $result = $this->importer->commit(($this->history)([['', '2024-03-05', '', '4.50'], ['', '2024-03-05', '', '4.50']]), glContext($this));

        expect($result->conflict)->toContain('the other way around: 2.');
    });

    it('compares every file before it posts any', function () {
        $this->importer->commit(($this->history)([['1', '05/03/2024', 1, '100.00']]), glContext($this));

        $result = $this->importer->commit([
            ($this->history)([['8', '2025-01-20', 8, '10.00']]),
            ($this->history)([['1', '2024-03-05', 1, '100.00']]),
        ], glContext($this));

        expect($result->conflict)->not->toBeNull()
            ->and(($this->entries)())->toHaveCount(1);
    });
});

it('posts a short-year history in one order', function () {
    $row = fn (string $no, string $date): string => "{$no},Invoice,{$date},INV-{$no},,,{$this->ar->name},100.00,\n,,,,,,{$this->income->name},,100.00\n";

    $result = app(GeneralLedgerReplayImporter::class)->commit(
        writeFile("trans_no,type,date,num,name,memo,account,debit,credit\n".$row('1', '05/03/24').$row('2', '25/03/24')),
        glContext($this),
    );

    expect($result->summary)->toMatchArray(['committed' => 2, 'date_min' => '2024-03-05', 'date_max' => '2024-03-25'])
        // It is in the books now, so uploading the file again is no remedy.
        ->and($result->warnings)->toBe(['Dates such as 05/03/24 can be read two ways. They were read day first: Mar 5, 2024. If that is wrong, abandon this migration first, then import the file with its dates written as YYYY-MM-DD.']);
});

it('takes an amount cell with only a non-breaking space for blank', function () {
    $csv = "trans_no,type,date,num,name,memo,account,debit,credit\n"
        ."1,Invoice,2024-01-15,INV-1,,,{$this->ar->name},100.00,\u{00A0}\n"
        .",,,,,,{$this->income->name},\u{00A0},100.00\n";

    expect(app(GeneralLedgerReplayImporter::class)->commit(writeFile($csv), glContext($this))->errors)->toBe([]);
});
