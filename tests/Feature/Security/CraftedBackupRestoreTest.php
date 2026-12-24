<?php

use App\Enums\AccountType;
use App\Enums\CompanyBackupStatus;
use App\Enums\CompanyRestoreStatus;
use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\CompanyBackup;
use App\Models\CompanyRestore;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\Membership;
use App\Models\User;
use App\Services\Backup\AttachmentExporter;
use App\Services\Backup\CompanyExporter;
use App\Services\Restore\CompanyImporter;
use App\Services\Restore\JsonIdPaths;
use App\Services\Restore\RowTransformer;
use App\Support\SiteSettings;
use App\Support\Storage\StorageDisks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * A backup is a file its owner can edit: rows, manifest hashes and all. These
 * restore hand-edited ones next to another organization and check that nothing
 * lands in it, and that nothing of its can be read.
 */

beforeEach(function () {
    config(['backup.restore_user_matching' => 'restorer']);
    Storage::fake('local');
    Storage::fake('public');

    $this->victim = Company::factory()->create(['name' => 'Victim Inc']);
    Membership::create(['company_id' => $this->victim->id, 'user_id' => User::factory()->create()->id, 'role' => CompanyRole::Owner]);
    postEntry($this->victim, '2026-06-01', [
        ['account' => acctOfType($this->victim, AccountType::Asset), 'debit' => 5000],
        ['account' => acctOfType($this->victim, AccountType::Income), 'credit' => 5000],
    ]);
    $this->victimEntry = JournalEntry::withoutGlobalScopes()->where('company_id', $this->victim->id)->firstOrFail();

    $this->attacker = User::factory()->create();
    $this->source = Company::factory()->create(['name' => 'Attacker Ltd']);
    Membership::create(['company_id' => $this->source->id, 'user_id' => $this->attacker->id, 'role' => CompanyRole::Owner]);
    postEntry($this->source, '2026-06-01', [
        ['account' => acctOfType($this->source, AccountType::Asset), 'debit' => 100],
        ['account' => acctOfType($this->source, AccountType::Income), 'credit' => 100],
    ]);

    // The other organization's rows, for "nothing changed there".
    $this->victimRows = fn (): array => [
        'members' => DB::table('company_members')->where('company_id', $this->victim->id)->orderBy('id')->get()->toArray(),
        'lines' => DB::table('journal_lines')->where('journal_entry_id', $this->victimEntry->id)->orderBy('id')->get()->toArray(),
        'contacts' => DB::table('contacts')->where('company_id', $this->victim->id)->count(),
    ];
});

afterEach(fn () => app()->forgetInstance('current_company'));

/** Export the attacker's own organization; returns the ZIP's path. */
function craftedBackupBundle(Company $source, User $owner): CompanyBackup
{
    app()->instance('current_company', $source);
    $backup = CompanyBackup::create([
        'status' => CompanyBackupStatus::Pending,
        'requested_by_user_id' => $owner->id,
        'app_version' => config('version.app'),
        'schema_version' => config('version.schema'),
    ]);
    app(CompanyExporter::class)->export($backup);
    app()->forgetInstance('current_company');

    return $backup->refresh();
}

/** Rewrite one table in the bundle, and the manifest to match. */
function craftBackupTable(CompanyBackup $backup, string $table, Closure $edit): void
{
    $zip = new ZipArchive;
    expect($zip->open(Storage::disk('local')->path($backup->file_path)))->toBeTrue();

    $name = 'data/'.$table.'.jsonl';
    $rows = array_values(array_filter(explode("\n", (string) $zip->getFromName($name))));
    $rows = $edit(array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $rows));
    $body = implode('', array_map(fn (array $row): string => json_encode($row, JSON_PRESERVE_ZERO_FRACTION)."\n", $rows));

    $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    $manifest['tables'][$table] = ['rows' => count($rows), 'sha256' => hash('sha256', $body), 'bytes' => strlen($body)];

    $zip->addFromString($name, $body);
    $zip->addFromString('manifest.json', json_encode($manifest));
    $zip->close();
}

/** Rewrite users.json in the bundle, and the manifest to match. */
function craftBackupUsers(CompanyBackup $backup, Closure $edit): void
{
    $zip = new ZipArchive;
    expect($zip->open(Storage::disk('local')->path($backup->file_path)))->toBeTrue();

    $body = json_encode($edit(json_decode((string) $zip->getFromName('users.json'), true, flags: JSON_THROW_ON_ERROR)));
    $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    $manifest['users']['sha256'] = hash('sha256', $body);

    $zip->addFromString('users.json', $body);
    $zip->addFromString('manifest.json', json_encode($manifest));
    $zip->close();
}

