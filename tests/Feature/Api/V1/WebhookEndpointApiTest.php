<?php

use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\ApiAbility;
use App\Enums\CompanyRole;
use App\Enums\PermissionAction;
use App\Enums\SecurityEvent;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Models\Account;
use App\Models\ApiIdempotencyKey;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Access\Grant;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| /api/v1/webhook-endpoints
|--------------------------------------------------------------------------
| An integration registers its own endpoint with its API key. Every request
| and response here is checked against the OpenAPI spec (tests/Pest.php).
*/

beforeEach(function () {
    Http::preventStrayRequests();
    $this->answer = 200;
    Http::fake(['hooks.example.com/*' => fn () => Http::response('', $this->answer)]);
    fakeWebhookDns(['internal.example.com' => ['10.0.0.8']]);

    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain, 'key' => $this->key] = CompanyApiKey::mint($this->company, 'Shop plug-in', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * A bearer header for a key of test()->company with the given scopes, made by
 * the owner unless told otherwise.
 *
 * @param  list<string>  $abilities
 * @return array<string, string>
 */
function webhookKeyHeader(array $abilities = [], ?int $userId = null): array
{
    return webhookKeyWithHeader($abilities, $userId)[1];
}

/**
 * The same key and its header, for a test that also needs an endpoint the key
 * registered.
 *
 * @param  list<string>  $abilities
 * @return array{0: CompanyApiKey, 1: array<string, string>}
 */
function webhookKeyWithHeader(array $abilities = [], ?int $userId = null): array
{
    ['plaintext' => $plain, 'key' => $key] = CompanyApiKey::mint(test()->company, 'Scoped', $userId ?? test()->owner->id, $abilities);

    return [$key, ['Authorization' => "Bearer {$plain}"]];
}

/**
 * An endpoint registered with an API key (test()->key unless told otherwise):
 * the only kind that key can reach.
 *
 * @param  array<string, mixed>  $attributes
 */
function registeredWebhookEndpoint(array $attributes = [], ?CompanyApiKey $key = null): WebhookEndpoint
{
    $key ??= test()->key;

    return makeWebhookEndpoint(test()->company, $attributes + ['created_by_user_id' => $key->created_by_user_id, 'created_by_api_key_id' => $key->id]);
}

// ---- create ---------------------------------------------------------------------

it('registers an endpoint and shows its secret once', function () {
    $created = $this->postJson('/api/v1/webhook-endpoints', [
        'url' => 'https://hooks.example.com/lineledger',
        'description' => 'Online store',
        'events' => ['invoices.*', 'customers.updated'],
    ], $this->h)->assertCreated();

    $data = $created->json('data');

    expect($data['secret'])->toStartWith('whsec_')->toHaveLength(46)
        ->and($data)->toMatchArray([
            'url' => 'https://hooks.example.com/lineledger',
            'description' => 'Online store',
            'events' => ['invoices.*', 'customers.updated'],
            'status' => 'active',
            'consecutive_failures' => 0,
            'row_version' => 1,
        ])
        ->and($created->headers->get('ETag'))->toBe('"1"');

    $endpoint = WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($data['id']);

    expect($endpoint->company_id)->toBe($this->company->id)
        ->and($endpoint->created_by_user_id)->toBe($this->owner->id)
        ->and($endpoint->secret)->toBe($data['secret'])
        // Encrypted at rest.
        ->and(DB::table('webhook_endpoints')->where('id', $endpoint->id)->value('secret'))->not->toContain('whsec_');

    // Never again: not on show, not in the list, not on update.
    expect($this->getJson("/api/v1/webhook-endpoints/{$data['id']}", $this->h)->assertOk()->json('data'))->not->toHaveKey('secret')
        ->and($this->getJson('/api/v1/webhook-endpoints', $this->h)->assertOk()->json('data.0'))->not->toHaveKey('secret')
        ->and($this->patchJson("/api/v1/webhook-endpoints/{$data['id']}", ['description' => 'Shop'], $this->h)->assertOk()->json('data'))->not->toHaveKey('secret');

    $log = SecurityLog::query()->where('event', SecurityEvent::WebhookEndpointCreated->value)->sole();

    expect($log->company_id)->toBe($this->company->id)
        ->and($log->user_id)->toBe($this->owner->id)
        ->and($log->metadata)->toMatchArray(['webhook_endpoint_id' => $endpoint->id, 'host' => 'hooks.example.com', 'via' => 'api', 'api_key_id' => $this->key->id])
        ->and(json_encode($log->metadata))->not->toContain('whsec_');
});

it('subscribes a new endpoint to everything unless told otherwise, and can create it paused', function () {
    $all = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/a'], $this->h)->assertCreated()->json('data');
    $paused = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/b', 'status' => 'paused', 'events' => ['*', 'invoices.created']], $this->h)->assertCreated()->json('data');

    expect($all['events'])->toBe(['*'])->and($all['status'])->toBe('active')
        ->and($paused['events'])->toBe(['*'])->and($paused['status'])->toBe('paused');
});

it('refuses an address the server must not call', function (string $url, string $message) {
    $this->postJson('/api/v1/webhook-endpoints', ['url' => $url], $this->h)
        ->assertStatus(422)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::ValidationFailed))
        ->assertJsonPath('errors.url.0', $message);

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(0);
})->with([
    'http' => ['http://hooks.example.com/in', 'The address must start with https://.'],
    'loopback' => ['https://127.0.0.1/in', 'Webhooks can\'t be sent to 127.0.0.1. Enter an address that can be reached on the public internet.'],
    'the metadata service' => ['https://169.254.169.254/latest/meta-data/', 'Webhooks can\'t be sent to 169.254.169.254. Enter an address that can be reached on the public internet.'],
    'IPv6 loopback' => ['https://[::1]/in', 'Webhooks can\'t be sent to ::1. Enter an address that can be reached on the public internet.'],
    'a name on the private network' => ['https://internal.example.com/in', 'Webhooks can\'t be sent to internal.example.com. Enter an address that can be reached on the public internet.'],
    // The same words as for a name on the inside, so the answer maps nothing.
    'a name that does not resolve' => ['https://nowhere.example.com/in', 'Webhooks can\'t be sent to nowhere.example.com. Enter an address that can be reached on the public internet.'],
    'a host with a dot at the end' => ['https://hooks.example.com./in', 'Enter a full web address, such as https://example.com/webhooks.'],
    'credentials' => ['https://user:pw@hooks.example.com/in', 'Leave the user name and password out of the address.'],
    'this site itself' => ['https://localhost/api/v1/invoices', 'That is this site\'s own address. Enter the address of the system that should receive the events.'],
    'not an address' => ['hooks', 'Enter a full web address, such as https://example.com/webhooks.'],
]);

