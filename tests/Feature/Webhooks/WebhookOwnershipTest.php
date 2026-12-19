<?php

use App\Actions\Webhooks\RedeliverWebhook;
use App\Actions\Webhooks\SaveWebhookEndpoint;
use App\Actions\Webhooks\SendWebhookPing;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Exceptions\EditLocks\EditLockLostException;
use App\Exceptions\Webhooks\WebhookSendRefused;
use App\Jobs\DeliverWebhook;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\RolePermission;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Access\PermissionResolver;
use App\Services\Webhooks\WebhookDeliveries;
use App\Services\Webhooks\WebhookSender;
use App\Support\Access\Grant;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| Who answers for a webhook endpoint
|--------------------------------------------------------------------------
| An endpoint is sent only what whoever answers for it may read. So whoever
| decides where it goes or what it is sent must become that person, what was
| queued under someone else must not follow it to them, and what they may read
| is asked again each time something is sent.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake(['hooks.example.com/*' => Http::response('', 204)]);
    $this->dns = fakeWebhookDns();

    $this->company = Company::factory()->create(['name' => 'Northwind Trading']);
    $this->owner = actAsCompanyOwner($this->company);

    // May manage webhooks and see customers, but not invoices.
    $this->clerk = grantedMember($this->company, [
        Activity::ApiKeys->value => Grant::full(),
        Activity::Customers->value => Grant::partial(PermissionAction::View),
    ]);

    $this->pageFor = fn ($user) => Livewire::actingAs($user)->test('pages::settings.webhooks', ['company' => $this->company]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * A delivery waiting for its retry, naming a record of this resource.
 */
function waitingWebhookDelivery(WebhookEndpoint $endpoint, string $resource = 'invoices', int $attempts = 1): WebhookDelivery
{
    $delivery = new WebhookDelivery;
    $delivery->forceFill([
        'company_id' => $endpoint->company_id,
        'webhook_endpoint_id' => $endpoint->id,
        'event_id' => 'evt_'.uniqid(),
        'event_type' => $resource.'.updated',
        'resource' => $resource,
        'payload' => json_encode(['type' => $resource.'.updated', 'data' => ['document_number' => 'INV-000123']]),
        'status' => 'pending',
        'attempts' => $attempts,
        'error' => $attempts === 0 ? null : 'The address answered 503.',
        'next_attempt_at' => now()->addMinutes(5),
    ])->saveQuietly();

    return $delivery;
}

/**
 * What the toasts of a page's last action said.
 */
function toastedText(Testable $page): string
{
    return collect($page->effects['dispatches'] ?? [])
        ->where('name', 'toast-show')
        ->map(fn (array $toast): string => (string) data_get($toast, 'params.slots.text'))
        ->implode("\n");
}

// ---- changing what it is sent ------------------------------------------------------

it('makes whoever adds events to an endpoint answer for it, so it is sent no more than they may read', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['events' => ['customers.*'], 'created_by_user_id' => $this->owner->id]);

    ($this->pageFor)($this->clerk)->call('openEdit', $endpoint->id)->set('scope', 'all')->call('save')->assertHasNoErrors();

    $endpoint->refresh();
    expect($endpoint->events)->toBe(['*'])
        ->and($endpoint->created_by_user_id)->toBe($this->clerk->id)
        ->and($endpoint->created_by_api_key_id)->toBeNull();

    // An invoice and a customer change: the clerk may see only the customer.
    Queue::fake();
    $event = fn (string $resource): array => ['company_id' => $this->company->id, 'resource' => $resource, 'id' => 1, 'kind' => 'updated', 'row_version' => 2, 'document_number' => null];
    app(WebhookDeliveries::class)->queueEvents([$event('invoices'), $event('customers')]);

    expect(WebhookDelivery::query()->withoutGlobalScopes()->pluck('event_type')->all())->toBe(['customers.updated']);
});