function craftedRestore(CompanyBackup $backup, User $owner): CompanyRestore
{
    $restore = CompanyRestore::create([
        'requested_by_user_id' => $owner->id,
        'status' => CompanyRestoreStatus::Pending,
        'file_path' => $backup->file_path,
    ]);

    try {
        app(CompanyImporter::class)->import($restore);
    } catch (Throwable) {
        // Recorded on the row.
    }

    return $restore->refresh();
}

it('refuses a member row that names another organization', function (Closure $edit) {
    $backup = craftedBackupBundle($this->source, $this->attacker);
    $before = ($this->victimRows)();
    $companies = Company::query()->count();

    craftBackupTable($backup, 'company_members', function (array $rows) use ($edit): array {
        $extra = $rows[0];
        unset($extra['id']);
        $rows[] = $edit($extra, $this->victim, $this->attacker);

        return $rows;
    });

    $restore = craftedRestore($backup, $this->attacker);

    expect($restore->status)->toBe(CompanyRestoreStatus::Failed)
        ->and($restore->error_message)->toContain('damaged')
        ->and(($this->victimRows)())->toEqual($before)
        ->and(Company::query()->count())->toBe($companies);

    $this->actingAs($this->attacker)->get('/'.$this->victim->slug.'/dashboard')->assertForbidden();
})->with([
    'a column in another case' => [function (array $row, Company $victim, User $attacker): array {
        unset($row['company_id']);

        return [...$row, 'Company_ID' => $victim->id, 'user_id' => (float) $attacker->id];
    }],
    'both spellings' => [fn (array $row, Company $victim, User $attacker): array => [...$row, 'COMPANY_ID' => $victim->id]],
    'a user as a decimal' => [fn (array $row, Company $victim, User $attacker): array => [...$row, 'user_id' => (float) $victim->owner()->id]],
    'a user as padded text' => [fn (array $row, Company $victim, User $attacker): array => [...$row, 'user_id' => ' '.$victim->owner()->id]],
    'a user as true' => [fn (array $row, Company $victim, User $attacker): array => [...$row, 'user_id' => true]],
    'its own id in another case' => [fn (array $row, Company $victim, User $attacker): array => [...$row, 'ID' => 1]],
    'a column that does not exist' => [fn (array $row, Company $victim, User $attacker): array => [...$row, 'nonsense' => 1]],
]);

it('makes nobody else a member when only the person restoring is matched, whatever the bundle says', function () {
    $other = $this->victim->owner();
    $memberships = fn (): array => Membership::query()->where('user_id', $other->id)->orderBy('id')->pluck('company_id')->all();
    $before = $memberships();
    $backup = craftedBackupBundle($this->source, $this->attacker);

    craftBackupTable($backup, 'company_members', fn (array $rows): array => [
        ...$rows,
        ['id' => 900002, 'company_id' => $rows[0]['company_id'], 'user_id' => 900001, 'role' => CompanyRole::Owner->value],
    ]);
    craftBackupUsers($backup, fn (array $users): array => [
        ...$users,
        ['id' => 900001, 'email' => $other->email, 'name' => $other->name],
    ]);

    $restore = craftedRestore($backup, $this->attacker);

    expect($restore->status)->toBe(CompanyRestoreStatus::Completed, (string) $restore->error_message)
        ->and(Membership::query()->where('company_id', $restore->company_id)->pluck('user_id')->all())->toBe([$this->attacker->id])
        ->and($memberships())->toBe($before);
});

it('leaves out what only the site administrator may set on an organization', function () {
    // Payroll is off for the whole site; only the administrator can let one organization in.
    SiteSettings::set('disabled_sections', [Section::Payroll->value]);
    $backup = craftedBackupBundle($this->source, $this->attacker);

    craftBackupTable($backup, 'companies', fn (array $rows): array => [[
        ...$rows[0],
        'payroll_admin_enabled_at' => '2026-01-01T00:00:00.000000Z',
        'payroll_admin_enabled_by' => 'admin@example.com',
        'purge_at' => '2026-01-01T00:00:00.000000Z',
    ]]);

    $restore = craftedRestore($backup, $this->attacker);
    expect($restore->status)->toBe(CompanyRestoreStatus::Completed, (string) $restore->error_message);

    $copy = Company::query()->findOrFail($restore->company_id);

    expect($copy->payroll_admin_enabled_at)->toBeNull()
        ->and($copy->payroll_admin_enabled_by)->toBeNull()
        ->and($copy->purge_at)->toBeNull()
        ->and($copy->sectionEnabled(Section::Payroll))->toBeFalse();
});