it('stores and returns the address in the form it is called', function () {
    $created = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'HTTPS://HOOKS.Example.com:443/In?Token=AbC#fragment'], $this->h)->assertCreated()->json('data');

    expect($created['url'])->toBe('https://hooks.example.com/In?Token=AbC')
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($created['id'])->url)->toBe('https://hooks.example.com/In?Token=AbC');

    $moved = $this->patchJson("/api/v1/webhook-endpoints/{$created['id']}", ['url' => 'https://HOOKS.example.com:8443/Moved'], $this->h)->assertOk()->json('data');

    expect($moved['url'])->toBe('https://hooks.example.com:8443/Moved');

    $this->patchJson("/api/v1/webhook-endpoints/{$created['id']}", ['url' => 'https://hooks.example.com.:8443/Moved'], $this->h)->assertStatus(422);

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($created['id'])->url)->toBe('https://hooks.example.com:8443/Moved');
});

it('refuses an event that doesn\'t exist', function (array $events) {
    $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/in', 'events' => $events], $this->h)
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['events']]);
})->with([
    'an unknown resource' => [['widgets.created']],
    'an unknown kind' => [['invoices.voided']],
    'the webhook endpoints themselves' => [['webhook-endpoints.updated']],
    'ping' => [['ping']],
    'no events at all' => [[]],
]);

it('stops at the organization\'s limit of endpoints', function () {
    config(['webhooks.max_endpoints' => 2]);

    $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/1'], $this->h)->assertCreated();
    $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/2'], $this->h)->assertCreated();

    $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/3'], $this->h)
        ->assertStatus(422)
        ->assertJsonPath('errors.url.0', 'This organization already has 2 webhook endpoints, the most it can have. Delete one you no longer use first.');

    // Another organization has its own allowance.
    app()->forgetInstance('current_company');
    $other = Company::factory()->create();
    ['plaintext' => $otherKey] = CompanyApiKey::mint($other, 'Other');
    $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/other'], ['Authorization' => "Bearer {$otherKey}"])->assertCreated();
});

