<?php

use App\Enums\AccountSubtype;
use App\Jobs\DeliverWebhook;
use App\Models\Account;
use App\Models\ApiIdempotencyKey;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Api\ProblemType;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
|--------------------------------------------------------------------------
| Webhooks inside POST /api/v1/batch
|--------------------------------------------------------------------------
| A batch runs many requests in one process, and webhooks keep three things
| for "the request": the events waiting to be sent, the sealed Idempotency-Key
| replay of a response that shows a secret, and the organization's allowance
| of test sends. These tests hold what each does across operations.
|
| The delivery job is faked: nothing is sent, and the tests read the
| deliveries queued. The key is the owner's, since an endpoint is sent only
| what whoever set it up may read, and it registered the endpoints itself,
| since a key reaches no others.
*/

beforeEach(function () {
    Queue::fake([DeliverWebhook::class]);
    fakeWebhookDns();

    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain, 'key' => $this->key] = CompanyApiKey::mint($this->company, 'Storefront sync', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    $this->batch = fn (array $operations): TestResponse => $this->postJson('/api/v1/batch', ['operations' => $operations], $this->h);

    $this->invoiceBody = fn (string $memo): array => [
        'post' => false,
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'memo' => $memo,
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ];

    // [event type, record id, row_version] of every delivery queued after $afterId, oldest first.
    $this->queued = fn (int $afterId = 0): array => WebhookDelivery::query()->withoutGlobalScopes()
        ->where('id', '>', $afterId)
        ->orderBy('id')
        ->get()
        ->map(fn (WebhookDelivery $delivery): array => [$delivery->event_type, $delivery->payloadData()['data']['id'], $delivery->payloadData()['data']['row_version']])
        ->all();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('gives a record touched by several operations one event, sent after the batch has answered', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['created_by_api_key_id' => $this->key->id]);

    // Made before the batch, so its "created" has gone and only "updated" is left to send.
    $invoice = $this->postJson('/api/v1/invoices', ($this->invoiceBody)('As ordered'), $this->h)->assertCreated()->json('data');
    $before = WebhookDelivery::query()->withoutGlobalScopes()->max('id');
    expect(($this->queued)())->toBe([['invoices.created', $invoice['id'], $invoice['row_version']]]);

    $response = ($this->batch)([
        ['method' => 'PATCH', 'path' => "/invoices/{$invoice['id']}", 'body' => ($this->invoiceBody)('First change')],
        ['method' => 'PATCH', 'path' => "/invoices/{$invoice['id']}", 'body' => ($this->invoiceBody)('Second change')],
        ['method' => 'POST', 'path' => '/invoices', 'body' => ($this->invoiceBody)('Made in the batch'), 'idempotency_key' => 'order-1043'],
        ['method' => 'PATCH', 'path' => "/invoices/{$invoice['id']}", 'body' => ($this->invoiceBody)('Third change')],
        // Read last, while the batch is still running.
        ['method' => 'GET', 'path' => "/webhook-endpoints/{$endpoint->id}/deliveries?per_page=100"],
    ])->assertOk();

    expect(array_column($response->json('data'), 'status'))->toBe([200, 200, 201, 200, 200]);

    $last = $response->json('data.3.body.data');
    $made = $response->json('data.2.body.data');

    // Three changes moved the version three times.
    expect($last['memo'])->toBe('Third change')
        ->and($last['row_version'])->toBeGreaterThanOrEqual($invoice['row_version'] + 3);

    // While the batch ran, nothing new had been queued: its last operation
    // still saw only the delivery from before it.
    expect(array_column($response->json('data.4.body.data'), 'event_type'))->toBe(['invoices.created']);

    // Once it had answered: one event for the invoice changed three times, at
    // its last version, and one for the invoice the batch made.
    expect(($this->queued)($before))->toEqualCanonicalizing([
        ['invoices.updated', $invoice['id'], $last['row_version']],
        ['invoices.created', $made['id'], $made['row_version']],
    ]);

    Queue::assertPushed(DeliverWebhook::class, 3);
});

it('sends events for writes made after an operation of the same batch registered the endpoint', function () {
    $response = ($this->batch)([
        ['method' => 'POST', 'path' => '/invoices', 'body' => ($this->invoiceBody)('Before anyone listens')],
        ['method' => 'POST', 'path' => '/webhook-endpoints', 'body' => ['url' => 'https://hooks.example.com/lineledger', 'events' => ['invoices.*']]],
        ['method' => 'POST', 'path' => '/invoices', 'body' => ($this->invoiceBody)('Once someone does')],
    ])->assertOk();

    expect(array_column($response->json('data'), 'status'))->toBe([201, 201, 201]);

    // The memo of who is listening was dropped when the endpoint was made, so
    // the write after it is reported and the one before it is not.
    $later = $response->json('data.2.body.data');
    expect(($this->queued)())->toBe([['invoices.created', $later['id'], $later['row_version']]]);
});

