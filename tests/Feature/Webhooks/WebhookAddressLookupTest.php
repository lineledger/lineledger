<?php

use App\Jobs\DeliverWebhook;
use App\Models\ApiIdempotencyKey;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookDeliveries;
use App\Support\Http\DnsHostResolver;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Api\WatchApiWriteLocks;
use Tests\Support\ShowsLocks;

/*
|--------------------------------------------------------------------------
| Looking a webhook's address up
|--------------------------------------------------------------------------
| Whoever types the address chooses the name server that answers for it, and it
| can take its time. An API write holds a transaction, and the organization's
| row, from start to finish, so the lookup must be over before one begins.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    $this->dns = fakeWebhookDns(['internal.example.com' => ['10.0.0.8']]);

    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain, 'key' => $this->key] = CompanyApiKey::mint($this->company, 'Shop plug-in', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    // How many transactions deep each lookup was made, counted from the one
    // the test itself runs in.
    $outside = DB::transactionLevel();
    $this->depths = new ArrayObject;
    $this->dns->during = fn () => $this->depths->append(DB::transactionLevel() - $outside);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('looks the address up before the write\'s transaction begins, over the API', function (array $headers) {
    $created = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/one'], $this->h + $headers)->assertCreated()->json('data');
    $this->patchJson("/api/v1/webhook-endpoints/{$created['id']}", ['url' => 'https://hooks.example.com/two'], $this->h + $headers)->assertOk();

    // Once for each write, and never with a transaction open.
    expect($this->depths->getArrayCopy())->toBe([0, 0])
        ->and($this->dns->lookups)->toBe(['hooks.example.com', 'hooks.example.com'])
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->sole()->url)->toBe('https://hooks.example.com/two');
})->with([
    'as it comes' => [[]],
    'with an Idempotency-Key' => [['Idempotency-Key' => 'endpoint-1']],
]);

it('lets the organization\'s other API writes through while it waits for the name server', function (string $method, array $headers) {
    ShowsLocks::inQueryLog();
    Queue::fake([DeliverWebhook::class]);
    $id = makeWebhookEndpoint($this->company, ['created_by_api_key_id' => $this->key->id])->id;

    // What happened in order: the lookup, and each transaction, by the
    // organization's lock it begins with and its commit.
    $outside = DB::transactionLevel();
    $order = new ArrayObject;
    DB::listen(fn (QueryExecuted $query) => WatchApiWriteLocks::isTheLock($query->sql) ? $order->append('lock') : null);
    Event::listen(TransactionCommitted::class, fn () => DB::transactionLevel() === $outside ? $order->append('commit') : null);

    // While the name server takes its time, the same organization records a customer.
    $this->dns->during = function () use ($order): void {
        $order->append('lookup begins');
        $waiting = request();
        $this->postJson('/api/v1/customers', ['display_name' => 'Meanwhile'], $this->h)->assertCreated();
        app()->instance('request', $waiting);
        $order->append('lookup ends');
    };

    $this->json($method, '/api/v1/webhook-endpoints'.($method === 'PATCH' ? "/{$id}" : ''), ['url' => 'https://hooks.example.com/slow'], $this->h + $headers)->assertSuccessful();

    // The other write took the lock and let it go again before this one asked for it.
    expect($order->getArrayCopy())->toBe(['lookup begins', 'lock', 'commit', 'lookup ends', 'lock', 'commit'])
        ->and(Contact::query()->withoutGlobalScopes()->where('display_name', 'Meanwhile')->exists())->toBeTrue()
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->where('url', 'https://hooks.example.com/slow')->exists())->toBeTrue();
})->with([
    'a create' => ['POST', []],
    'a create with an Idempotency-Key' => ['POST', ['Idempotency-Key' => 'endpoint-1']],
    'an update' => ['PATCH', []],
]);

it('looks it up before its own transaction in the web app', function () {
    $page = fn () => Livewire::actingAs($this->owner)->test('pages::settings.webhooks', ['company' => $this->company]);

    $page()->set('url', 'https://hooks.example.com/one')->call('save')->assertHasNoErrors();
    $page()->call('openEdit', WebhookEndpoint::query()->withoutGlobalScopes()->sole()->id)->set('url', 'https://hooks.example.com/two')->call('save')->assertHasNoErrors();

    expect($this->depths->getArrayCopy())->toBe([0, 0]);
});

it('looks nothing up for a change that has no address in it', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['created_by_api_key_id' => $this->key->id]);

    $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['description' => 'Shop'], $this->h)->assertOk();
    $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['url' => ['not', 'a', 'string']], $this->h)->assertStatus(422);

    expect($this->dns->lookups)->toBe([]);
});

it('still answers 422 for an address that may not be called, and keeps nothing', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['created_by_api_key_id' => $this->key->id]);

    $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://internal.example.com/in'], $this->h)->assertStatus(422)->assertJsonValidationErrors('url');
    $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['url' => 'https://internal.example.com/in'], $this->h)->assertStatus(422)->assertJsonValidationErrors('url');

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->sole()->url)->toBe('https://hooks.example.com/lineledger');
});

it('replays a create by its Idempotency-Key even when the name no longer resolves', function () {
    $h = $this->h + ['Idempotency-Key' => 'endpoint-1'];
    $first = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/one'], $h)->assertCreated();

    $this->dns->hosts = [];
    $again = $this->postJson('/api/v1/webhook-endpoints', ['url' => 'https://hooks.example.com/one'], $h)->assertCreated();

    expect($again->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($again->json('data'))->toBe($first->json('data'))
        ->and(ApiIdempotencyKey::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('takes the time a lookup used from the time the call has', function () {
    config(['webhooks.timeout' => 4, 'webhooks.connect_timeout' => 3]);
    makeWebhookEndpoint($this->company);
    $given = [];
    Http::fake(function (Request $request, array $options) use (&$given) {
        $given[] = [$options['timeout'], $options['connect_timeout']];

        return Http::response('', 204);
    });
    $send = fn () => app(WebhookDeliveries::class)->queueEvents([['company_id' => $this->company->id, 'resource' => 'payment-terms', 'id' => 1, 'kind' => 'created', 'row_version' => 1, 'document_number' => null]]);

    $send();
    $this->dns->during = fn () => usleep(2_100_000);
    $send();

    expect($given)->toBe([[4, 3], [2, 2]])
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->where('status', 'succeeded')->count())->toBe(2);
});

// ---- the resolver -------------------------------------------------------------------------

/**
 * A resolver over a fake name server that takes $seconds for each lookup, and
 * the lookups it was asked for.
 *
 * @param  array<int, list<array<string, mixed>>|false>  $records  by record type
 * @return array{0: DnsHostResolver, 1: ArrayObject<int, string>}
 */