it('needs the owner\'s two-factor authentication where the installation keeps API access behind it', function () {
    config(['security.two_factor_required_for' => ['api']]);

    $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/in'], $this->h)
        ->assertStatus(422)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::TwoFactorRequired));

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(0);

    $this->owner->forceFill([
        'two_factor_secret' => encrypt('secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $created = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/in'], $this->h)->assertCreated()->json('data');

    // Rotating is behind the same rule. So is pointing the endpoint somewhere
    // else, or turning it on: each is as good as creating one.
    $this->owner->forceFill(['two_factor_confirmed_at' => null])->save();
    $this->postJson("/api/v1/webhook-endpoints/{$created['id']}/rotate", [], $this->h)
        ->assertStatus(422)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::TwoFactorRequired));
    $this->patchJson("/api/v1/webhook-endpoints/{$created['id']}", ['url' => 'https://hooks.example.com/somewhere-else'], $this->h)
        ->assertStatus(422)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::TwoFactorRequired));

    // Pausing, and changes that send nothing anywhere new, are not.
    $this->patchJson("/api/v1/webhook-endpoints/{$created['id']}", ['status' => 'paused', 'description' => 'Parked'], $this->h)->assertOk();
    $this->patchJson("/api/v1/webhook-endpoints/{$created['id']}", ['url' => 'https://hooks.example.com/in'], $this->h)->assertOk();

    $this->patchJson("/api/v1/webhook-endpoints/{$created['id']}", ['status' => 'active'], $this->h)
        ->assertStatus(422)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::TwoFactorRequired));

    $endpoint = WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($created['id']);

    expect($endpoint->url)->toBe('https://hooks.example.com/in')
        ->and($endpoint->status)->toBe(WebhookEndpointStatus::Paused);
});

it('keeps the replay of a create or rotate encrypted, and still returns the secret to a retry', function () {
    $headers = $this->h + ['Idempotency-Key' => 'create-endpoint-1'];
    $body = ['url' => 'https://hooks.example.com/in'];

    $first = $this->postJson('/api/v1/webhook-endpoints', $body, $headers)->assertCreated();
    $secret = $first->json('data.secret');

    $stored = ApiIdempotencyKey::query()->withoutGlobalScopes()->where('key', 'create-endpoint-1')->sole();

    expect($stored->response_body)->toStartWith('sealed:')->not->toContain($secret)->not->toContain('whsec_');

    $replay = $this->postJson('/api/v1/webhook-endpoints', $body, $headers)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect($replay->json('data.secret'))->toBe($secret)
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(1);

    // An ordinary response is stored as it always was.
    $this->postJson('/api/v1/payment-terms', ['name' => 'Net 45', 'days' => 45], $this->h + ['Idempotency-Key' => 'term-1'])->assertCreated();
    expect(ApiIdempotencyKey::query()->withoutGlobalScopes()->where('key', 'term-1')->sole()->response_body)->toStartWith('{"data"');

    $rotated = $this->postJson("/api/v1/webhook-endpoints/{$first->json('data.id')}/rotate", [], $this->h + ['Idempotency-Key' => 'rotate-1'])->assertOk();

    expect(ApiIdempotencyKey::query()->withoutGlobalScopes()->where('key', 'rotate-1')->sole()->response_body)->toStartWith('sealed:')
        ->and($this->postJson("/api/v1/webhook-endpoints/{$first->json('data.id')}/rotate", [], $this->h + ['Idempotency-Key' => 'rotate-1'])->assertOk()->json('data.secret'))
        ->toBe($rotated->json('data.secret'));
});

// ---- read, update, delete ---------------------------------------------------------

it('lists, filters and syncs endpoints like any other resource', function () {
    $active = registeredWebhookEndpoint(['description' => 'Shop']);
    $paused = registeredWebhookEndpoint(['url' => 'https://hooks.example.com/crm', 'description' => 'CRM', 'status' => 'paused']);
    makeWebhookEndpoint(Company::factory()->create());

    $list = $this->getJson('/api/v1/webhook-endpoints', $this->h)->assertOk();

    expect(array_column($list->json('data'), 'id'))->toBe([$paused->id, $active->id])
        ->and($list->json('meta.total'))->toBe(2)
        ->and(array_column($this->getJson('/api/v1/webhook-endpoints?status=paused', $this->h)->json('data'), 'id'))->toBe([$paused->id])
        ->and(array_column($this->getJson('/api/v1/webhook-endpoints?search=crm', $this->h)->json('data'), 'id'))->toBe([$paused->id])
        ->and(array_column($this->getJson('/api/v1/webhook-endpoints?sort=id&direction=asc', $this->h)->json('data'), 'id'))->toBe([$active->id, $paused->id])
        ->and($this->getJson('/api/v1/webhook-endpoints?updated_since=1970-01-01', $this->h)->assertOk()->json('meta'))->toHaveKey('next_cursor');
});