it('shows a new endpoint\'s secret once in a batch, replays it for the same key, and keeps it sealed in the idempotency table', function () {
    $create = [
        'method' => 'POST',
        'path' => '/webhook-endpoints',
        'body' => ['url' => 'https://hooks.example.com/lineledger', 'description' => 'Online store', 'events' => ['invoices.*']],
        'idempotency_key' => 'endpoint-1',
    ];

    $first = ($this->batch)([$create])->assertOk();
    $created = $first->json('data.0.body.data');
    $secret = $created['secret'];

    expect($first->json('data.0.status'))->toBe(201)
        ->and($secret)->toStartWith('whsec_')
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($created['id'])->secret)->toBe($secret);

    // What a retry is answered from is encrypted: the secret can't be read off the table.
    $stored = ApiIdempotencyKey::query()->withoutGlobalScopes()->where('key', 'endpoint-1')->sole();
    expect($stored->response_body)->toStartWith('sealed:')->not->toContain($secret)->not->toContain('whsec_');

    // Sent again in another batch: replayed to the byte, secret included, beside
    // an operation that runs now and is not shown it.
    $retry = ($this->batch)([$create, ['method' => 'GET', 'path' => "/webhook-endpoints/{$created['id']}"]])->assertOk();

    expect($retry->json('data.0.status'))->toBe(201)
        ->and($retry->json('data.0.headers.Idempotent-Replayed'))->toBe('true')
        ->and($retry->json('data.0.body'))->toBe($first->json('data.0.body'))
        ->and($retry->json('data.1.status'))->toBe(200)
        ->and($retry->json('data.1.body.data'))->not->toHaveKey('secret')
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(1);

    // The same key sent on its own is the same request, and replays too.
    $alone = $this->postJson('/api/v1/webhook-endpoints', $create['body'], $this->h + ['Idempotency-Key' => 'endpoint-1'])->assertCreated();
    expect($alone->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($alone->json('data.secret'))->toBe($secret);

    // A rotation in a batch is sealed the same way.
    $rotate = ['method' => 'POST', 'path' => "/webhook-endpoints/{$created['id']}/rotate", 'idempotency_key' => 'rotate-1'];
    $rotated = ($this->batch)([$rotate])->assertOk();
    $newSecret = $rotated->json('data.0.body.data.secret');

    expect($rotated->json('data.0.status'))->toBe(200)
        ->and($newSecret)->toStartWith('whsec_')->not->toBe($secret)
        ->and(ApiIdempotencyKey::query()->withoutGlobalScopes()->where('key', 'rotate-1')->sole()->response_body)->toStartWith('sealed:')->not->toContain($newSecret)
        ->and(($this->batch)([$rotate])->assertOk()->json('data.0.body.data.secret'))->toBe($newSecret)
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($created['id'])->secret)->toBe($newSecret);
});

it('holds the test sends of a batch to the organization\'s allowance, as it does outside one', function () {
    config(['webhooks.manual_sends_per_minute' => 3]);
    $endpoint = makeWebhookEndpoint($this->company, ['created_by_api_key_id' => $this->key->id]);
    $ping = ['method' => 'POST', 'path' => "/webhook-endpoints/{$endpoint->id}/ping"];

    $response = ($this->batch)([$ping, $ping, $ping, $ping, $ping])->assertOk();

    // Three are sent; the rest are refused in their own places, each with its Retry-After.
    expect(array_column($response->json('data'), 'status'))->toBe([202, 202, 202, 429, 429])
        ->and(basename((string) $response->json('data.3.body.type')))->toBe(ProblemType::RateLimited->value)
        ->and((int) $response->json('data.3.headers.Retry-After'))->toBeGreaterThan(0)
        ->and((int) $response->json('data.4.headers.Retry-After'))->toBeGreaterThan(0)
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->where('event_type', 'ping')->count())->toBe(3);

    // The allowance is the organization's for the minute: no batch, and no call on its own, gets another.
    expect(($this->batch)([$ping])->assertOk()->json('data.0.status'))->toBe(429);
    $this->postJson("/api/v1/webhook-endpoints/{$endpoint->id}/ping", [], $this->h)->assertStatus(429);

    expect(WebhookDelivery::query()->withoutGlobalScopes()->where('event_type', 'ping')->count())->toBe(3);
});
