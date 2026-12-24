<?php

use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Enums\PermissionAction;
use App\Enums\SecurityEvent;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Models\Company;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Access\Grant;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| Settings → Webhooks
|--------------------------------------------------------------------------
| The page beside API keys where an organization manages its webhook
| endpoints. HTTP is faked and host names resolve from a table.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    $this->answer = 200;
    Http::fake(['hooks.example.com/*' => fn () => Http::response('', $this->answer)]);
    fakeWebhookDns();

    $this->company = Company::factory()->create(['name' => 'Northwind Trading']);
    $this->owner = User::factory()->create(['email_verified_at' => now()]);
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);

    session(['auth.password_confirmed_at' => time()]);

    $this->page = fn (?User $as = null) => Livewire::actingAs($as ?? $this->owner)->test('pages::settings.webhooks', ['company' => $this->company]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

// ---- who gets in ----------------------------------------------------------------

it('opens for the owner, with the empty state and a link from the settings menu', function () {
    $this->actingAs($this->owner)
        ->get(route('settings.webhooks', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSee('Webhooks')
        ->assertSee('No webhook endpoints yet')
        ->assertSeeHtml('data-test="webhook-create"')
        ->assertSeeHtml('data-test="nav-webhooks"');
});

it('keeps the page from a member whose role doesn\'t include API keys, and out of their menu', function () {
    $member = grantedMember($this->company, [Activity::Preferences->value => Grant::full()]);

    $this->actingAs($member)
        ->get(route('settings.webhooks', ['company' => $this->company->slug]))
        ->assertForbidden();

    // Another settings page they can open, with the same menu.
    $this->actingAs($member)
        ->get(route('settings.invoices', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertDontSeeHtml('data-test="nav-webhooks"');
});

it('keeps the page from someone who isn\'t in the organization', function () {
    $stranger = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($stranger)
        ->get(route('settings.webhooks', ['company' => $this->company->slug]))
        ->assertForbidden();
});

it('asks for the step-up confirmation first, like the security page', function () {
    session()->forget('auth.password_confirmed_at');

    $this->actingAs($this->owner)
        ->get(route('settings.webhooks', ['company' => $this->company->slug]))
        ->assertRedirect();
});

it('links to the page from the API keys panel', function () {
    $this->owner->switchCompany($this->company);

    Livewire::actingAs($this->owner)
        ->test('pages::settings.api-keys')
        ->assertSeeHtml('data-test="api-keys-webhooks-link"')
        ->assertSeeHtml(route('settings.webhooks', ['company' => $this->company->slug]));
});

it('lets a view-only member read the list and the log, and nothing else', function () {
    $viewer = grantedMember($this->company, [Activity::ApiKeys->value => Grant::partial(PermissionAction::View)]);
    $endpoint = makeWebhookEndpoint($this->company, ['description' => 'Shop']);

    $this->actingAs($viewer)
        ->get(route('settings.webhooks', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSee('Shop')
        ->assertDontSeeHtml('data-test="webhook-create"')
        ->assertDontSeeHtml('data-test="webhook-pause"')
        ->assertDontSeeHtml('data-test="webhook-rotate"')
        ->assertDontSeeHtml('data-test="webhook-delete"')
        ->assertSeeHtml('data-test="webhook-deliveries"');

    ($this->page)($viewer)->call('showDeliveries', $endpoint->id)->assertOk()->assertSet('showDeliveriesModal', true);

    ($this->page)($viewer)->set('url', 'https://hooks.example.com/new')->call('save')->assertForbidden();
    ($this->page)($viewer)->call('pause', $endpoint->id)->assertForbidden();
    ($this->page)($viewer)->call('resume', $endpoint->id)->assertForbidden();
    ($this->page)($viewer)->call('rotate', $endpoint->id)->assertForbidden();
    ($this->page)($viewer)->call('sendTest', $endpoint->id)->assertForbidden();
    ($this->page)($viewer)->call('delete', $endpoint->id)->assertForbidden();

    expect($endpoint->refresh()->status)->toBe(WebhookEndpointStatus::Active)
        ->and($endpoint->secret)->toBe('whsec_test')
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(1);
    Http::assertNothingSent();
});

it('asks for each action\'s own permission: create to add, modify to change, delete to delete', function () {
    $endpoint = makeWebhookEndpoint($this->company);
    $creator = grantedMember($this->company, [Activity::ApiKeys->value => Grant::partial(PermissionAction::View, PermissionAction::Create)]);
    $editor = grantedMember($this->company, [Activity::ApiKeys->value => Grant::partial(PermissionAction::View, PermissionAction::Modify)]);

    ($this->page)($creator)->set('url', 'https://hooks.example.com/new')->call('save')->assertHasNoErrors();
    ($this->page)($creator)->call('pause', $endpoint->id)->assertForbidden();
    ($this->page)($creator)->call('openEdit', $endpoint->id)->set('description', 'Renamed')->call('save')->assertForbidden();
    ($this->page)($creator)->call('delete', $endpoint->id)->assertForbidden();

    ($this->page)($editor)->set('url', 'https://hooks.example.com/another')->call('save')->assertForbidden();
    ($this->page)($editor)->call('openEdit', $endpoint->id)->set('description', 'Renamed')->call('save')->assertHasNoErrors();
    ($this->page)($editor)->call('pause', $endpoint->id)->assertOk();
    ($this->page)($editor)->call('delete', $endpoint->id)->assertForbidden();

    expect($endpoint->refresh()->description)->toBe('Renamed')
        ->and($endpoint->status)->toBe(WebhookEndpointStatus::Paused)
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(2);
});

// ---- create and edit ---------------------------------------------------------------

it('adds an endpoint for every event and shows its secret once', function () {
    $page = ($this->page)()
        ->call('openCreate')
        ->set('url', 'https://hooks.example.com/lineledger')
        ->set('description', 'Online store')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('secret', fn (?string $secret) => is_string($secret) && str_starts_with($secret, 'whsec_'))
        ->assertSeeHtml('data-test="webhook-secret"')
        ->assertSee('This is the only time it is shown');

    $endpoint = WebhookEndpoint::query()->withoutGlobalScopes()->sole();

    expect($endpoint->company_id)->toBe($this->company->id)
        ->and($endpoint->created_by_user_id)->toBe($this->owner->id)
        ->and($endpoint->url)->toBe('https://hooks.example.com/lineledger')
        ->and($endpoint->events)->toBe(['*'])
        ->and($endpoint->status)->toBe(WebhookEndpointStatus::Active);

    $page->assertSet('secret', $endpoint->secret)
        ->call('closeEndpointModal')
        ->assertSet('secret', null)
        ->assertDontSee($endpoint->secret)
        ->assertSee('Online store')
        ->assertSee('All events');

    // Opening the page again never shows it.
    ($this->page)()->assertDontSee($endpoint->secret)->call('openEdit', $endpoint->id)->assertDontSee($endpoint->secret);

    $log = SecurityLog::query()->where('event', SecurityEvent::WebhookEndpointCreated->value)->sole();

    expect($log->user_id)->toBe($this->owner->id)
        ->and($log->company_id)->toBe($this->company->id)
        ->and($log->metadata)->toMatchArray(['webhook_endpoint_id' => $endpoint->id, 'host' => 'hooks.example.com', 'via' => 'web']);
});

it('adds an endpoint for selected events only', function () {
    ($this->page)()
        ->call('openCreate')
        ->set('url', 'https://hooks.example.com/lineledger')
        ->set('scope', 'selected')
        ->assertSeeHtml('data-test="webhook-events"')
        ->assertSee('Sales orders')
        ->call('save')
        ->assertHasErrors('events')
        ->set('events', ['invoices.created', 'invoices.updated', 'customers.deleted'])
        ->call('save')
        ->assertHasNoErrors();

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->sole()->events)->toBe(['invoices.created', 'invoices.updated', 'customers.deleted']);
});

it('refuses an address the server must not call, with the reason beside the field', function (string $url, string $message) {
    ($this->page)()
        ->call('openCreate')
        ->set('url', $url)
        ->call('save')
        ->assertHasErrors('url')
        ->assertSee($message);

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(0);
})->with([
    ['http://hooks.example.com/in', 'The address must start with https://.'],
    ['https://192.168.1.10/in', 'Enter an address that can be reached on the public internet.'],
    ['https://169.254.169.254/latest', 'Enter an address that can be reached on the public internet.'],
    ['https://unknown.example.com/in', 'Enter an address that can be reached on the public internet.'],
    ['https://hooks.example.com./in', 'Enter a full web address'],
]);

it('edits an endpoint\'s address, description and events', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['description' => 'Shop', 'events' => ['invoices.*']]);

    ($this->page)()
        ->call('openEdit', $endpoint->id)
        ->assertSet('url', 'https://hooks.example.com/lineledger')
        ->assertSet('scope', 'selected')
        // invoices.* shows as its three boxes ticked.
        ->assertSet('events', ['invoices.created', 'invoices.updated', 'invoices.deleted'])
        ->set('url', 'https://hooks.example.com/v2')
        ->set('description', 'Shop v2')
        ->set('scope', 'all')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showEndpointModal', false)
        ->assertSet('secret', null);

    $endpoint->refresh();

    expect($endpoint->url)->toBe('https://hooks.example.com/v2')
        ->and($endpoint->description)->toBe('Shop v2')
        ->and($endpoint->events)->toBe(['*'])
        ->and($endpoint->secret)->toBe('whsec_test')
        ->and(SecurityLog::query()->where('event', SecurityEvent::WebhookEndpointUpdated->value)->count())->toBe(1);
});

it('won\'t add more endpoints than the organization may have', function () {
    config(['webhooks.max_endpoints' => 1]);
    makeWebhookEndpoint($this->company);

    ($this->page)()
        ->assertSee('the most it can have')
        ->set('url', 'https://hooks.example.com/second')
        ->call('save')
        ->assertHasErrors('url');

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('keeps creating, rotating, re-pointing and turning on behind two-factor authentication where the installation asks for it', function () {
    config(['security.two_factor_required_for' => ['api']]);
    $endpoint = makeWebhookEndpoint($this->company);
    $paused = makeWebhookEndpoint($this->company, ['status' => 'paused', 'url' => 'https://hooks.example.com/paused']);
    $disabled = makeWebhookEndpoint($this->company, ['status' => 'disabled', 'disabled_at' => now(), 'url' => 'https://hooks.example.com/disabled']);

    ($this->page)()
        ->assertSeeHtml('data-test="two-factor-required-api"')
        ->set('url', 'https://hooks.example.com/new')
        ->call('save');

    ($this->page)()->call('rotate', $endpoint->id)->assertSet('secret', null);
    ($this->page)()->call('openEdit', $endpoint->id)->set('url', 'https://hooks.example.com/moved')->call('save');
    ($this->page)()->call('resume', $paused->id);
    ($this->page)()->call('resume', $disabled->id);

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(3)
        ->and($endpoint->refresh()->secret)->toBe('whsec_test')
        ->and($endpoint->url)->toBe('https://hooks.example.com/lineledger')
        ->and($paused->refresh()->status)->toBe(WebhookEndpointStatus::Paused)
        ->and($disabled->refresh()->status)->toBe(WebhookEndpointStatus::Disabled);

    // Stopping one, and changes that send nothing anywhere new, need no more
    // than the permission.
    ($this->page)()->call('pause', $endpoint->id);
    ($this->page)()->call('openEdit', $paused->id)->set('description', 'Renamed')->call('save')->assertHasNoErrors();

    expect($endpoint->refresh()->status)->toBe(WebhookEndpointStatus::Paused)
        ->and($paused->refresh()->description)->toBe('Renamed');

    $this->owner->forceFill([
        'two_factor_secret' => encrypt('secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    ($this->page)()
        ->assertDontSeeHtml('data-test="two-factor-required-api"')
        ->set('url', 'https://hooks.example.com/new')
        ->call('save')
        ->assertHasNoErrors();
    ($this->page)()->call('resume', $paused->id);
    ($this->page)()->call('openEdit', $endpoint->id)->set('url', 'https://hooks.example.com/moved')->call('save')->assertHasNoErrors();

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(4)
        ->and($paused->refresh()->status)->toBe(WebhookEndpointStatus::Active)
        ->and($endpoint->refresh()->url)->toBe('https://hooks.example.com/moved');
});

// ---- the actions ---------------------------------------------------------------------

it('pauses and resumes an endpoint', function () {
    $endpoint = makeWebhookEndpoint($this->company);

    ($this->page)()->call('pause', $endpoint->id)->assertSee('Paused')->assertSeeHtml('data-test="webhook-resume"');
    expect($endpoint->refresh()->status)->toBe(WebhookEndpointStatus::Paused);

    ($this->page)()->call('resume', $endpoint->id)->assertSeeHtml('data-test="webhook-pause"');
    expect($endpoint->refresh()->status)->toBe(WebhookEndpointStatus::Active);

    $changes = SecurityLog::query()->where('event', SecurityEvent::WebhookEndpointUpdated->value)->orderBy('id')->get();

    expect($changes)->toHaveCount(2)
        ->and($changes[0]->metadata)->toMatchArray(['status_from' => 'active', 'status_to' => 'paused', 'via' => 'web'])
        ->and($changes[1]->metadata)->toMatchArray(['status_from' => 'paused', 'status_to' => 'active']);
});

it('shows why an endpoint was switched off and turns it back on', function () {
    $endpoint = makeWebhookEndpoint($this->company, [
        'status' => 'disabled', 'disabled_at' => now(), 'consecutive_failures' => 20, 'failing_since' => now()->subDays(2),
        'last_failure_at' => now(), 'last_failure_reason' => 'The address answered 503.',
    ]);

    ($this->page)()
        ->assertSee('Disabled')
        ->assertSee('Switched off after failing for too long')
        ->assertSee('The address answered 503.')
        ->assertSee('20 failed attempts in a row, failing since 2 days ago')
        ->assertSee('has failed 20 times in a row and has been failing for 24 hours')
        ->assertDontSeeHtml('data-test="webhook-test"')
        ->call('resume', $endpoint->id)
        ->assertSee('Active')
        ->assertDontSee('Switched off after failing for too long');

    $endpoint->refresh();

    expect($endpoint->status)->toBe(WebhookEndpointStatus::Active)
        ->and($endpoint->consecutive_failures)->toBe(0)
        ->and($endpoint->failing_since)->toBeNull()
        ->and($endpoint->disabled_at)->toBeNull();
});

it('rotates the signing secret and shows the new one once', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['secret' => 'whsec_old']);

    $page = ($this->page)()->call('rotate', $endpoint->id);
    $new = $endpoint->refresh()->secret;

    expect($new)->toStartWith('whsec_')->not->toBe('whsec_old');

    $page->assertSet('secret', $new)
        ->assertSet('showEndpointModal', true)
        ->assertSee('Signing secret rotated')
        ->call('closeEndpointModal')
        ->assertDontSee($new);

    expect(SecurityLog::query()->where('event', SecurityEvent::WebhookEndpointSecretRotated->value)->count())->toBe(1);
});

it('sends a test event and says how it went', function () {
    $endpoint = makeWebhookEndpoint($this->company);

    ($this->page)()->call('sendTest', $endpoint->id)->assertOk();

    Http::assertSent(fn ($request) => $request->url() === 'https://hooks.example.com/lineledger' && $request->header('LineLedger-Event')[0] === 'ping');

    $delivery = WebhookDelivery::query()->withoutGlobalScopes()->sole();

    expect($delivery->event_type)->toBe('ping')
        ->and($delivery->status)->toBe(WebhookDeliveryStatus::Succeeded)
        ->and($delivery->company_id)->toBe($this->company->id);

    $this->answer = 500;
    ($this->page)()->call('sendTest', $endpoint->id)->assertOk();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->latest('id')->first()->status)->toBe(WebhookDeliveryStatus::Failed)
        // A failed test doesn't count towards switching the endpoint off.
        ->and($endpoint->refresh()->consecutive_failures)->toBe(0);
});

it('lists an endpoint\'s recent deliveries and sends one again', function () {
    $endpoint = makeWebhookEndpoint($this->company);
    $failed = WebhookDelivery::query()->create([
        'company_id' => $this->company->id, 'webhook_endpoint_id' => $endpoint->id, 'event_id' => 'evt_first', 'event_type' => 'invoices.updated',
        'payload' => '{"id":"evt_first","type":"invoices.updated","created_at":"2026-12-19T17:03:11Z","data":{"resource":"invoices","id":901,"row_version":7,"document_number":"INV-000123","url":"http://localhost/api/v1/invoices/901"}}',
        'status' => 'failed', 'attempts' => 9, 'response_status' => 503, 'error' => 'The address answered 503.',
    ]);

    $page = ($this->page)()
        ->call('showDeliveries', $endpoint->id)
        ->assertSet('showDeliveriesModal', true)
        ->assertSeeHtml('data-test="webhook-delivery-list"')
        ->assertSee('invoices.updated')
        ->assertSee('INV-000123')
        ->assertSee('The address answered 503.')
        ->assertSee('9 attempts')
        ->assertSeeHtml('data-test="webhook-send-again"');

    $page->call('sendAgain', $failed->id)->assertOk();

    $again = WebhookDelivery::query()->withoutGlobalScopes()->latest('id')->first();

    expect($again->id)->not->toBe($failed->id)
        // The same event and body, as a new delivery.
        ->and($again->event_id)->toBe('evt_first')
        ->and($again->payload)->toBe($failed->payload)
        ->and($again->status)->toBe(WebhookDeliveryStatus::Succeeded)
        ->and($failed->refresh()->status)->toBe(WebhookDeliveryStatus::Failed);

    Http::assertSent(fn ($request) => $request->header('LineLedger-Delivery')[0] === (string) $again->id && $request->body() === $failed->payload);
});

it('shows a member only the deliveries about records they may view, and sends only those again', function () {
    $endpoint = makeWebhookEndpoint($this->company);
    $delivery = fn (string $resource, string $number): WebhookDelivery => WebhookDelivery::query()->create([
        'company_id' => $this->company->id, 'webhook_endpoint_id' => $endpoint->id, 'event_id' => 'evt_'.$resource, 'event_type' => $resource.'.updated', 'resource' => $resource,
        'payload' => json_encode(['id' => 'evt_'.$resource, 'type' => $resource.'.updated', 'created_at' => '2026-12-19T17:03:11Z', 'data' => ['resource' => $resource, 'id' => 7, 'row_version' => 2, 'document_number' => $number]]),
        'status' => 'succeeded', 'attempts' => 1, 'response_status' => 200,
    ]);
    $invoice = $delivery('invoices', 'INV-000123');
    $bill = $delivery('bills', 'BILL-000045');
    $ping = WebhookDelivery::query()->create([
        'company_id' => $this->company->id, 'webhook_endpoint_id' => $endpoint->id, 'event_id' => 'evt_ping', 'event_type' => 'ping', 'resource' => null,
        'payload' => '{"id":"evt_ping","type":"ping","created_at":"2026-12-19T17:03:11Z","data":{"webhook_endpoint_id":1}}', 'status' => 'succeeded', 'attempts' => 1, 'response_status' => 200,
    ]);

    // May manage webhooks and see bills, but not invoices.
    $member = grantedMember($this->company, [
        Activity::ApiKeys->value => Grant::full(),
        Activity::Bills->value => Grant::partial(PermissionAction::View),
    ]);

    ($this->page)($member)
        ->call('showDeliveries', $endpoint->id)
        ->assertSee('BILL-000045')
        ->assertSee('bills.updated')
        ->assertSee('ping')
        ->assertDontSee('INV-000123')
        ->assertDontSee('invoices.updated')
        ->call('sendAgain', $bill->id)
        ->assertOk();

    ($this->page)($member)->call('sendAgain', $invoice->id)->assertNotFound();

    // The owner sees them all.
    ($this->page)()->call('showDeliveries', $endpoint->id)->assertSee('INV-000123')->assertSee('BILL-000045');

    expect(WebhookDelivery::query()->withoutGlobalScopes()->where('event_id', 'evt_invoices')->count())->toBe(1)
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->where('event_id', 'evt_bills')->count())->toBe(2)
        ->and($ping->refresh()->status)->toBe(WebhookDeliveryStatus::Succeeded);
});

it('won\'t send again an event the endpoint may no longer be told about', function () {
    $clerk = grantedMember($this->company, [Activity::ApiKeys->value => Grant::full()]);
    $endpoint = makeWebhookEndpoint($this->company, ['created_by_user_id' => $clerk->id]);
    $old = WebhookDelivery::query()->create([
        'company_id' => $this->company->id, 'webhook_endpoint_id' => $endpoint->id, 'event_id' => 'evt_old', 'event_type' => 'invoices.updated', 'resource' => 'invoices',
        'payload' => '{"id":"evt_old","type":"invoices.updated","created_at":"2026-12-19T17:03:11Z","data":{"resource":"invoices","id":7,"row_version":2,"document_number":"INV-000123"}}',
        'status' => 'succeeded', 'attempts' => 1, 'response_status' => 200,
    ]);

    // The owner can see the row, but the endpoint answers to someone who
    // can't read invoices: it isn't sent there.
    ($this->page)()->call('sendAgain', $old->id)->assertOk();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(1);
    Http::assertNothingSent();
});

it('allows a handful of test events and re-sends a minute for the organization', function () {
    config(['webhooks.manual_sends_per_minute' => 3]);
    $endpoint = makeWebhookEndpoint($this->company);

    foreach (range(1, 3) as $n) {
        ($this->page)()->call('sendTest', $endpoint->id)->assertOk();
    }

    $first = WebhookDelivery::query()->withoutGlobalScopes()->orderBy('id')->firstOrFail();

    // The allowance is shared by both buttons, and by everyone in the organization.
    ($this->page)()->call('sendTest', $endpoint->id)->assertOk();
    ($this->page)()->call('sendAgain', $first->id)->assertOk();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(3);
    Http::assertSentCount(3);

    $this->travel(61)->seconds();
    ($this->page)()->call('sendTest', $endpoint->id)->assertOk();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(4);
});

it('says so when asked to send to an endpoint that isn\'t active', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['status' => 'paused']);
    $old = WebhookDelivery::query()->create([
        'company_id' => $this->company->id, 'webhook_endpoint_id' => $endpoint->id, 'event_id' => 'evt_old', 'event_type' => 'invoices.updated',
        'payload' => '{}', 'status' => 'failed', 'attempts' => 1,
    ]);

    ($this->page)()->call('sendTest', $endpoint->id)->assertOk();
    ($this->page)()->call('sendAgain', $old->id)->assertOk();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(1);
    Http::assertNothingSent();
});

it('deletes an endpoint with its log', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['description' => 'Old shop']);
    ($this->page)()->call('sendTest', $endpoint->id);

    ($this->page)()->call('delete', $endpoint->id)->assertDontSee('Old shop')->assertSee('No webhook endpoints yet');

    expect(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(SecurityLog::query()->where('event', SecurityEvent::WebhookEndpointDeleted->value)->count())->toBe(1);
});

// ---- other organizations ----------------------------------------------------------------

it('never shows or acts on another organization\'s endpoints', function () {
    $other = Company::factory()->create();
    $theirs = makeWebhookEndpoint($other, ['description' => 'Not yours', 'secret' => 'whsec_theirs']);
    $theirDelivery = WebhookDelivery::query()->create([
        'company_id' => $other->id, 'webhook_endpoint_id' => $theirs->id, 'event_id' => 'evt_theirs', 'event_type' => 'invoices.updated',
        'payload' => '{}', 'status' => 'failed', 'attempts' => 1,
    ]);

    ($this->page)()->assertDontSee('Not yours');

    foreach (['pause', 'resume', 'rotate', 'sendTest', 'delete', 'showDeliveries', 'openEdit'] as $method) {
        ($this->page)()->call($method, $theirs->id)->assertNotFound();
    }

    ($this->page)()->call('sendAgain', $theirDelivery->id)->assertNotFound();

    expect($theirs->refresh()->status)->toBe(WebhookEndpointStatus::Active)
        ->and($theirs->secret)->toBe('whsec_theirs')
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(1);
    Http::assertNothingSent();
});