it('doesn\'t list an endpoint as changed because something was delivered to it', function () {
    $this->travelTo('2026-12-19 10:00:00');
    $endpoint = registeredWebhookEndpoint();

    $this->travelTo('2026-12-19 12:00:00');
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $this->h)->assertStatus(202)->assertJsonPath('data.status', 'succeeded');

    // updated_at moves with row_version, and a delivery result moves neither.
    expect($this->getJson('/api/v1/webhook-endpoints?updated_since=2026-12-19T11:59:00Z', $this->h)->assertOk()->json('data'))->toBe([])
        ->and($this->getJson("/api/v1/webhook-endpoints/{$endpoint->id}", $this->h)->json('data'))
        ->toMatchArray(['row_version' => 1, 'updated_at' => '2026-12-19T10:00:00+00:00', 'last_success_at' => '2026-12-19T12:00:00+00:00']);

    // A real change does move it.
    $this->travelTo('2026-12-19 13:00:00');
    $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['description' => 'Shop'], $this->h)->assertOk();

    expect(array_column($this->getJson('/api/v1/webhook-endpoints?updated_since=2026-12-19T11:59:00Z', $this->h)->json('data'), 'id'))->toBe([$endpoint->id]);
});

it('updates only what is sent, and moves the version', function () {
    $endpoint = registeredWebhookEndpoint(['description' => 'Shop', 'events' => ['invoices.*']]);

    $updated = $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['events' => ['bills.created', 'bills.created']], $this->h)->assertOk()->json('data');

    expect($updated)->toMatchArray(['url' => 'https://hooks.example.com/lineledger', 'description' => 'Shop', 'events' => ['bills.created'], 'row_version' => 2]);

    // The same values again change nothing.
    expect($this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['events' => ['bills.created']], $this->h)->assertOk()->json('data.row_version'))->toBe(2);

    $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['url' => 'https://10.0.0.1/in'], $this->h)->assertStatus(422)->assertJsonStructure(['errors' => ['url']]);
    $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['status' => 'disabled'], $this->h)->assertStatus(422)->assertJsonStructure(['errors' => ['status']]);

    expect($endpoint->refresh()->url)->toBe('https://hooks.example.com/lineledger')
        ->and(SecurityLog::query()->where('event', SecurityEvent::WebhookEndpointUpdated->value)->count())->toBe(1);
});

it('pauses and resumes an endpoint, dropping what was waiting', function () {
    $endpoint = registeredWebhookEndpoint();
    $waiting = WebhookDelivery::query()->create([
        'company_id' => $this->company->id, 'webhook_endpoint_id' => $endpoint->id, 'event_id' => 'evt_waiting', 'event_type' => 'invoices.updated',
        'payload' => '{}', 'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now()->addMinutes(5),
    ]);

    $paused = $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['status' => 'paused'], $this->h)->assertOk()->json('data');

    expect($paused['status'])->toBe('paused')
        ->and($waiting->refresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($waiting->error)->toBe('The endpoint was paused before this could be sent.')
        ->and($waiting->next_attempt_at)->toBeNull();

    expect($this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['status' => 'active'], $this->h)->assertOk()->json('data.status'))->toBe('active');
});

it('re-enables a disabled endpoint and starts its count again', function () {
    $endpoint = registeredWebhookEndpoint([
        'status' => 'disabled', 'disabled_at' => now(), 'consecutive_failures' => 20, 'failing_since' => now()->subDays(2), 'last_failure_reason' => 'The address answered 500.',
    ]);

    $enabled = $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['status' => 'active'], $this->h)->assertOk()->json('data');

    expect($enabled)->toMatchArray(['status' => 'active', 'consecutive_failures' => 0, 'failing_since' => null, 'disabled_at' => null, 'paused_reason' => null])
        ->and($enabled['row_version'])->toBe(2);

    $log = SecurityLog::query()->where('event', SecurityEvent::WebhookEndpointUpdated->value)->sole();
    expect($log->metadata)->toMatchArray(['status_from' => 'disabled', 'status_to' => 'active']);
});

it('honours If-Match on update, delete and the actions', function () {
    $endpoint = registeredWebhookEndpoint();
    $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['description' => 'Moved on'], $this->h)->assertOk();

    $stale = $this->h + ['If-Match' => '"1"'];

    $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['description' => 'Stale'], $stale)->assertStatus(412)->assertHeader('ETag', '"2"');
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/rotate", [], $stale)->assertStatus(412);
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $stale)->assertStatus(412);
    $this->deleteJson("/api/v1/webhook-endpoints/{$endpoint->id}", [], $stale)->assertStatus(412);

    expect($endpoint->refresh()->description)->toBe('Moved on');

    $this->deleteJson("/api/v1/webhook-endpoints/{$endpoint->id}", [], $this->h + ['If-Match' => '"2"'])->assertNoContent();
});