it('hands nothing over when events are only taken away, or written another way', function (array $before, array $ticked) {
    $endpoint = makeWebhookEndpoint($this->company, ['events' => $before, 'created_by_user_id' => $this->owner->id]);
    $waiting = waitingWebhookDelivery($endpoint);

    ($this->pageFor)($this->clerk)->call('openEdit', $endpoint->id)->set('scope', 'selected')->set('events', $ticked)
        ->set('description', 'Renamed')->call('save')->assertHasNoErrors();

    expect($endpoint->refresh()->events)->toBe($ticked)
        ->and($endpoint->created_by_user_id)->toBe($this->owner->id)
        ->and($endpoint->updated_by_user_id)->toBe($this->clerk->id)
        ->and($waiting->refresh()->status)->toBe(WebhookDeliveryStatus::Pending);
})->with([
    'from everything' => [['*'], ['invoices.created']],
    'fewer' => [['invoices.created', 'customers.updated'], ['customers.updated']],
    'the same, spelled out' => [['invoices.*'], ['invoices.created', 'invoices.updated', 'invoices.deleted']],
]);

it('knows when a list of events adds to another', function (array $old, array $new, bool $covered) {
    expect(WebhookEvents::covers($old, $new))->toBe($covered);
})->with([
    [['*'], ['invoices.*', 'customers.created'], true],
    [['invoices.*'], ['invoices.created'], true],
    [['invoices.created', 'invoices.updated', 'invoices.deleted'], ['invoices.*'], true],
    [['invoices.created'], ['invoices.created'], true],
    [['invoices.created', 'invoices.updated'], ['invoices.*'], false],
    [['invoices.*'], ['invoices.*', 'customers.created'], false],
    // Everything there is today is still less than everything to come.
    [array_map(fn (string $resource): string => $resource.'.*', WebhookEvents::resources()), ['*'], false],
]);

it('asks for two-factor authentication to add events, where the installation does, and not to take them away', function () {
    config(['security.two_factor_required_for' => ['api']]);
    $endpoint = makeWebhookEndpoint($this->company, ['events' => ['invoices.created', 'customers.created']]);

    ($this->pageFor)($this->owner)->call('openEdit', $endpoint->id)->set('events', ['invoices.created', 'customers.created', 'bills.created'])->call('save');
    expect($endpoint->refresh()->events)->toBe(['invoices.created', 'customers.created']);

    ($this->pageFor)($this->owner)->call('openEdit', $endpoint->id)->set('events', ['invoices.created'])->call('save')->assertHasNoErrors();
    expect($endpoint->refresh()->events)->toBe(['invoices.created']);

    // The same over the API, where the rule is asked of the organization's owner.
    ['plaintext' => $plain, 'key' => $key] = CompanyApiKey::mint($this->company, 'Shop', $this->owner->id);
    $registered = makeWebhookEndpoint($this->company, ['events' => ['invoices.created', 'customers.created'], 'created_by_api_key_id' => $key->id]);
    $h = ['Authorization' => "Bearer {$plain}"];

    $this->patchJson("/api/v1/webhook-endpoints/{$registered->id}", ['events' => ['*']], $h)->assertStatus(422);
    $this->patchJson("/api/v1/webhook-endpoints/{$registered->id}", ['events' => ['customers.created']], $h)->assertOk();
    expect($registered->refresh()->events)->toBe(['customers.created']);
});

// ---- two people at once --------------------------------------------------------------

it('refuses a save when the endpoint changed while its new address was being looked up', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['status' => 'paused', 'created_by_user_id' => $this->clerk->id]);

    $page = ($this->pageFor)($this->clerk)->call('openEdit', $endpoint->id)->set('url', 'https://hooks.example.com/clerk');

    // The clerk saves; while the name server takes its time, the owner turns
    // the endpoint back on and so answers for it.
    $this->dns->during = function () use ($endpoint): void {
        $this->dns->during = null;
        app(SaveWebhookEndpoint::class)->handle($this->company, ['status' => 'active'], WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($endpoint->id), $this->owner);
    };
    $page->call('save')->assertSet('showEndpointModal', false);
    expect(toastedText($page))->toContain('Someone else opened or changed this webhook endpoint after you did.');

    // The owner's endpoint, at the address the owner turned on.
    $endpoint->refresh();
    expect($endpoint->url)->toBe('https://hooks.example.com/lineledger')
        ->and($endpoint->status)->toBe(WebhookEndpointStatus::Active)
        ->and($endpoint->created_by_user_id)->toBe($this->owner->id);
});

