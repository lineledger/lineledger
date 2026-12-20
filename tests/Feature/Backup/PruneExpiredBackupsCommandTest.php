<?php

use App\Enums\CompanyBackupStatus;
use App\Enums\CompanyRestoreStatus;
use App\Models\Company;
use App\Models\CompanyBackup;
use App\Models\CompanyRestore;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Storage\RefusingDisk;

/**
 * Retention sweep verifies three states:
 *
 *  - expired-but-still-Ready row: file is deleted, status flips to Expired,
 *    file_path / file_size_bytes / sha256 nulled so the UI hides the
 *    download button. The row stays as audit history.
 *  - already-Expired row that's already been cleaned: untouched (no double
 *    work, no spurious "pruned" log line).
 *  - still-valid Ready row (expires_at in the future): untouched.
 */
beforeEach(function () {
    Storage::fake('local');

    $this->company = Company::factory()->create();
});

it('prunes expired Ready backups, leaves valid ones alone, and skips already-cleaned Expired rows', function () {
    Storage::disk('local')->put('backups/expired-ready.zip', 'data-expired');
    Storage::disk('local')->put('backups/still-valid.zip', 'data-valid');

    $expiredReady = CompanyBackup::factory()->for($this->company)->create([
        'status' => CompanyBackupStatus::Ready,
        'file_path' => 'backups/expired-ready.zip',
        'file_size_bytes' => 12,
        'sha256' => str_repeat('a', 64),
        'expires_at' => now()->subDay(),
    ]);

    $stillValid = CompanyBackup::factory()->for($this->company)->create([
        'status' => CompanyBackupStatus::Ready,
        'file_path' => 'backups/still-valid.zip',
        'file_size_bytes' => 11,
        'sha256' => str_repeat('b', 64),
        'expires_at' => now()->addDays(6),
    ]);

    $alreadyExpired = CompanyBackup::factory()->for($this->company)->create([
        'status' => CompanyBackupStatus::Expired,
        'file_path' => null,
        'file_size_bytes' => null,
        'sha256' => null,
        'expires_at' => now()->subDays(10),
    ]);

    Artisan::call('backups:prune-expired');

    $expiredReady->refresh();
    expect($expiredReady->status)->toBe(CompanyBackupStatus::Expired)
        ->and($expiredReady->file_path)->toBeNull()
        ->and($expiredReady->file_size_bytes)->toBeNull()
        ->and($expiredReady->sha256)->toBeNull();

    Storage::disk('local')->assertMissing('backups/expired-ready.zip');

    $stillValid->refresh();
    expect($stillValid->status)->toBe(CompanyBackupStatus::Ready)
        ->and($stillValid->file_path)->toBe('backups/still-valid.zip')
        ->and($stillValid->file_size_bytes)->toBe(11);

    Storage::disk('local')->assertExists('backups/still-valid.zip');

    $alreadyExpired->refresh();
    expect($alreadyExpired->status)->toBe(CompanyBackupStatus::Expired)
        ->and($alreadyExpired->file_path)->toBeNull()
        ->and($alreadyExpired->file_size_bytes)->toBeNull();
});

it('reports a summary line including the number pruned and bytes freed', function () {
    Storage::disk('local')->put('backups/sweep-me.zip', str_repeat('x', 100));

    CompanyBackup::factory()->for($this->company)->create([
        'status' => CompanyBackupStatus::Ready,
        'file_path' => 'backups/sweep-me.zip',
        'file_size_bytes' => 100,
        'sha256' => str_repeat('c', 64),
        'expires_at' => now()->subHour(),
    ]);

    Artisan::call('backups:prune-expired');

    $output = Artisan::output();

    expect($output)->toContain('Pruned 1 backup')
        ->and($output)->toContain('100');
});