function slowDnsResolver(float $seconds, array $records = [], array $system = []): array
{
    $now = 100.0;
    $asked = new ArrayObject;

    return [new DnsHostResolver(
        function (string $host, int $type) use (&$now, $asked, $seconds, $records) {
            $now += $seconds;
            $asked->append(($type === DNS_A ? 'A ' : 'AAAA ').$host);

            return $records[$type] ?? false;
        },
        function (string $host) use (&$now, $asked, $seconds, $system) {
            $now += $seconds;
            $asked->append('system '.$host);

            return $system;
        },
        function () use (&$now): float {
            return $now;
        },
    ), $asked];
}

it('returns every IPv4 and IPv6 address of a name, asked for in full', function () {
    [$resolver, $asked] = slowDnsResolver(0.01, [DNS_A => [['ip' => '93.184.216.34'], ['ip' => '93.184.216.35']], DNS_AAAA => [['ipv6' => '2606:2800:220:1::1']]]);

    expect($resolver->resolve('hooks.example.com'))->toBe(['93.184.216.34', '93.184.216.35', '2606:2800:220:1::1'])
        // The dot at the end keeps the server's search domains out of it.
        ->and($asked->getArrayCopy())->toBe(['A hooks.example.com.', 'AAAA hooks.example.com.']);
});

it('asks the operating system for a name DNS doesn\'t know', function () {
    [$resolver, $asked] = slowDnsResolver(0.01, system: ['10.0.0.5']);

    expect($resolver->resolve('receiver'))->toBe(['10.0.0.5'])
        ->and($asked->getArrayCopy())->toBe(['A receiver.', 'AAAA receiver.', 'system receiver']);
});

it('starts no further lookup once its time is up', function (float $seconds, array $expected) {
    [$resolver, $asked] = slowDnsResolver($seconds);

    expect($resolver->resolve('slow.example.com'))->toBe([])
        ->and($asked->getArrayCopy())->toBe($expected);
})->with([
    'the first used it all' => [10.0, ['A slow.example.com.']],
    'the first two did' => [3.0, ['A slow.example.com.', 'AAAA slow.example.com.']],
]);

it('keeps the addresses it has when the next lookup would take too long', function () {
    [$resolver, $asked] = slowDnsResolver(6.0, [DNS_A => [['ip' => '93.184.216.34']]]);

    expect($resolver->resolve('hooks.example.com'))->toBe(['93.184.216.34'])
        ->and($asked)->toHaveCount(1);
});