it('refuses a save or a resume of an endpoint someone changed since the page showed it', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['status' => 'paused']);
    $seen = $endpoint->refresh()->row_version;

    $edit = ($this->pageFor)($this->owner)->call('openEdit', $endpoint->id);
    $list = ($this->pageFor)($this->owner)->assertSeeHtml("resume({$endpoint->id}, {$seen})");

    // Someone points it elsewhere in the meantime.
    app(SaveWebhookEndpoint::class)->handle($this->company, ['url' => 'https://hooks.example.com/clerk'], $endpoint, $this->clerk);

    $edit->set('description', 'Mine')->call('save');
    $list->call('resume', $endpoint->id, $seen);

    expect(toastedText($edit))->toContain('Someone else opened or changed this webhook endpoint')
        ->and(toastedText($list))->toContain('Someone else opened or changed this webhook endpoint');

    $endpoint->refresh();
    expect($endpoint->status)->toBe(WebhookEndpointStatus::Paused)
        ->and($endpoint->description)->toBeNull()
        ->and($endpoint->created_by_user_id)->toBe($this->clerk->id);

    // The list now shows the new address, and that one can be turned on.
    $list->assertSee('hooks.example.com/clerk')->call('resume', $endpoint->id, $endpoint->row_version);
    expect($endpoint->refresh()->status)->toBe(WebhookEndpointStatus::Active)
        ->and($endpoint->created_by_user_id)->toBe($this->owner->id);
});

it('refuses a save of an endpoint that was deleted meanwhile', function () {
    $endpoint = makeWebhookEndpoint($this->company);
    $this->dns->during = fn () => WebhookEndpoint::query()->withoutGlobalScopes()->whereKey($endpoint->id)->toBase()->delete();

    expect(fn () => app(SaveWebhookEndpoint::class)->handle($this->company, ['url' => 'https://hooks.example.com/new'], $endpoint, $this->owner))
        ->toThrow(EditLockLostException::class);
    expect(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('writes who answers for it on an API change too, whatever the copy it read first said', function () {
    ['plaintext' => $plain, 'key' => $key] = CompanyApiKey::mint($this->company, 'Shop', $this->clerk->id);
    $endpoint = makeWebhookEndpoint($this->company, ['created_by_api_key_id' => $key->id, 'created_by_user_id' => $this->clerk->id]);

    // While the key's request waits for the name server, the row's owner is
    // rewritten underneath the copy that request has already read.
    $this->dns->during = function () use ($endpoint): void {
        $this->dns->during = null;
        WebhookEndpoint::query()->withoutGlobalScopes()->whereKey($endpoint->id)->toBase()->update(['created_by_user_id' => $this->owner->id]);
    };

    $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['url' => 'https://hooks.example.com/new'], ['Authorization' => "Bearer {$plain}"])->assertOk();

    expect($endpoint->refresh()->url)->toBe('https://hooks.example.com/new')
        ->and($endpoint->created_by_user_id)->toBe($this->clerk->id)
        ->and($endpoint->created_by_api_key_id)->toBe($key->id);
});

// ---- what was already waiting ----------------------------------------------------------

it('drops what was waiting when the endpoint passes to someone else', function (Closure $takeOver, array $attributes) {
    $endpoint = makeWebhookEndpoint($this->company, $attributes + ['created_by_user_id' => $this->owner->id, 'events' => ['invoices.*']]);
    $retry = waitingWebhookDelivery($endpoint);
    $untried = waitingWebhookDelivery($endpoint, attempts: 0);

    $takeOver($this, $endpoint);
    expect($endpoint->refresh()->created_by_user_id)->toBe($this->clerk->id);

    // Even when it all comes due, the owner's events never reach the clerk.
    $this->travel(1)->hours();
    $this->artisan('webhooks:dispatch')->assertSuccessful();

    Http::assertNothingSent();
    expect($retry->refresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($retry->error)->toBe('The address answered 503.')
        ->and($retry->next_attempt_at)->toBeNull()
        ->and($untried->refresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($untried->error)->toBe('The endpoint passed to someone else before this could be sent.');
})->with([
    'a new address' => [fn ($test, $endpoint) => ($test->pageFor)($test->clerk)->call('openEdit', $endpoint->id)->set('url', 'https://hooks.example.com/clerk')->call('save')->assertHasNoErrors(), []],
    'added events' => [fn ($test, $endpoint) => ($test->pageFor)($test->clerk)->call('openEdit', $endpoint->id)->set('scope', 'all')->call('save')->assertHasNoErrors(), []],
    'turned back on' => [fn ($test, $endpoint) => ($test->pageFor)($test->clerk)->call('resume', $endpoint->id), ['status' => 'disabled', 'disabled_at' => '2026-12-18 10:00:00']],
]);

it('goes on sending what was waiting when the same person changes the address', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['created_by_user_id' => $this->owner->id]);
    $delivery = waitingWebhookDelivery($endpoint);

    ($this->pageFor)($this->owner)->call('openEdit', $endpoint->id)->set('url', 'https://hooks.example.com/moved')->call('save')->assertHasNoErrors();

    $this->travel(1)->hours();
    $this->artisan('webhooks:dispatch')->assertSuccessful();

    expect($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Succeeded);
    Http::assertSent(fn ($request) => $request->url() === 'https://hooks.example.com/moved');
});

it('leaves what is waiting for an endpoint alone when another key tries to take it over', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['created_by_user_id' => $this->owner->id]);
    $delivery = waitingWebhookDelivery($endpoint);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Clerk\'s', $this->clerk->id, ['webhook-endpoints:write']);

    $this->patchJson("/api/v1/webhook-endpoints/{$endpoint->id}", ['url' => 'https://hooks.example.com/clerk'], ['Authorization' => "Bearer {$plain}"])->assertNotFound();

    expect($endpoint->refresh()->url)->toBe('https://hooks.example.com/lineledger')
        ->and($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Pending);
});

