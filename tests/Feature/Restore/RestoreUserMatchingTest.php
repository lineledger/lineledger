<?php

use App\Enums\CompanyBackupStatus;
use App\Enums\CompanyRestoreStatus;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\CompanyBackup;
use App\Models\CompanyRestore;
use App\Models\Contact;
use App\Models\Membership;
use App\Models\User;
use App\Services\Backup\CompanyExporter;
use App\Services\Restore\CompanyImporter;
use App\Services\Restore\UserRemapBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * backup.restore_user_matching (RESTORE_USER_MATCHING): 'instance' matches a
 * backup's users by email to the person restoring and whoever already shares an
 * organization with them, or to anyone on the server when the operator restores;
 * 'restorer' matches only the person restoring. Nobody else learns from a backup
 * who has an account, or makes them a member of the copy.
 */

beforeEach(function () {
    $this->restorer = User::factory()->create(['email' => 'restorer@example.com']);
    $this->stranger = User::factory()->create(['name' => 'Someone Else', 'email' => 'stranger@example.com']);

    $this->bundleUsers = [
        ['id' => 11, 'email' => 'Restorer@Example.com', 'name' => 'Restorer in the bundle'],
        ['id' => 22, 'email' => 'stranger@example.com', 'name' => 'Typed by an attacker'],
        ['id' => 33, 'email' => 'nobody@example.com', 'name' => 'Nobody'],
    ];
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('matches only people who already share an organization with the person restoring by default', function () {
    expect(config('backup.restore_user_matching'))->toBe('instance');

    $result = (new UserRemapBuilder)->build($this->bundleUsers, $this->restorer);

    // Someone with an account and someone without get the same answer.
    expect($result['map'])->toBe([
        11 => $this->restorer->id,
        22 => $this->restorer->id,
        33 => $this->restorer->id,
    ])->and(array_column($result['matches'], 'match'))->toBe(['email', 'fallback', 'fallback']);

    $shared = Company::factory()->create();
    Membership::create(['company_id' => $shared->id, 'user_id' => $this->restorer->id, 'role' => CompanyRole::Accountant]);
    Membership::create(['company_id' => $shared->id, 'user_id' => $this->stranger->id, 'role' => CompanyRole::Owner]);

    $result = (new UserRemapBuilder)->build($this->bundleUsers, $this->restorer->fresh());
    expect($result['map'][22])->toBe($this->stranger->id)
        ->and($result['map'][33])->toBe($this->restorer->id);

    // A deleted organization is no longer shared.
    $shared->delete();
    expect((new UserRemapBuilder)->build($this->bundleUsers, $this->restorer->fresh())['map'][22])->toBe($this->restorer->id);
});

it('matches anyone on the server when the operator restores', function (bool $siteAdmin, bool $fromConsole) {
    $this->restorer->forceFill(['site_admin' => $siteAdmin])->save();

    $result = (new UserRemapBuilder)->build($this->bundleUsers, $this->restorer, fromConsole: $fromConsole);

    expect($result['map'])->toBe([
        11 => $this->restorer->id,
        22 => $this->stranger->id,
        33 => $this->restorer->id,
    ])->and(array_column($result['matches'], 'match'))->toBe(['email', 'email', 'fallback']);
})->with([
    'a site admin in the app' => [true, false],
    'the command line' => [false, true],
]);

it('matches only the person restoring when set to restorer', function () {
    config(['backup.restore_user_matching' => 'restorer']);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $result = (new UserRemapBuilder)->build($this->bundleUsers, $this->restorer);

    expect($result['map'])->toBe([
        11 => $this->restorer->id,
        22 => $this->restorer->id,
        33 => $this->restorer->id,
    ])->and(array_column($result['matches'], 'match'))->toBe(['email', 'fallback', 'fallback'])
        // Nothing about any other account was looked up.
        ->and(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'users')))->toBe([]);
});

it('never matches someone else in restorer mode, even when the restorer is not in the backup', function () {
    config(['backup.restore_user_matching' => 'restorer']);

    $result = (new UserRemapBuilder)->build([
        ['id' => 5, 'email' => 'stranger@example.com', 'name' => 'Someone Else'],
    ], $this->restorer);

    expect($result['map'])->toBe([5 => $this->restorer->id])
        ->and($result['matches'][0]['match'])->toBe('fallback');
});

it('adds someone else to a restored copy only where the setting and who restores allow it', function (string $mode, bool $fromConsole, bool $stillShared, bool $strangerJoins) {
    config(['backup.restore_user_matching' => $mode]);
    Storage::fake('local');
    Storage::fake('public');

    // A backup in which the stranger was a member, as a crafted one could claim.
    $source = Company::factory()->create(['name' => 'Crafted Ltd']);
    Membership::create(['company_id' => $source->id, 'user_id' => $this->restorer->id, 'role' => CompanyRole::Owner]);
    Membership::create(['company_id' => $source->id, 'user_id' => $this->stranger->id, 'role' => CompanyRole::Accountant]);
    app()->instance('current_company', $source);
    Contact::factory()->customer()->create(['display_name' => 'A customer']);

    $backup = CompanyBackup::create([
        'status' => CompanyBackupStatus::Pending,
        'requested_by_user_id' => $this->restorer->id,
        'app_version' => config('version.app'),
        'schema_version' => config('version.schema'),
    ]);
    app(CompanyExporter::class)->export($backup);
    $backup->refresh();

    if (! $stillShared) {
        Membership::query()->where('company_id', $source->id)->where('user_id', $this->stranger->id)->delete();
    }

    // The restore runs on the queue, where nobody is signed in.
    $restore = CompanyRestore::create([
        'requested_by_user_id' => $this->restorer->id,
        'from_console' => $fromConsole,
        'status' => CompanyRestoreStatus::Pending,
        'file_path' => $backup->file_path,
    ]);

    app()->forgetInstance('current_company');
    app(CompanyImporter::class)->import($restore);
    $restore->refresh();

    $copy = Company::query()->findOrFail($restore->company_id);

    expect($restore->status)->toBe(CompanyRestoreStatus::Completed)
        ->and($copy->members()->whereKey($this->stranger->id)->exists())->toBe($strangerJoins)
        ->and($copy->owner()?->is($this->restorer))->toBeTrue();
})->with([
    'instance, a stranger' => ['instance', false, false, false],
    'instance, a colleague' => ['instance', false, true, true],
    'instance, from the command line' => ['instance', true, false, true],
    'restorer, a colleague' => ['restorer', false, true, false],
    'restorer, from the command line' => ['restorer', true, false, false],
]);