it('refuses an organization row with a column that does not exist', function () {
    $backup = craftedBackupBundle($this->source, $this->attacker);

    craftBackupTable($backup, 'companies', fn (array $rows): array => [[...$rows[0], 'Payroll_Admin_Enabled_At' => '2026-01-01 00:00:00']]);

    $restore = craftedRestore($backup, $this->attacker);

    expect($restore->status)->toBe(CompanyRestoreStatus::Failed)
        ->and($restore->error_message)->toContain('damaged');
});

it('refuses a ledger line that names another organization\'s entry', function (Closure $id) {
    $backup = craftedBackupBundle($this->source, $this->attacker);
    $before = ($this->victimRows)();

    craftBackupTable($backup, 'journal_lines', function (array $rows) use ($id): array {
        $rows[] = [...$rows[0], 'id' => 999999, 'journal_entry_id' => $id($this->victimEntry->id), 'debit_cents' => 99999900];

        return $rows;
    });

    expect(craftedRestore($backup, $this->attacker)->status)->toBe(CompanyRestoreStatus::Failed)
        ->and(($this->victimRows)())->toEqual($before);
})->with([
    'decimal' => [fn (int $id): float => (float) $id],
    'signed text' => [fn (int $id): string => '+'.$id],
    'decimal text' => [fn (int $id): string => $id.'.0'],
    'trailing text' => [fn (int $id): string => $id.'abc'],
    'a list' => [fn (int $id): array => [$id]],
    'a plain id the backup does not hold' => [fn (int $id): int => $id],
]);

it('puts every row in the new organization even when the bundle leaves company_id out', function () {
    $backup = craftedBackupBundle($this->source, $this->attacker);

    craftBackupTable($backup, 'accounts', fn (array $rows): array => array_map(function (array $row): array {
        unset($row['company_id']);

        return $row;
    }, $rows));

    $restore = craftedRestore($backup, $this->attacker);

    expect($restore->status)->toBe(CompanyRestoreStatus::Completed, (string) $restore->error_message)
        ->and(DB::table('accounts')->where('company_id', $restore->company_id)->count())
        ->toBe(DB::table('accounts')->where('company_id', $this->source->id)->count());
});

it('refuses a polymorphic type that is not one of the app\'s record types', function (string $type) {
    $backup = craftedBackupBundle($this->source, $this->attacker);

    craftBackupTable($backup, 'journal_entries', function (array $rows) use ($type): array {
        $rows[0] = [...$rows[0], 'source_type' => $type, 'source_id' => 1];

        return $rows;
    });

    $container = app();

    expect(craftedRestore($backup, $this->attacker)->status)->toBe(CompanyRestoreStatus::Failed)
        ->and(app())->toBe($container);
})->with(['Illuminate\\Foundation\\Application', 'SplObjectStorage', '\\App\\Models\\Invoice', 'App\\Services\\Restore\\CompanyImporter']);

it('resolves polymorphic types from the backed-up tables, never by building the class', function () {
    $container = app();

    expect(RowTransformer::morphTable('Illuminate\\Foundation\\Application'))->toBeNull()
        ->and(RowTransformer::morphTable(User::class))->toBeNull()
        ->and(RowTransformer::morphTable(Contact::class))->toBe('contacts')
        ->and(app())->toBe($container);
});

it('drops a JSON value that is not an id but would be read as one', function (mixed $value, mixed $expected) {
    expect(JsonIdPaths::remap(['accountId' => $value], 'accountId', fn (int $id): ?int => null))->toBe(['accountId' => $expected]);
})->with([
    [7, null], ['7', null], [7.0, null], [' 7', null], ['7abc', null], ['+7', null], [true, null], [[7], null],
    ['', ''], ['all', 'all'], [null, null], [0, 0], [false, false],
]);

it('drops a JSON value in place of the list its ids would be in', function () {
    $keep = fn (int $id): ?int => $id;

    expect(JsonIdPaths::remap(['ids' => 7], 'ids.*', $keep))->toBe(['ids' => null])
        ->and(JsonIdPaths::remap('[{"layer_id":7}]', '*.layer_id', $keep))->toBeNull()
        ->and(JsonIdPaths::remap(['ids' => [7, 8.0]], 'ids.*', $keep))->toBe(['ids' => [7]]);
});