it('doesn\'t bring a delivery back to life when it was dropped while its attempt was out', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['created_by_user_id' => $this->owner->id]);
    $delivery = waitingWebhookDelivery($endpoint);

    Http::swap(new Factory);
    Http::fake(function () use ($endpoint) {
        app(SaveWebhookEndpoint::class)->handle($this->company, ['url' => 'https://hooks.example.com/admin'], WebhookEndpoint::query()->withoutGlobalScopes()->findOrFail($endpoint->id), actAsCompanyOwner($this->company));

        return Http::response('', 503);
    });
    app(WebhookSender::class)->attempt($delivery->id, 1);

    expect($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->next_attempt_at)->toBeNull();
});

// ---- asked again at every attempt --------------------------------------------------------

it('stops a retry its endpoint may no longer be sent, before sending it, and says why', function (Closure $setUp, Closure $lose, string $reason) {
    $endpoint = $setUp($this);
    $delivery = waitingWebhookDelivery($endpoint, 'customers');

    // The permission is what decides: with it, the retry goes out.
    $control = waitingWebhookDelivery($endpoint, 'customers');
    app(WebhookSender::class)->attempt($control->id, 1);
    expect($control->refresh()->status)->toBe(WebhookDeliveryStatus::Succeeded);

    $lose($this, $endpoint);
    app(PermissionResolver::class)->flush();

    app(WebhookSender::class)->attempt($delivery->id, 1);

    Http::assertSentCount(1);
    expect($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->error)->toContain($reason)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->next_attempt_at)->toBeNull()
        // Not the receiver's fault: it doesn't count towards switching it off.
        ->and($endpoint->refresh()->consecutive_failures)->toBe(0);
})->with(function () {
    $byMember = fn ($test) => makeWebhookEndpoint($test->company, ['created_by_user_id' => $test->clerk->id]);
    $byKey = function ($test) {
        ['key' => $test->key] = CompanyApiKey::mint($test->company, 'Shop', $test->clerk->id, ['customers:read', 'webhook-endpoints:write']);

        return makeWebhookEndpoint($test->company, ['created_by_user_id' => $test->clerk->id, 'created_by_api_key_id' => $test->key->id]);
    };
    $noView = fn ($test) => RolePermission::query()->withoutGlobalScopes()->where('company_id', $test->company->id)->where('activity', Activity::Customers->value)->delete();

    return [
        'their role was narrowed' => [$byMember, $noView, 'no longer sent events about customers'],
        'they left the organization' => [$byMember, fn ($test) => $test->company->memberships()->where('user_id', $test->clerk->id)->delete(), 'no longer sent events about customers'],
        'their account was disabled' => [$byMember, fn ($test) => $test->clerk->forceFill(['disabled_at' => now()])->save(), 'no longer sent events about customers'],
        'the key\'s scopes were narrowed' => [$byKey, fn ($test) => $test->key->forceFill(['abilities' => ['webhook-endpoints:write']])->save(), 'no longer sent events about customers'],
        'the key\'s creator lost the permission' => [$byKey, $noView, 'no longer sent events about customers'],
        'the key expired' => [$byKey, fn ($test) => $test->key->forceFill(['expires_at' => now()->subSecond()])->save(), 'has expired or been revoked'],
        'the key was revoked' => [$byKey, fn ($test) => $test->key->forceFill(['revoked_at' => now()])->save(), 'has expired or been revoked'],
        'it passed to someone who may see less' => [
            fn ($test) => makeWebhookEndpoint($test->company, ['created_by_user_id' => $test->owner->id]),
            function ($test, $endpoint) use ($noView): void {
                $noView($test);
                // However that came about, and whatever it left waiting.
                WebhookEndpoint::query()->withoutGlobalScopes()->whereKey($endpoint->id)->toBase()->update(['created_by_user_id' => $test->clerk->id]);
            },
            'no longer sent events about customers',
        ],
    ];
});