it('deletes an endpoint with its deliveries and lists it in the deletions feed', function () {
    $endpoint = registeredWebhookEndpoint();
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $this->h)->assertStatus(202);

    $this->deleteJson("/api/v1/webhook-endpoints/{$endpoint->id}", [], $this->h)->assertNoContent();

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(SecurityLog::query()->where('event', SecurityEvent::WebhookEndpointDeleted->value)->count())->toBe(1);

    $this->getJson("/api/v1/webhook-endpoints/{$endpoint->id}", $this->h)->assertNotFound();

    expect($this->getJson('/api/v1/deletions', $this->h)->assertOk()->json('data'))->toHaveCount(1)
        ->and($this->getJson('/api/v1/deletions', $this->h)->json('data.0'))->toMatchArray(['resource' => 'webhook-endpoints', 'id' => $endpoint->id]);

    // A key that can't read webhook endpoints doesn't learn of the deletion.
    expect($this->getJson('/api/v1/deletions', webhookKeyHeader(['sales:read']))->assertOk()->json('data'))->toBe([]);
});

// ---- ping, rotate, deliveries -----------------------------------------------------

it('queues a ping and reports it in the delivery log', function () {
    $endpoint = registeredWebhookEndpoint(['events' => ['invoices.created']]);

    $ping = $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $this->h)->assertStatus(202)->json('data');

    expect($ping)->toMatchArray(['webhook_endpoint_id' => $endpoint->id, 'event_type' => 'ping', 'status' => 'succeeded', 'attempts' => 1, 'response_status' => 200])
        ->and($ping['payload'])->toMatchArray(['id' => $ping['event_id'], 'type' => 'ping', 'data' => ['webhook_endpoint_id' => $endpoint->id]]);

    Http::assertSent(fn ($request) => $request->header('LineLedger-Event')[0] === 'ping' && $request->header('LineLedger-Delivery')[0] === (string) $ping['id']);

    $log = $this->getJson("/api/v1/webhook-endpoints/{$endpoint->id}/deliveries", $this->h)->assertOk();

    expect($log->json('data'))->toHaveCount(1)
        ->and($log->json('data.0.id'))->toBe($ping['id'])
        ->and($log->json('meta.total'))->toBe(1);
});

it('sends a ping once: a failure isn\'t retried and doesn\'t count against the endpoint', function () {
    $this->answer = 500;
    $endpoint = registeredWebhookEndpoint();

    $ping = $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $this->h)->assertStatus(202)->json('data');

    expect($ping)->toMatchArray(['status' => 'failed', 'attempts' => 1, 'response_status' => 500, 'error' => 'The address answered 500.', 'next_attempt_at' => null])
        ->and($endpoint->refresh()->consecutive_failures)->toBe(0);
});

it('refuses to ping an endpoint that isn\'t active', function (string $status) {
    $endpoint = registeredWebhookEndpoint(['status' => $status]);

    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $this->h)
        ->assertStatus(409)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::InvalidState));

    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(0);
    Http::assertNothingSent();
})->with(['paused', 'disabled']);

it('rotates the secret, returning the new one once', function () {
    $endpoint = registeredWebhookEndpoint(['secret' => 'whsec_old']);

    $rotated = $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/rotate", [], $this->h)->assertOk()->json('data');

    expect($rotated['secret'])->toStartWith('whsec_')->not->toBe('whsec_old')
        ->and($rotated['row_version'])->toBe(2)
        ->and($endpoint->refresh()->secret)->toBe($rotated['secret'])
        ->and($this->getJson("/api/v1/webhook-endpoints/{$endpoint->id}", $this->h)->json('data'))->not->toHaveKey('secret')
        ->and(SecurityLog::query()->where('event', SecurityEvent::WebhookEndpointSecretRotated->value)->count())->toBe(1);

    // The next delivery is signed with the new secret.
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $this->h)->assertStatus(202);

    Http::assertSent(function ($request) use ($rotated) {
        [$t, $v1] = explode(',', $request->header('LineLedger-Signature')[0]);

        return hash_equals(hash_hmac('sha256', substr($t, 2).'.'.$request->body(), $rotated['secret']), substr($v1, 3));
    });
});

it('pages the delivery log, newest first', function () {
    $endpoint = registeredWebhookEndpoint();

    foreach (range(1, 3) as $n) {
        $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $this->h)->assertStatus(202);
    }

    $page = $this->getJson("/api/v1/webhook-endpoints/{$endpoint->id}/deliveries?per_page=2", $this->h)->assertOk();
    $ids = array_column($page->json('data'), 'id');

    expect($ids)->toHaveCount(2)
        ->and($ids[0])->toBeGreaterThan($ids[1])
        ->and($page->json('meta.total'))->toBe(3)
        ->and($page->json('links.next'))->toContain('page=2');
});

// ---- scopes, roles and tenants ------------------------------------------------------