describe('attachments', function () {
    beforeEach(function () {
        // Another organization's file, at a path the attacker has worked out.
        $this->victimFile = 'attachments/'.$this->victim->id.'/secret.pdf';
        Storage::disk('local')->put($this->victimFile, 'VICTIM');
        Storage::disk('local')->put('backups/'.$this->victim->id.'/1-20261203-000000.zip', 'VICTIM BACKUP');

        app()->instance('current_company', $this->source);
        $contact = Contact::factory()->customer()->create();
        Storage::disk('local')->put('attachments/'.$this->source->id.'/mine.pdf', 'MINE');
        Attachment::create([
            'attachable_type' => $contact->getMorphClass(), 'attachable_id' => $contact->id, 'disk' => 'local',
            'path' => 'attachments/'.$this->source->id.'/mine.pdf', 'original_filename' => 'mine.pdf',
            'mime_type' => 'application/pdf', 'size_bytes' => 4, 'uploaded_by_id' => $this->attacker->id,
        ]);
    });

    it('never keeps a path or disk from the bundle', function (Closure $path) {
        $backup = craftedBackupBundle($this->source, $this->attacker);
        $path = $path($this->victim);

        craftBackupTable($backup, 'attachments', fn (array $rows): array => [[...$rows[0], 'path' => $path, 'disk' => 'public', 'size_bytes' => 0]]);

        $restore = craftedRestore($backup, $this->attacker);
        expect($restore->status)->toBe(CompanyRestoreStatus::Completed, (string) $restore->error_message);

        $row = DB::table('attachments')->where('company_id', $restore->company_id)->sole();
        $copy = Company::query()->findOrFail($restore->company_id);

        expect($row->path)->toBe('attachments/'.$copy->id.'/'.$row->id.'_missing')
            ->and($row->disk)->toBe(StorageDisks::attachments())
            ->and((int) $row->size_bytes)->toBe(0);

        $this->actingAs($this->attacker)
            ->get(route('attachments.download', ['company' => $copy, 'attachment' => $row->id]))
            ->assertNotFound();
    })->with([
        'a file' => [fn (Company $victim): string => 'attachments/'.$victim->id.'/secret.pdf'],
        'a backup' => [fn (Company $victim): string => 'backups/'.$victim->id.'/1-20261203-000000.zip'],
    ]);

    it('does not serve, export or delete a row that points outside its own folder', function () {
        // As a restore from before this check could have left it.
        $row = Attachment::withoutGlobalScopes()->where('company_id', $this->source->id)->sole();
        DB::table('attachments')->where('id', $row->id)->update(['path' => $this->victimFile]);
        $row->refresh();

        $this->actingAs($this->attacker)
            ->get(route('attachments.download', ['company' => $this->source, 'attachment' => $row->id]))
            ->assertNotFound();

        $workDir = sys_get_temp_dir().'/crafted-export-'.uniqid();
        mkdir($workDir);
        expect((new AttachmentExporter)->exportAttachments($this->source->id, $workDir)['missing'])->toBe([$row->id]);
        rmdir($workDir);

        $row->deleteFile();
        Storage::disk('local')->assertExists($this->victimFile);
    });

    it('matches the whole folder name, not its beginning', function () {
        expect(Attachment::ownsPath(1, 'attachments/1/a.pdf'))->toBeTrue()
            ->and(Attachment::ownsPath(1, 'attachments/10/a.pdf'))->toBeFalse()
            ->and(Attachment::ownsPath(1, 'attachments/1/../2/a.pdf'))->toBeFalse()
            ->and(Attachment::ownsPath(1, '/attachments/1/a.pdf'))->toBeFalse()
            ->and(Attachment::ownsPath(0, 'attachments/0/a.pdf'))->toBeFalse();
    });

    it('counts restored files against the attachment quota by their real size', function () {
        $row = Attachment::withoutGlobalScopes()->where('company_id', $this->source->id)->sole();
        Storage::disk('local')->put($row->path, str_repeat('x', 2 * 1024 * 1024));
        $backup = craftedBackupBundle($this->source, $this->attacker);
        craftBackupTable($backup, 'attachments', fn (array $rows): array => [[...$rows[0], 'size_bytes' => 0]]);

        config(['filesystems.attachment_quota_mb' => 1]);
        expect(craftedRestore($backup, $this->attacker)->status)->toBe(CompanyRestoreStatus::Failed);

        config(['filesystems.attachment_quota_mb' => 5]);
        $restore = craftedRestore($backup, $this->attacker);
        expect($restore->status)->toBe(CompanyRestoreStatus::Completed)
            ->and((int) DB::table('attachments')->where('company_id', $restore->company_id)->value('size_bytes'))->toBe(2 * 1024 * 1024);
    });
});