it('refuses to send again, or to test, what the endpoint may no longer be sent', function () {
    ['key' => $key] = CompanyApiKey::mint($this->company, 'Shop', $this->owner->id);
    $endpoint = makeWebhookEndpoint($this->company, ['created_by_user_id' => $this->owner->id, 'created_by_api_key_id' => $key->id]);
    $sent = waitingWebhookDelivery($endpoint);
    $sent->forceFill(['status' => 'succeeded', 'next_attempt_at' => null])->saveQuietly();

    $key->forceFill(['expires_at' => now()->subDay()])->save();

    $page = ($this->pageFor)($this->owner)->call('showDeliveries', $endpoint->id)->call('sendAgain', $sent->id);
    expect(toastedText($page))->toContain('has expired or been revoked')
        ->and(fn () => app(RedeliverWebhook::class)->handle($sent))->toThrow(WebhookSendRefused::class)
        ->and(fn () => app(SendWebhookPing::class)->handle($endpoint))->toThrow(WebhookSendRefused::class, 'Pause the endpoint and turn it back on to take it over.')
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(1);

    // Doing what it says works.
    ($this->pageFor)($this->owner)->call('pause', $endpoint->id)->call('resume', $endpoint->id)->call('sendAgain', $sent->id);
    Http::assertSentCount(1);
});

it('asks again when a re-send is sent, not only when the button is pressed', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['created_by_user_id' => $this->clerk->id]);
    $sent = waitingWebhookDelivery($endpoint, 'customers');
    $sent->forceFill(['status' => 'succeeded', 'next_attempt_at' => null])->saveQuietly();

    Queue::fake([DeliverWebhook::class]);
    $again = app(RedeliverWebhook::class)->handle($sent);

    RolePermission::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->where('activity', Activity::Customers->value)->delete();
    app(PermissionResolver::class)->flush();
    Queue::pushed(DeliverWebhook::class)->each(fn (DeliverWebhook $job) => app()->call([$job, 'handle']));

    Http::assertNothingSent();
    expect($again->refresh()->status)->toBe(WebhookDeliveryStatus::Failed);
});