it('deletes the uploads restores left behind once they are old enough', function (CompanyRestoreStatus $status) {
    config(['backup.restore_upload_retention_days' => 7]);
    $disk = Storage::disk('local');
    $rows = [];

    foreach (['old' => 8, 'recent' => 6] as $name => $daysAgo) {
        $disk->put("restores/{$name}.zip", 'the whole books');
        $rows[$name] = $this->travelTo(now()->subDays($daysAgo), fn () => CompanyRestore::factory()->create([
            'status' => $status,
            'file_path' => "restores/{$name}.zip",
        ]));
    }

    $this->artisan('backups:prune-expired')
        ->expectsOutputToContain('Pruned 1 restore upload(s).')
        ->assertSuccessful();

    expect($disk->exists('restores/old.zip'))->toBeFalse()
        ->and($disk->exists('restores/recent.zip'))->toBeTrue()
        ->and($rows['old']->fresh()->file_path)->toBeNull()
        ->and($rows['recent']->fresh()->file_path)->toBe('restores/recent.zip');
})->with([
    'completed by an older version' => [CompanyRestoreStatus::Completed],
    'failed' => [CompanyRestoreStatus::Failed],
    'never confirmed' => [CompanyRestoreStatus::Ready],
]);

it('keeps track of an upload it could not delete, to try again', function () {
    $restore = CompanyRestore::factory()->create([
        'status' => CompanyRestoreStatus::Failed,
        'file_path' => 'restores/stuck.zip',
    ]);

    $stuck = Mockery::mock(Filesystem::class);
    $stuck->shouldReceive('delete')->once()->andReturnFalse();
    $stuck->shouldReceive('exists')->andReturnTrue();
    Storage::set('local', $stuck);

    $restore->discardUpload();

    expect($restore->fresh()->file_path)->toBe('restores/stuck.zip');
});

it('goes on with the rest when one file cannot be deleted, and tries it again the next day', function (bool $throws) {
    Exceptions::fake();
    config(['filesystems.disks.vault' => ['driver' => 'local', 'root' => storage_path('unused'), 'throw' => $throws]]);
    $vault = RefusingDisk::install('vault', $throws);
    $local = Storage::disk('local');

    foreach (['vault' => $vault, 'local' => $local] as $name => $disk) {
        $disk->put('backups/old.zip', 'data');
        $disk->put('restores/old.zip', 'data');
        $backups[$name] = CompanyBackup::factory()->for($this->company)->create([
            'status' => CompanyBackupStatus::Ready, 'disk' => $name, 'file_path' => 'backups/old.zip', 'file_size_bytes' => 4, 'expires_at' => now()->subDay(),
        ]);
        $uploads[$name] = $this->travelTo(now()->subDays(30), fn () => CompanyRestore::factory()->create([
            'status' => CompanyRestoreStatus::Failed, 'disk' => $name, 'file_path' => 'restores/old.zip',
        ]));
    }

    // Non-zero, so the scheduler alerts the operator.
    $this->artisan('backups:prune-expired')
        ->expectsOutputToContain('vault:backups/old.zip')
        ->expectsOutputToContain('Pruned 1 backup(s); freed 4 bytes.')
        ->expectsOutputToContain('vault:restores/old.zip')
        ->expectsOutputToContain('Pruned 1 restore upload(s).')
        ->assertFailed();

    Exceptions::assertReportedCount(2);

    expect($local->exists('backups/old.zip'))->toBeFalse()
        ->and($local->exists('restores/old.zip'))->toBeFalse()
        // Nobody can download it any more, but the file is not forgotten.
        ->and($backups['vault']->fresh()->status)->toBe(CompanyBackupStatus::Expired)
        ->and($backups['vault']->fresh()->file_path)->toBe('backups/old.zip')
        ->and($uploads['vault']->fresh()->file_path)->toBe('restores/old.zip');

    Storage::set('vault', Storage::build(['driver' => 'local', 'root' => $vault->path('')]));
    $this->artisan('backups:prune-expired')->assertSuccessful();

    expect(Storage::disk('vault')->allFiles())->toBe([])
        ->and($backups['vault']->fresh()->file_path)->toBeNull()
        ->and($uploads['vault']->fresh()->file_path)->toBeNull();
})->with(['a disk that raises (S3)' => [true], 'a disk that answers false (local)' => [false]]);