it('publishes a logo only when it is an image, under the extension its content calls for', function (string $name, string $contents, ?string $extension) {
    $backup = craftedBackupBundle($this->source, $this->attacker);

    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path($backup->file_path));
    $zip->addFromString('files/company-logo/'.$name, $contents);
    $zip->close();

    $restore = craftedRestore($backup, $this->attacker);
    expect($restore->status)->toBe(CompanyRestoreStatus::Completed, (string) $restore->error_message);

    $files = Storage::disk(StorageDisks::logos())->allFiles('company-logos');

    if ($extension === null) {
        expect($files)->toBe([])
            ->and(Company::query()->findOrFail($restore->company_id)->logo_path)->toBeNull();
    } else {
        expect($files)->toHaveCount(1)
            ->and(pathinfo($files[0], PATHINFO_EXTENSION))->toBe($extension);
    }
})->with([
    'HTML' => ['logo.html', '<script>alert(1)</script>', null],
    'PHP' => ['logo.php', '<?php system("id");', null],
    'SVG' => ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>', null],
    'HTML named as an image' => ['logo.png', '<html></html>', null],
    'an image named as HTML' => ['logo.html', fn () => tinyPng(), 'png'],
    'an image too large for the upload' => ['logo.png', fn () => tinyPng(str_repeat('x', 3 * 1024 * 1024)), null],
]);

it('never writes over another organization\'s logo, whatever the bundle names its own', function (string $column, string $folder) {
    $logos = Storage::disk(StorageDisks::logos());
    $logos->put('company-logos/theirs.png', tinyPng('theirs'));
    $this->victim->forceFill([$column => 'company-logos/theirs.png'])->save();

    $backup = craftedBackupBundle($this->source, $this->attacker);
    craftBackupTable($backup, 'companies', fn (array $rows): array => [[...$rows[0], $column => 'company-logos/theirs.png']]);

    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path($backup->file_path));
    $zip->addFromString("files/{$folder}/theirs.png", tinyPng('mine'));
    $zip->close();

    $restore = craftedRestore($backup, $this->attacker);
    expect($restore->status)->toBe(CompanyRestoreStatus::Completed, (string) $restore->error_message);

    $own = Company::query()->findOrFail($restore->company_id)->{$column};

    expect($own)->not->toBe('company-logos/theirs.png')
        ->and($logos->get($own))->toBe(tinyPng('mine'))
        ->and($logos->get('company-logos/theirs.png'))->toBe(tinyPng('theirs'));
})->with([
    'sidebar logo' => ['logo_path', 'company-logo'],
    'document logo' => ['document_logo_path', 'company-document-logo'],
]);

it('refuses a bundle that unpacks to more than the limit', function () {
    $backup = craftedBackupBundle($this->source, $this->attacker);

    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path($backup->file_path));
    $zip->addFromString('files/padding.bin', str_repeat("\0", 30 * 1024 * 1024));
    $zip->close();

    config(['backup.restore_max_unpacked_mb' => 5]);
    $restore = craftedRestore($backup, $this->attacker);

    expect($restore->status)->toBe(CompanyRestoreStatus::Failed)
        ->and($restore->error_message)->toBe(__('This backup unpacks to more than this site accepts.'));

    config(['backup.restore_max_unpacked_mb' => 100]);
    expect(craftedRestore($backup, $this->attacker)->status)->toBe(CompanyRestoreStatus::Completed);
});

it('refuses a bundle with too many files', function () {
    $backup = craftedBackupBundle($this->source, $this->attacker);

    config(['backup.restore_max_entries' => 3]);

    expect(craftedRestore($backup, $this->attacker)->status)->toBe(CompanyRestoreStatus::Failed);
});

it('makes backup keys nobody can work out', function () {
    expect(craftedBackupBundle($this->source, $this->attacker)->file_path)
        ->toMatch('#^backups/'.$this->source->id.'/\d+-\d{8}-\d{6}-[0-9a-z]{24}\.zip$#');
});