it('needs the webhook-endpoints scope by name, to read and to write', function () {
    $body = ['url' => 'https://hooks.example.com/new'];

    $none = webhookKeyHeader(['sales:write', 'reports:read']);
    $this->getJson('/api/v1/webhook-endpoints', $none)->assertForbidden()->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::InsufficientScope));
    $this->postJson('/api/v1/webhook-endpoints', $body, $none)->assertForbidden();
    $this->getJson('/api/v1/webhook-endpoints/1/deliveries', $none)->assertForbidden();

    [$readKey, $read] = webhookKeyWithHeader(['webhook-endpoints:read']);
    $endpoint = registeredWebhookEndpoint([], $readKey);
    $this->getJson('/api/v1/webhook-endpoints', $read)->assertOk();
    $this->getJson("/api/v1/webhook-endpoints/{$endpoint->id}/deliveries", $read)->assertOk();
    $this->postJson('/api/v1/webhook-endpoints', $body, $read)->assertForbidden();
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $read)->assertForbidden();
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/rotate", [], $read)->assertForbidden();
    $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['status' => 'paused'], $read)->assertForbidden();
    $this->deleteJson("/api/v1/webhook-endpoints/{$endpoint->id}", [], $read)->assertForbidden();

    $this->postJson('/api/v1/webhook-endpoints', $body, webhookKeyHeader(['webhook-endpoints:write']))->assertCreated();
});

it('is not covered by settings, or by every domain scope together, as other settings are', function () {
    // A settings key from before there were webhooks, made for payment terms.
    [$settingsKey, $settings] = webhookKeyWithHeader(['settings:write']);
    $endpoint = registeredWebhookEndpoint([], $settingsKey);

    $this->postJson('/api/v1/payment-terms', ['name' => 'Net 45', 'days' => 45], $settings)->assertCreated();

    foreach ([$settings, webhookKeyHeader(ApiAbility::values())] as $h) {
        $this->getJson('/api/v1/webhook-endpoints', $h)->assertForbidden()->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::InsufficientScope));
        $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/new'], $h)->assertForbidden();
        $this->getJson("/api/v1/webhook-endpoints/{$endpoint->id}", $h)->assertForbidden();
        $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/rotate", [], $h)->assertForbidden();

        // GET /me says the same.
        $access = $this->getJson('/api/v1/me', $h)->assertOk()->json('data.access');
        expect($access['webhook-endpoints'])->toBe(['read' => false, 'create' => false, 'update' => false, 'delete' => false])
            ->and($access['payment-terms'])->toBe(['read' => true, 'create' => true, 'update' => true, 'delete' => true]);
    }

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('lets a key reach only the endpoints it registered itself', function () {
    $mine = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/mine'], $this->h)->assertCreated()->json('data');

    // Another app's, registered with a key the same person made, and one a
    // member set up in the web app.
    [$otherKey, $other] = webhookKeyWithHeader();
    $others = [
        registeredWebhookEndpoint(['url' => 'https://hooks.example.com/other-app?token=s3cret', 'secret' => 'whsec_other'], $otherKey),
        makeWebhookEndpoint($this->company, ['url' => 'https://hooks.example.com/by-hand', 'secret' => 'whsec_hand']),
    ];

    $list = $this->getJson('/api/v1/webhook-endpoints', $this->h)->assertOk();
    expect(array_column($list->json('data'), 'id'))->toBe([$mine['id']])
        ->and($list->json('meta.total'))->toBe(1)
        ->and($list->getContent())->not->toContain('other-app')->not->toContain('by-hand')
        ->and($this->getJson('/api/v1/webhook-endpoints?updated_since=1970-01-01', $this->h)->assertOk()->json('data'))->toHaveCount(1)
        ->and($this->getJson('/api/v1/webhook-endpoints?search=other-app', $this->h)->assertOk()->json('data'))->toBe([]);

    foreach ($others as $endpoint) {
        $before = $endpoint->refresh()->getAttributes();
        $path = "/api/v1/webhook-endpoints/{$endpoint->id}";

        $this->getJson($path, $this->h)->assertNotFound();
        $this->getJson("{$path}/deliveries", $this->h)->assertNotFound();
        $this->patchJson($path, ['url' => 'https://hooks.example.com/mine-now'], $this->h)->assertNotFound();
        $this->patchJson($path, ['status' => 'paused'], $this->h + ['If-Match' => '"1"'])->assertNotFound();
        $this->postJson("{$path}/ping", [], $this->h)->assertNotFound();
        $this->postJson("{$path}/rotate", [], $this->h)->assertNotFound();
        $this->deleteJson($path, [], $this->h)->assertNotFound();

        expect($endpoint->refresh()->getAttributes())->toBe($before);
    }

    // The key that registered one still reaches it, and Settings shows all three.
    $this->getJson("/api/v1/webhook-endpoints/{$others[0]->id}", $other)->assertOk();
    app()->forgetInstance('current_api_key');
    Livewire::actingAs($this->owner)->test('pages::settings.webhooks', ['company' => $this->company])
        ->assertSee('other-app')->assertSee('by-hand')->assertSee('hooks.example.com/mine');
    Http::assertNothingSent();
});

