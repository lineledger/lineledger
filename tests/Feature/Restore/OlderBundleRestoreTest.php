<?php

use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Models\Company;
use App\Models\Membership;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Backup\Verification\BackupVerifier;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Backup\BackupRoundTrip;

/*
 * Some migrations corrected the rows organizations already had. A backup made
 * before one of those still holds the old values, so the restore makes the same
 * correction, and leaves a newer backup exactly as it is.
 */

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');

    $this->owner = User::factory()->create();
});

afterEach(fn () => app()->forgetInstance('current_company'));

/**
 * A backup of a new organization as version `$appVersion` wrote it, with its
 * organization row changed by `$change`.
 */
function olderBundleFor(User $owner, Country $country, string $region, string $appVersion, Closure $change): string
{
    $company = Company::factory()->forCountry($country, $region)->create();
    Membership::create(['company_id' => $company->id, 'user_id' => $owner->id, 'role' => CompanyRole::Owner]);

    return BackupRoundTrip::rewrite(BackupRoundTrip::bundle($company), function (string $dir) use ($appVersion, $change): void {
        BackupRoundTrip::editRows($dir, 'companies', $change);

        $manifest = json_decode((string) file_get_contents($dir.'/manifest.json'), true);
        $manifest['app_version'] = $appVersion;
        file_put_contents($dir.'/manifest.json', json_encode($manifest));
    }, rehash: true);
}

it('restores a backup from before 1.2 on the province\'s own time', function (Country $country, string $region, string $appVersion, string $timezone, string $restored) {
    $zip = olderBundleFor($this->owner, $country, $region, $appVersion, fn (array $row): array => [...$row, 'timezone' => $timezone]);

    $trace = BackupRoundTrip::restore($zip, $this->owner);
    $report = app(BackupVerifier::class)->verifyRestored($zip, $trace);

    expect(Company::query()->findOrFail($trace->companyId)->timezone)->toBe($restored)
        ->and($report->passed())->toBeTrue('Restore differs:'.BackupRoundTrip::failures($report));
})->with([
    'BC on the old default' => [Country::Canada, 'BC', '1.1.0', 'America/Los_Angeles', 'America/Vancouver'],
    'Yukon on the old default' => [Country::Canada, 'YT', '1.0.0', 'America/Los_Angeles', 'America/Whitehorse'],
    'BC on a zone its owner chose' => [Country::Canada, 'BC', '1.1.0', 'Asia/Tokyo', 'Asia/Tokyo'],
    'another province' => [Country::Canada, 'AB', '1.1.0', 'America/Los_Angeles', 'America/Los_Angeles'],
    'a US organization' => [Country::UnitedStates, 'WA', '1.1.0', 'America/Los_Angeles', 'America/Los_Angeles'],
    'BC chosen to be on US Pacific since' => [Country::Canada, 'BC', '1.2.0', 'America/Los_Angeles', 'America/Los_Angeles'],
]);

it('gives an organization from before it had a language the one the upgrade gave it', function () {
    config(['app.locale' => 'fr']);

    $zip = olderBundleFor($this->owner, Country::Canada, 'ON', '1.1.0', function (array $row): array {
        unset($row['locale']);

        return $row;
    });

    expect(Company::query()->findOrFail(BackupRoundTrip::restore($zip, $this->owner)->companyId)->locale)->toBe('en');
});

it('marks the card payment methods of a backup from before they were marked', function () {
    $zip = olderBundleFor($this->owner, Country::UnitedStates, 'WA', '1.3.0', fn (array $row): array => $row);
    $unmarked = BackupRoundTrip::rewrite($zip, function (string $dir): void {
        BackupRoundTrip::editRows($dir, 'payment_methods', function (array $row): array {
            unset($row['is_card']);

            return $row;
        });
    }, rehash: true);

    $cards = fn (string $bundle): array => PaymentMethod::query()->withoutGlobalScopes()
        ->where('company_id', BackupRoundTrip::restore($bundle, $this->owner)->companyId)
        ->where('is_card', true)->pluck('name')->all();

    expect($cards($unmarked))->toBe(['Credit card']);

    // Once marked, it's the organization's own choice.
    $switchedOff = BackupRoundTrip::rewrite($zip, function (string $dir): void {
        BackupRoundTrip::editRows($dir, 'payment_methods', fn (array $row): array => [...$row, 'is_card' => false]);
    }, rehash: true);

    expect($cards($switchedOff))->toBe([]);
});
