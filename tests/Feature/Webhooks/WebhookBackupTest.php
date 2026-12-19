<?php

use App\Actions\Companies\PurgeCompany;
use App\Enums\CompanyRole;
use App\Jobs\DeliverWebhook;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Backup\BackupTableRegistry;
use App\Services\Webhooks\WebhookDeliveries;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Backup\BackupRoundTrip;

/*
|--------------------------------------------------------------------------
| Webhooks and organization backups
|--------------------------------------------------------------------------
| A restored copy of an organization must not start calling the original's
| receivers, least of all with the original's secrets: endpoints and their
| deliveries are left out of the backup.
*/

beforeEach(function () {
    Storage::fake('local');
    Queue::fake([DeliverWebhook::class]);
    fakeWebhookDns();

    $this->owner = User::factory()->create(['email_verified_at' => now()]);
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);

    $this->endpoint = makeWebhookEndpoint($this->company, ['secret' => 'whsec_original']);
    app(WebhookDeliveries::class)->queuePing($this->endpoint);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('lists both webhook tables as excluded from backups, with why', function () {
    $excluded = collect(BackupTableRegistry::excludedTables())->keyBy('table');

    expect($excluded)->toHaveKeys(['webhook_endpoints', 'webhook_deliveries'])
        ->and($excluded['webhook_endpoints']['reason'])->toContain('must not call the original')
        ->and(array_column(BackupTableRegistry::tables(), 'table'))->not->toContain('webhook_endpoints', 'webhook_deliveries');
});

it('leaves endpoints, secrets and deliveries out of the bundle, so a restored copy calls nobody', function () {
    $zipPath = BackupRoundTrip::bundle($this->company);

    $zip = new ZipArchive;
    $zip->open($zipPath);
    $names = [];
    $contents = '';

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
        $contents .= (string) $zip->getFromIndex($i);
    }
    $zip->close();

    expect(implode("\n", $names))->not->toContain('webhook')
        ->and($contents)->not->toContain('whsec_original')
        ->and($contents)->not->toContain('hooks.example.com/lineledger');

    $trace = BackupRoundTrip::restore($zipPath, $this->owner);
    $copy = Company::query()->withoutGlobalScopes()->findOrFail($trace->companyId);

    expect($copy->id)->not->toBe($this->company->id)
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->where('company_id', $copy->id)->count())->toBe(0)
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(1);

    // A change in the copy is nobody's event.
    WebhookDelivery::query()->withoutGlobalScopes()->delete();
    app()->instance('current_company', $copy);
    Contact::create(['display_name' => 'In the copy', 'is_customer' => true]);
    flushWebhookEvents();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('erases an organization\'s endpoints and deliveries when the organization is purged', function () {
    $other = Company::factory()->create();
    $kept = makeWebhookEndpoint($other);

    $this->company->delete();
    app(PurgeCompany::class)->handle(Company::withTrashed()->findOrFail($this->company->id));

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->pluck('id')->all())->toBe([$kept->id])
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(0);
});
