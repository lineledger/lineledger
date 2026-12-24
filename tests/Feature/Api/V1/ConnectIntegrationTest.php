<?php

use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\SecurityEvent;
use App\Enums\WebhookEndpointStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Account;
use App\Models\ApiConnectCode;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Security\AccessRevoker;
use App\Support\Access\Grant;
use App\Support\Api\ProblemType;
use App\Support\Connect\ConnectRequestValidator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Connect\ConnectLink;

/*
|--------------------------------------------------------------------------
| The connect link beside the rest of 1.6.0
|--------------------------------------------------------------------------
| What a key made by POST /api/v1/connect/token has to do with the features
| that joined the API in the same release: sales receipts and webhook
| endpoints as scopes, GET /me naming the same facts, webhook endpoints
| stopping with the key that registered them, and batches, which may only
| reach endpoints that take a key. Every request and response here is also
| held to the served OpenAPI spec (tests/Pest.php).
*/

beforeEach(function () {
    Queue::fake([DeliverWebhook::class]);
    fakeWebhookDns();

    $this->company = Company::factory()->create(['name' => 'Maple Street Books']);
    $this->owner = User::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => 'owner']);

    // An app's whole exchange for $approver: the token response.
    $this->connect = function (User $approver, string $scopes) {
        $code = ConnectLink::approve($this->company, $approver, ['scopes' => $scopes]);

        return $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated();
    };

    $this->endpointBody = ['url' => 'https://hooks.example.com/lineledger', 'description' => 'Online store', 'events' => ['sales-receipts.*']];
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('lets a link ask for sales receipts and webhook endpoints, and the key it gets use both', function () {
    // The link passes validation with either scope, at either grain.
    foreach (['sales-receipts:write,webhook-endpoints:write', 'sales-receipts:read', 'webhook-endpoints:read', 'sales:write,settings:write'] as $scopes) {
        expect(ConnectRequestValidator::validate(ConnectLink::query(['scopes' => $scopes]))->scopes)->toBe(explode(',', $scopes));
    }

    $token = ($this->connect)($this->owner, 'sales-receipts:write,webhook-endpoints:write')->json('data');
    $h = ['Authorization' => "Bearer {$token['api_key']}"];

    expect($token['key']['scopes'])->toBe(['sales-receipts:write', 'webhook-endpoints:write']);

    // GET /me says the key can do both, and nothing else.
    $access = $this->getJson('/api/v1/me', $h)->assertOk()->json('data.access');
    expect($access['sales-receipts'])->toBe(['read' => true, 'create' => true, 'update' => true, 'delete' => true])
        ->and($access['webhook-endpoints'])->toBe(['read' => true, 'create' => true, 'update' => true, 'delete' => true])
        ->and($access['invoices'])->toBe(['read' => false, 'create' => false, 'update' => false, 'delete' => false]);

    // It registers a webhook endpoint, which answers to it…
    $endpoint = $this->postJson('/api/v1/webhook-endpoints', $this->endpointBody, $h)->assertCreated()->json('data');
    $key = CompanyApiKey::query()->withoutGlobalScopes()->sole();
    $stored = WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($endpoint['id']);

    expect($endpoint['secret'])->toStartWith('whsec_')
        ->and($stored->created_by_api_key_id)->toBe($key->id)
        ->and($stored->created_by_user_id)->toBe($this->owner->id);

    // …and records a sale, which the endpoint is told about.
    app()->instance('current_company', $this->company);
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    $sale = $this->postJson('/api/v1/sales-receipts', [
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $bank->id,
        'lines' => [['description' => 'Online order', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $income->id]],
    ], $h)->assertCreated()->json('data');

    $log = $this->getJson("/api/v1/webhook-endpoints/{$endpoint['id']}/deliveries", $h)->assertOk()->json('data');
    expect(array_column($log, 'event_type'))->toBe(['sales-receipts.created'])
        ->and($log[0]['payload']['data']['id'])->toBe($sale['id']);

    // The approved scopes are the limit.
    $this->getJson('/api/v1/invoices', $h)->assertForbidden()->assertJsonPath('type', fn (string $type) => str_ends_with($type, '/'.ProblemType::InsufficientScope->value));
});

it('names the organization and the key as GET /me does, value for value', function () {
    $token = ($this->connect)($this->owner, 'sales:write,items:read')->json('data');
    $me = $this->getJson('/api/v1/me', ['Authorization' => "Bearer {$token['api_key']}"])->assertOk()->json('data');

    // Every fact the token answer gives is in GET /me under the same name with the same value.
    expect(array_intersect_key($me['organization'], $token['organization']))->toEqual($token['organization'])
        ->and(array_keys(array_diff_key($token['organization'], $me['organization'])))->toBe([])
        ->and(array_intersect_key($me['key'], $token['key']))->toEqual($token['key'])
        ->and(array_keys(array_diff_key($token['key'], $me['key'])))->toBe([])
        ->and($me['key']['full_access'])->toBeFalse()
        ->and($token['api_base_url'].'/openapi.json')->toBe($me['application']['openapi_url']);
});

