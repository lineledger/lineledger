<?php

use App\Enums\CompanyRole;
use App\Enums\SecurityEvent;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Access\PermissionResolver;
use App\Services\Security\AccessRevoker;
use App\Services\Webhooks\WebhookDeliveries;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| A webhook endpoint doesn't outlive whoever set it up
|--------------------------------------------------------------------------
| An endpoint is a standing feed of what changes in an organization, to an
| address somebody chose. When that person is removed, has their role
| narrowed or their account disabled, or the API key that registered it is
| revoked or rotated, the endpoint is paused like their API keys are revoked:
| an owner sees why, and can turn it back on as their own.
*/

beforeEach(function () {
    Queue::fake([DeliverWebhook::class]);
    fakeWebhookDns();

    $this->company = Company::factory()->create();
    $this->owner = User::factory()->create(['email_verified_at' => now()]);
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);

    $this->admin = User::factory()->create(['email_verified_at' => now(), 'name' => 'Departing Admin']);
    $this->company->members()->attach($this->admin, ['role' => CompanyRole::Admin->value]);

    $this->theirs = makeWebhookEndpoint($this->company, ['created_by_user_id' => $this->admin->id, 'url' => 'https://hooks.example.com/admin']);
    $this->owners = makeWebhookEndpoint($this->company, ['created_by_user_id' => $this->owner->id, 'url' => 'https://hooks.example.com/owner']);

    // Something still waiting to go to each.
    app(WebhookDeliveries::class)->queuePing($this->theirs);
    app(WebhookDeliveries::class)->queuePing($this->owners);
    $this->waiting = fn (WebhookEndpoint $endpoint): WebhookDelivery => WebhookDelivery::query()->withoutGlobalScopes()->where('webhook_endpoint_id', $endpoint->id)->sole();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('pauses the endpoints a member set up on each of the three teardown paths', function (Closure $teardown, string $reason) {
    $teardown(app(AccessRevoker::class), $this->admin, $this->company);

    $theirs = $this->theirs->refresh();

    expect($theirs->status)->toBe(WebhookEndpointStatus::Paused)
        ->and($theirs->paused_reason)->toBe($reason)
        // A change to the record: an API client syncing endpoints sees it.
        ->and($theirs->row_version)->toBe(2)
        ->and(($this->waiting)($theirs)->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and(($this->waiting)($theirs)->error)->toBe($reason)
        // Somebody else's endpoint is left alone.
        ->and($this->owners->refresh()->status)->toBe(WebhookEndpointStatus::Active)
        ->and(($this->waiting)($this->owners)->status)->toBe(WebhookDeliveryStatus::Pending);

    $log = SecurityLog::query()->where('event', SecurityEvent::WebhookEndpointUpdated->value)->sole();

    expect($log->company_id)->toBe($this->company->id)
        ->and($log->user_id)->toBeNull()
        ->and($log->metadata)->toMatchArray([
            'webhook_endpoint_id' => $theirs->id, 'host' => 'hooks.example.com', 'via' => 'system',
            'status_from' => 'active', 'status_to' => 'paused', 'reason' => $reason,
        ]);

    // Nothing more goes to it.
    WebhookDelivery::query()->withoutGlobalScopes()->delete();
    app(PermissionResolver::class)->flush();
    Contact::query()->withoutGlobalScopes()->create(['company_id' => $this->company->id, 'display_name' => 'Afterwards', 'is_customer' => true]);
    flushWebhookEvents();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->pluck('webhook_endpoint_id')->all())->toBe([$this->owners->id]);
})->with([
    'removed from the organization' => [
        fn (AccessRevoker $revoker, User $user, Company $company) => $revoker->revokeForRemoval($user, $company),
        'The person who set this endpoint up is no longer a member of this organization.',
    ],
    'role narrowed' => [
        fn (AccessRevoker $revoker, User $user, Company $company) => $revoker->revokeForDowngrade($user, $company),
        'The role of the person who set this endpoint up was changed.',
    ],
    'account disabled' => [
        fn (AccessRevoker $revoker, User $user) => $revoker->revokeForAccountDisabled($user),
        'The account of the person who set this endpoint up was disabled.',
    ],
    'account deleted' => [
        fn (AccessRevoker $revoker, User $user) => $revoker->revokeForAccountDeleted($user),
        'The account of the person who set this endpoint up was disabled.',
    ],
]);

it('pauses only that organization\'s endpoints when a member is removed, and every organization\'s when the account is disabled', function () {
    $elsewhere = Company::factory()->create();
    $elsewhere->members()->attach($this->admin, ['role' => CompanyRole::Owner->value]);
    $other = makeWebhookEndpoint($elsewhere, ['created_by_user_id' => $this->admin->id]);

    app(AccessRevoker::class)->revokeForRemoval($this->admin, $this->company);

    expect($this->theirs->refresh()->status)->toBe(WebhookEndpointStatus::Paused)
        ->and($other->refresh()->status)->toBe(WebhookEndpointStatus::Active);

    app(AccessRevoker::class)->revokeForAccountDisabled($this->admin);

    expect($other->refresh()->status)->toBe(WebhookEndpointStatus::Paused);
});

it('leaves alone an endpoint someone else has since pointed at their own address', function () {
    // The owner changes where the admin's endpoint goes: it is the owner's now.
    Livewire::actingAs($this->owner)
        ->test('pages::settings.webhooks', ['company' => $this->company])
        ->call('openEdit', $this->theirs->id)
        ->set('url', 'https://hooks.example.com/owner-took-over')
        ->call('save')
        ->assertHasNoErrors();

    $theirs = $this->theirs->refresh();

    expect($theirs->created_by_user_id)->toBe($this->owner->id)
        ->and($theirs->updated_by_user_id)->toBe($this->owner->id);

    app(AccessRevoker::class)->revokeForRemoval($this->admin, $this->company);

    expect($theirs->refresh()->status)->toBe(WebhookEndpointStatus::Active);
});

it('still pauses an endpoint the departing member set up when someone else only edited its description', function () {
    Livewire::actingAs($this->owner)
        ->test('pages::settings.webhooks', ['company' => $this->company])
        ->call('openEdit', $this->theirs->id)
        ->set('description', 'Renamed by the owner')
        ->call('save')
        ->assertHasNoErrors();

    $theirs = $this->theirs->refresh();

    // Who last changed it is on record; who answers for it hasn't moved,
    // because the address it sends to is still the one the admin chose.
    expect($theirs->updated_by_user_id)->toBe($this->owner->id)
        ->and($theirs->created_by_user_id)->toBe($this->admin->id);

    app(AccessRevoker::class)->revokeForRemoval($this->admin, $this->company);

    expect($theirs->refresh()->status)->toBe(WebhookEndpointStatus::Paused);
});

it('lets an owner turn a paused endpoint back on, which makes it theirs', function () {
    app(AccessRevoker::class)->revokeForRemoval($this->admin, $this->company);
    $this->company->members()->detach($this->admin);
    session(['auth.password_confirmed_at' => time()]);

    $this->actingAs($this->owner)
        ->get(route('settings.webhooks', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSeeHtml('data-test="webhook-paused-reason"')
        ->assertSee('The person who set this endpoint up is no longer a member of this organization.');

    Livewire::actingAs($this->owner)
        ->test('pages::settings.webhooks', ['company' => $this->company])
        ->call('resume', $this->theirs->id)
        ->assertDontSeeHtml('data-test="webhook-paused-reason"');

    $theirs = $this->theirs->refresh();

    expect($theirs->status)->toBe(WebhookEndpointStatus::Active)
        ->and($theirs->paused_reason)->toBeNull()
        ->and($theirs->created_by_user_id)->toBe($this->owner->id);

    // And it is told about changes again, as the owner may see them.
    WebhookDelivery::query()->withoutGlobalScopes()->delete();
    app(PermissionResolver::class)->flush();
    Contact::query()->withoutGlobalScopes()->create(['company_id' => $this->company->id, 'display_name' => 'Back on', 'is_customer' => true]);
    flushWebhookEvents();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->where('webhook_endpoint_id', $theirs->id)->pluck('event_type')->all())->toBe(['customers.created']);
});

// ---- API keys ---------------------------------------------------------------------

it('pauses the endpoints an API key registered when the key is revoked or rotated', function (string $method) {
    $this->owner->switchCompany($this->company);
    ['key' => $key, 'plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Shop plug-in', $this->owner->id);

    $registered = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/plug-in'], ['Authorization' => "Bearer {$plain}"])->assertCreated()->json('data');
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');

    $endpoint = WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($registered['id']);

    // Who registered it, and with which key, is on the record.
    expect($endpoint->created_by_api_key_id)->toBe($key->id)
        ->and($endpoint->created_by_user_id)->toBe($this->owner->id)
        ->and($endpoint->updated_by_api_key_id)->toBe($key->id)
        ->and($endpoint->updated_by_user_id)->toBe($this->owner->id);

    Livewire::actingAs($this->owner)->test('pages::settings.api-keys')->call($method, $key->id);

    $endpoint->refresh();

    expect($key->refresh()->revoked_at)->not->toBeNull()
        ->and($endpoint->status)->toBe(WebhookEndpointStatus::Paused)
        ->and($endpoint->paused_reason)->toBe('The API key that registered this endpoint was revoked or replaced.')
        // The owner's own endpoints, made in the web app, are not the key's.
        ->and($this->owners->refresh()->status)->toBe(WebhookEndpointStatus::Active)
        ->and($this->theirs->refresh()->status)->toBe(WebhookEndpointStatus::Active);

    expect(SecurityLog::query()->where('event', SecurityEvent::WebhookEndpointUpdated->value)->sole()->metadata)
        ->toMatchArray(['webhook_endpoint_id' => $endpoint->id, 'status_to' => 'paused', 'via' => 'system']);
})->with(['revoke', 'rotate']);

it('pauses an endpoint registered by one of a member\'s keys when their access is torn down', function () {
    ['key' => $key, 'plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Admin integration', $this->admin->id);

    $registered = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/admin-key'], ['Authorization' => "Bearer {$plain}"])->assertCreated()->json('data');
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');

    app(AccessRevoker::class)->revokeForDowngrade($this->admin, $this->company);

    expect($key->refresh()->revoked_at)->not->toBeNull()
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($registered['id'])->status)->toBe(WebhookEndpointStatus::Paused);
});

it('stops answering for an endpoint the key registered once a person re-points it in the web app', function () {
    ['key' => $key, 'plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Shop plug-in', $this->owner->id);
    $registered = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/plug-in'], ['Authorization' => "Bearer {$plain}"])->assertCreated()->json('data');
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');

    Livewire::actingAs($this->owner)
        ->test('pages::settings.webhooks', ['company' => $this->company])
        ->call('openEdit', $registered['id'])
        ->set('url', 'https://hooks.example.com/moved')
        ->call('save')
        ->assertHasNoErrors();

    $endpoint = WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($registered['id']);

    expect($endpoint->created_by_api_key_id)->toBeNull()
        ->and($endpoint->created_by_user_id)->toBe($this->owner->id);

    $key->revoke();

    expect($endpoint->refresh()->status)->toBe(WebhookEndpointStatus::Active);
});