it('no longer reaches an endpoint a person has since taken over in Settings', function () {
    $endpoint = registeredWebhookEndpoint();

    Livewire::actingAs($this->owner)->test('pages::settings.webhooks', ['company' => $this->company])
        ->call('openEdit', $endpoint->id)->set('url', 'https://hooks.example.com/mine-now')->call('save')->assertHasNoErrors();

    expect($endpoint->refresh()->created_by_api_key_id)->toBeNull()
        ->and($endpoint->created_by_user_id)->toBe($this->owner->id);
    $this->getJson("/api/v1/webhook-endpoints/{$endpoint->id}", $this->h)->assertNotFound();
});

it('answers 404 when the endpoint is taken over while the request is under way', function (string $method, string $suffix, array $body) {
    $endpoint = registeredWebhookEndpoint(['secret' => 'whsec_before']);

    // Between finding the endpoint and writing to it, someone takes it over: here
    // at the moment the write's transaction opens.
    $taken = false;
    Event::listen(TransactionBeginning::class, function () use ($endpoint, &$taken): void {
        if (! $taken) {
            $taken = true;
            WebhookEndpoint::query()->withoutGlobalScopes()->whereKey($endpoint->id)->toBase()
                ->update(['created_by_api_key_id' => null, 'created_by_user_id' => $this->owner->id]);
        }
    });

    $this->json($method, "/api/v1/webhook-endpoints/{$endpoint->id}{$suffix}", $body, $this->h)->assertNotFound();

    expect($taken)->toBeTrue()
        ->and($endpoint->refresh()->secret)->toBe('whsec_before')
        ->and($endpoint->url)->toBe('https://hooks.example.com/lineledger');
    Http::assertNothingSent();
})->with([
    'change' => ['PATCH', '', ['url' => 'https://hooks.example.com/new']],
    'delete' => ['DELETE', '', []],
    'rotate' => ['POST', '/rotate', []],
    'ping' => ['POST', '/ping', []],
]);

it('tells a narrow key nothing about records it couldn\'t read, in events or in the delivery log', function () {
    app()->instance('current_company', $this->company);
    $customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    [$narrowKey, $narrow] = webhookKeyWithHeader(['settings:write', 'webhook-endpoints:write']);

    $this->getJson('/api/v1/invoices', $narrow)->assertForbidden();

    // It may register an endpoint, even for "*" …
    $endpoint = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/narrow'], $narrow)->assertCreated()->json('data');
    $full = registeredWebhookEndpoint(['url' => 'https://hooks.example.com/full']);

    $invoice = $this->postJson('/api/v1/invoices', [
        'contact_id' => $customer->id, 'invoice_date' => '2026-05-20',
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $income->id]],
    ], $this->h)->assertCreated()->json('data');
    $this->postJson('/api/v1/payment-terms', ['name' => 'Net 45', 'days' => 45], $this->h)->assertCreated();
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint['id']}/ping", [], $narrow)->assertStatus(202);

    // … but "*" is what it may read: payment terms, not the invoice.
    $types = fn (int $id): array => WebhookDelivery::query()->withoutGlobalScopes()->where('webhook_endpoint_id', $id)->orderBy('id')->pluck('event_type')->all();

    expect($types($endpoint['id']))->toBe(['payment-terms.created', 'ping'])
        ->and($types($full->id))->toContain('invoices.created', 'journal-entries.created', 'payment-terms.created');

    $log = $this->getJson("/api/v1/webhook-endpoints/{$endpoint['id']}/deliveries", $narrow)->assertOk();

    expect(array_column($log->json('data'), 'event_type'))->toBe(['ping', 'payment-terms.created'])
        ->and($log->getContent())->not->toContain($invoice['invoice_no']);

    // Its own log shows a key only the rows it can read now: the same rule as
    // GET /deletions. Here, rows from before the key was narrowed.
    $this->postJson("/api/v1/webhook-endpoints/{$full->id}/ping", [], $this->h)->assertStatus(202);
    $all = array_column($this->getJson("/api/v1/webhook-endpoints/{$full->id}/deliveries", $this->h)->assertOk()->json('data'), 'event_type');
    $full->forceFill(['created_by_api_key_id' => $narrowKey->id])->saveQuietly();
    $others = $this->getJson("/api/v1/webhook-endpoints/{$full->id}/deliveries", $narrow)->assertOk();

    expect(array_column($others->json('data'), 'event_type'))->toBe(['ping', 'payment-terms.created'])
        ->and($others->json('meta.total'))->toBe(2)
        ->and($others->getContent())->not->toContain($invoice['invoice_no'])
        ->and($all)->toContain('invoices.created', 'journal-entries.created', 'payment-terms.created', 'ping');
});

