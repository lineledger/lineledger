<?php

use App\Actions\Companies\PurgeCompany;
use App\Enums\CompanyRestoreStatus;
use App\Models\Company;
use App\Models\CompanyRestore;
use App\Support\Storage\StorageDisks;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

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
