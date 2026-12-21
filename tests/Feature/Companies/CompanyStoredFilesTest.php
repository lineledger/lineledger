<?php

use App\Actions\Companies\PurgeCompany;
use App\Enums\CompanyBackupStatus;
use App\Enums\CompanyRestoreStatus;
use App\Enums\SecurityEvent;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\CompanyBackup;
use App\Models\CompanyRestore;
use App\Models\SecurityLog;
use App\Models\User;
use App\Support\Storage\StorageDisks;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Storage\RefusingDisk;

/*
 * Which files go when an organization's logo is changed or the organization is
 * permanently deleted: its own, and never one another organization still uses.
 * Copies restored before 1.5.0 share the original's logo files.
 */

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');

    $this->logos = Storage::disk(StorageDisks::logos());
    $this->logos->put('company-logos/side.png', tinyPng('side'));
    $this->logos->put('company-logos/document.png', tinyPng('document'));

    $this->original = Company::factory()->create([
        'logo_path' => 'company-logos/side.png',
        'document_logo_path' => 'company-logos/document.png',
    ]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('keeps a logo another organization shares when one of them is permanently deleted', function (bool $originalDeleted) {
    $copy = Company::factory()->create([
        'logo_path' => 'company-logos/side.png',
        'document_logo_path' => 'company-logos/document.png',
    ]);

    if ($originalDeleted) {
        $this->original->delete(); // deleted, but it can still be brought back
    }

    $copy->delete();
    app(PurgeCompany::class)->handle(Company::withTrashed()->findOrFail($copy->id));

    expect($this->logos->get('company-logos/side.png'))->toBe(tinyPng('side'))
        ->and($this->logos->get('company-logos/document.png'))->toBe(tinyPng('document'));

    // The last one to go takes its files with it.
    $this->original->delete();
    app(PurgeCompany::class)->handle(Company::withTrashed()->findOrFail($this->original->id));

    expect($this->logos->allFiles('company-logos'))->toBe([]);
})->with(['original in use' => [false], 'original deleted but not purged' => [true]]);

it('keeps a shared logo when one organization removes or replaces its own', function () {
    $copy = Company::factory()->create([
        'logo_path' => 'company-logos/side.png',
        'document_logo_path' => 'company-logos/document.png',
    ]);

    Livewire::actingAs(actAsCompanyOwner($copy))
        ->test('pages::companies.edit', ['company' => $copy])
        ->set('removeLogo', true)
        ->set('documentLogo', UploadedFile::fake()->image('new.png', 200, 80))
        ->call('updateCompany')
        ->assertHasNoErrors();

    expect($copy->fresh()->logo_path)->toBeNull()
        ->and($copy->fresh()->document_logo_path)->not->toBe('company-logos/document.png')
        ->and($this->logos->get('company-logos/side.png'))->toBe(tinyPng('side'))
        ->and($this->logos->get('company-logos/document.png'))->toBe(tinyPng('document'));
});

it('deletes the backup an organization was restored from when it is permanently deleted', function () {
    $disk = Storage::disk('local');
    $disk->put('restores/its-own.zip', 'the whole books');
    $disk->put('restores/another.zip', 'somebody else\'s');

    $own = CompanyRestore::factory()->create([
        'company_id' => $this->original->id,
        'status' => CompanyRestoreStatus::Completed,
        'file_path' => 'restores/its-own.zip',
    ]);
    $another = CompanyRestore::factory()->create([
        'company_id' => Company::factory()->create()->id,
        'status' => CompanyRestoreStatus::Completed,
        'file_path' => 'restores/another.zip',
    ]);

    $this->original->delete();
    app(PurgeCompany::class)->handle(Company::withTrashed()->findOrFail($this->original->id));

    expect($disk->exists('restores/its-own.zip'))->toBeFalse()
        ->and($disk->exists('restores/another.zip'))->toBeTrue()
        // The record that it was restored stays, without the file.
        ->and($own->fresh()->file_path)->toBeNull()
        ->and($own->fresh()->company_id)->toBeNull()
        ->and($another->fresh()->file_path)->toBe('restores/another.zip');
});

/**
 * An organization due for purge with one of every kind of file it can have,
 * on disks that refuse to delete anything.
 */
function companyOnRefusingDisksForPurge(bool $throws): Company
{
    $local = RefusingDisk::install('local', $throws);
    $logos = RefusingDisk::install('public', $throws);

    $company = Company::factory()->create(['name' => 'Stuck Files Ltd', 'logo_path' => 'company-logos/stuck.png']);
    $logos->put('company-logos/stuck.png', tinyPng('stuck'));

    $local->put("attachments/{$company->id}/receipt.pdf", 'a receipt');
    DB::table('attachments')->insert([
        'company_id' => $company->id, 'attachable_type' => Company::class, 'attachable_id' => $company->id, 'disk' => 'local',
        'path' => "attachments/{$company->id}/receipt.pdf", 'original_filename' => 'receipt.pdf', 'mime_type' => 'application/pdf',
        'size_bytes' => 9, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $local->put('backups/stuck.zip', 'a backup');
    CompanyBackup::factory()->for($company)->create(['status' => CompanyBackupStatus::Ready, 'file_path' => 'backups/stuck.zip', 'disk' => 'local']);

    $local->put('restores/stuck.zip', 'the whole books');
    CompanyRestore::factory()->create(['company_id' => $company->id, 'status' => CompanyRestoreStatus::Completed, 'file_path' => 'restores/stuck.zip', 'disk' => 'local']);

    $company->delete();
    $company->forceFill(['purge_at' => now()->subDay()])->save();

    return $company;
}

it('records a purge the storage did not let finish, and reports every file that stayed', function (bool $throws) {
    Exceptions::fake();
    $company = companyOnRefusingDisksForPurge($throws);
    $next = Company::factory()->create();
    $next->delete();
    $next->forceFill(['purge_at' => now()->subHour()])->save();

    $this->artisan('companies:purge-deleted')
        ->expectsOutputToContain('Purged 2 organization(s).')
        ->expectsOutputToContain('restores/stuck.zip')
        ->assertSuccessful();

    $recorded = SecurityLog::query()->where('event', SecurityEvent::CompanyPurged->value)->get()->keyBy(fn (SecurityLog $log) => $log->metadata['company_id']);
    $left = $recorded[$company->id]->metadata['files_not_deleted'] ?? [];

    expect(Company::withTrashed()->whereKey([$company->id, $next->id])->exists())->toBeFalse()
        ->and(Attachment::query()->withoutGlobalScopes()->where('company_id', $company->id)->exists())->toBeFalse()
        ->and($recorded)->toHaveCount(2)
        ->and($recorded[$company->id]->metadata['name'])->toBe('Stuck Files Ltd')
        ->and($left)->toContain("local:attachments/{$company->id}/receipt.pdf", 'local:backups/stuck.zip', 'public:company-logos/stuck.png', 'local:restores/stuck.zip')
        ->and($recorded[$next->id]->metadata)->not->toHaveKey('files_not_deleted')
        // Still on its row, so that the daily clean-up tries it again.
        ->and(CompanyRestore::query()->where('file_path', 'restores/stuck.zip')->exists())->toBeTrue();

    Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'backups/stuck.zip'));
})->with(['a disk that raises (S3)' => [true], 'a disk that answers false (local)' => [false]]);

it('tells the site administrator about files a purge could not delete', function () {
    Exceptions::fake();
    $company = companyOnRefusingDisksForPurge(throws: true);

    Livewire::actingAs(User::factory()->create(['site_admin' => true]))
        ->test('pages::admin.company-show', ['company' => $company])
        ->set('purgeName', 'Stuck Files Ltd')
        ->call('purgeCompany')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.companies'));

    $log = SecurityLog::query()->where('event', SecurityEvent::CompanyPurged->value)->sole();

    expect(Company::withTrashed()->whereKey($company->id)->exists())->toBeFalse()
        ->and($log->metadata['company_id'])->toBe($company->id);

    Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'company-logos/stuck.png'));
});