it('pauses the endpoint a connected key registered when a replayed code revokes the key', function () {
    $code = ConnectLink::approve($this->company, $this->owner, ['scopes' => 'webhook-endpoints:write']);
    $token = $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated()->json('data');
    $h = ['Authorization' => "Bearer {$token['api_key']}"];

    $endpoint = $this->postJson('/api/v1/webhook-endpoints', $this->endpointBody, $h)->assertCreated()->json('data');
    expect($endpoint['status'])->toBe('active');

    // The whole exchange a second time: two parties hold everything, so the key goes.
    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))
        ->assertStatus(400)
        ->assertJsonPath('type', fn (string $type) => str_ends_with($type, '/'.ProblemType::ConnectCodeInvalid->value));

    $key = CompanyApiKey::query()->withoutGlobalScopes()->sole();
    $stored = WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($endpoint['id']);

    // And the endpoint it registered stops with it, saying why.
    expect($key->revoked_at)->not->toBeNull()
        ->and($stored->status)->toBe(WebhookEndpointStatus::Paused)
        ->and($stored->paused_reason)->toBe('The API key that registered this endpoint was revoked or replaced.')
        ->and(SecurityLog::query()->where('event', SecurityEvent::ApiKeyRevoked->value)->sole()->metadata)->toMatchArray(['api_key_id' => $key->id, 'reason' => 'connect_code_replayed']);

    $this->getJson("/api/v1/webhook-endpoints/{$endpoint['id']}", $h)->assertUnauthorized();
});

it('forgets pending codes, then revokes keys, then pauses endpoints, whichever way a member\'s access ends', function (Closure $teardown) {
    $member = grantedMember($this->company, [Activity::ApiKeys->value => Grant::full()]);

    // A key from the connect link, the endpoint it registered, an endpoint
    // set up in the web app, and a second approval nobody has collected yet.
    $token = ($this->connect)($member, 'webhook-endpoints:write')->json('data');
    $byKey = $this->postJson('/api/v1/webhook-endpoints', $this->endpointBody, ['Authorization' => "Bearer {$token['api_key']}"])->assertCreated()->json('data.id');
    $byHand = makeWebhookEndpoint($this->company, ['created_by_user_id' => $member->id, 'url' => 'https://hooks.example.com/by-hand'])->id;
    $pending = ConnectLink::approve($this->company, $member, ['scopes' => 'items:read']);
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');

    // Codes before keys so an exchange in flight can't commit a key after the
    // revocation has run (AccessRevoker::forgetConnectCodes()); endpoints
    // after keys, once nothing of the member's can register another.
    $order = [];
    DB::listen(function (QueryExecuted $query) use (&$order) {
        $step = match (1) {
            preg_match('/^delete from ["`]api_connect_codes["`]/i', $query->sql) => 'codes',
            preg_match('/^update ["`]company_api_keys["`]/i', $query->sql) => 'keys',
            preg_match('/^update ["`]webhook_endpoints["`]/i', $query->sql) => 'endpoints',
            default => null,
        };

        if ($step !== null && ! in_array($step, $order, true)) {
            $order[] = $step;
        }
    });

    $teardown(app(AccessRevoker::class), $member, $this->company);

    $endpoints = WebhookEndpoint::query()->withoutGlobalScopes()->whereKey([$byKey, $byHand])->get();

    expect($order)->toBe(['codes', 'keys', 'endpoints'])
        // The uncollected approval is gone; the collected one stays, so a replay can still be noticed.
        ->and(ApiConnectCode::query()->withoutGlobalScopes()->whereNull('used_at')->exists())->toBeFalse()
        ->and(ApiConnectCode::query()->withoutGlobalScopes()->whereNotNull('used_at')->count())->toBe(1)
        ->and(CompanyApiKey::query()->withoutGlobalScopes()->sole()->revoked_at)->not->toBeNull()
        ->and($endpoints)->toHaveCount(2)
        ->and($endpoints->every(fn (WebhookEndpoint $endpoint): bool => $endpoint->status === WebhookEndpointStatus::Paused && filled($endpoint->paused_reason)))->toBeTrue();

    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($pending))->assertStatus(400);
})->with([
    'removed' => [fn (AccessRevoker $revoker, User $user, Company $company) => $revoker->revokeForRemoval($user, $company)],
    'role narrowed' => [fn (AccessRevoker $revoker, User $user, Company $company) => $revoker->revokeForDowngrade($user, $company)],
    'account disabled' => [fn (AccessRevoker $revoker, User $user, Company $company) => $revoker->revokeForAccountDisabled($user)],
]);

it('refuses POST /connect/token as a batch operation, spending no code and minting no key', function () {
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Storefront sync', $this->owner->id);
    $code = ConnectLink::approve($this->company, $this->owner);

    $response = $this->postJson('/api/v1/batch', ['operations' => [
        ['method' => 'POST', 'path' => '/connect/token', 'body' => ConnectLink::exchange($code)],
        ['method' => 'GET', 'path' => '/me'],
    ]], ['Authorization' => "Bearer {$plain}"])->assertOk();

    $message = 'This path isn\'t an endpoint that takes the API key, so it can\'t be part of a batch. Call it on its own.';

    // Refused in its own place, as a problem of its own; the operation after it runs.
    expect($response->json('data.0.status'))->toBe(422)
        ->and(basename((string) $response->json('data.0.body.type')))->toBe(ProblemType::ValidationFailed->value)
        ->and($response->json('data.0.body.errors.path.0'))->toBe($message)
        ->and($response->json('data.0.body'))->not->toHaveKey('data')
        ->and($response->json('data.1.status'))->toBe(200);

    // The exchange never ran: the code is unspent, and the only key is the one that sent the batch.
    $row = ApiConnectCode::query()->withoutGlobalScopes()->sole();
    expect($row->used_at)->toBeNull()
        ->and($row->company_api_key_id)->toBeNull()
        ->and(CompanyApiKey::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(SecurityLog::query()->whereIn('event', [SecurityEvent::ApiKeyCreated->value, SecurityEvent::ApiConnectRefused->value])->exists())->toBeFalse();

    // Called on its own, as the message says, the same code still works.
    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated();
    expect(CompanyApiKey::query()->withoutGlobalScopes()->count())->toBe(2);
});