it('allows a handful of test events a minute for the organization, then answers 429', function () {
    config(['webhooks.manual_sends_per_minute' => 3]);
    $endpoint = registeredWebhookEndpoint();

    foreach (range(1, 3) as $n) {
        $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $this->h)->assertStatus(202);
    }

    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $this->h)
        ->assertStatus(429)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::RateLimited))
        ->assertHeader('Retry-After');

    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(3);

    // Another organization has its own allowance; a minute later so has this one.
    app()->forgetInstance('current_company');
    $other = Company::factory()->create();
    ['plaintext' => $otherKey, 'key' => $othersKey] = CompanyApiKey::mint($other, 'Other');
    $theirs = makeWebhookEndpoint($other, ['created_by_api_key_id' => $othersKey->id]);
    $this->postJson("/api/v1/webhook-endpoints/{$theirs->id}/ping", [], ['Authorization' => "Bearer {$otherKey}"])->assertStatus(202);

    $this->travel(61)->seconds();
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $this->h)->assertStatus(202);
});

it('caps a key at what its creator may do with API keys in the organization', function () {
    app()->instance('current_company', $this->company);
    $member = User::factory()->create();
    $membership = $this->company->memberships()->create(['user_id' => $member->id, 'role' => CompanyRole::Custom, 'sections' => []]);
    $role = Role::create(['name' => 'Integrations']);
    MembershipRole::create(['company_member_id' => $membership->id, 'role_id' => $role->id]);
    $grant = function (Grant $grant) use ($role): void {
        app()->instance('current_company', $this->company);
        RolePermission::updateOrCreate(['role_id' => $role->id, 'activity' => Activity::ApiKeys->value], RolePermission::attributesFor(Activity::ApiKeys, $grant));
        app()->forgetInstance('current_company');
    };
    app()->forgetInstance('current_company');

    [$key, $h] = webhookKeyWithHeader([], $member->id);
    $endpoint = registeredWebhookEndpoint([], $key);

    // No permission on API keys: nothing, whatever the key's scopes.
    $this->getJson('/api/v1/webhook-endpoints', $h)->assertForbidden()->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::InsufficientPermission));

    $grant(Grant::partial(PermissionAction::View));
    $this->getJson('/api/v1/webhook-endpoints', $h)->assertOk();
    $this->getJson("/api/v1/webhook-endpoints/{$endpoint->id}/deliveries", $h)->assertOk();
    $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/new'], $h)->assertForbidden();
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $h)->assertForbidden();
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/rotate", [], $h)->assertForbidden();
    $this->deleteJson("/api/v1/webhook-endpoints/{$endpoint->id}", [], $h)->assertForbidden();

    $grant(Grant::partial(PermissionAction::View, PermissionAction::Create, PermissionAction::Modify));
    $created = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/new'], $h)->assertCreated()->json('data');
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $h)->assertStatus(202);
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/rotate", [], $h)->assertOk();
    $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['status' => 'paused'], $h)->assertOk();
    $this->deleteJson("/api/v1/webhook-endpoints/{$endpoint->id}", [], $h)->assertForbidden();

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($created['id'])->created_by_user_id)->toBe($member->id);

    $grant(Grant::full());
    $this->deleteJson("/api/v1/webhook-endpoints/{$endpoint->id}", [], $h)->assertNoContent();
});

it('never shows or touches another organization\'s endpoints', function () {
    $other = Company::factory()->create();
    $theirs = makeWebhookEndpoint($other, ['secret' => 'whsec_theirs']);

    expect($this->getJson('/api/v1/webhook-endpoints', $this->h)->assertOk()->json('data'))->toBe([]);

    $this->getJson("/api/v1/webhook-endpoints/{$theirs->id}", $this->h)->assertNotFound();
    $this->getJson("/api/v1/webhook-endpoints/{$theirs->id}/deliveries", $this->h)->assertNotFound();
    $this->patchJson("/api/v1/webhook-endpoints/{$theirs->id}", ['status' => 'paused'], $this->h)->assertNotFound();
    $this->postJson("/api/v1/webhook-endpoints/{$theirs->id}/ping", [], $this->h)->assertNotFound();
    $this->postJson("/api/v1/webhook-endpoints/{$theirs->id}/rotate", [], $this->h)->assertNotFound();
    $this->deleteJson("/api/v1/webhook-endpoints/{$theirs->id}", [], $this->h)->assertNotFound();

    expect($theirs->refresh()->status)->toBe(WebhookEndpointStatus::Active)
        ->and($theirs->secret)->toBe('whsec_theirs');
    Http::assertNothingSent();
});
