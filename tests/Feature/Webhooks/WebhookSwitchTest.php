<?php

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Http\Middleware\EnsureWebhooksEnabled;
use App\Http\Middleware\RequireTwoFactorConfirmation;
use App\Jobs\DeliverWebhook;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\PaymentTerm;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookEventRecorder;
use App\Support\Api\ProblemType;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| WEBHOOKS_ENABLED
|--------------------------------------------------------------------------
| Whoever hosts an installation can turn outbound webhooks off at once. Off
| means no request of any kind leaves, whatever is already on the queue, and
| nothing of the feature is reachable. Nothing is deleted, so it can be turned
| back on.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake(['hooks.example.com/*' => Http::response('', 204)]);
    $this->dns = fakeWebhookDns();
    Queue::fake([DeliverWebhook::class]);
    Carbon::setTestNow('2026-12-19 10:00:00');

    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    $this->endpoint = makeWebhookEndpoint($this->company);
    $this->steppedUp = ['auth.password_confirmed_at' => now()->getTimestamp(), RequireTwoFactorConfirmation::CONFIRMED_AT => now()->getTimestamp()];
    $this->pageUrl = route('settings.webhooks', ['company' => $this->company->slug]);
});

afterEach(function () {
    Carbon::setTestNow();
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * A change to a record, as the end of the request that made it leaves it.
 */
function changeWhileWebhooksAre(bool $on): void
{
    config(['webhooks.enabled' => $on]);

    app()->instance('current_company', test()->company);
    PaymentTerm::create(['name' => 'Net '.uniqid(), 'days' => 10]);
    flushWebhookEvents();
}

/**
 * Run the jobs that were queued, the way a worker with today's settings would.
 */
function runQueuedWebhookJobs(int $from = 0): void
{
    foreach (Queue::pushed(DeliverWebhook::class)->slice($from) as $job) {
        app()->call([$job, 'handle']);
    }
}

function onlyWebhookDelivery(): WebhookDelivery
{
    return WebhookDelivery::query()->withoutGlobalScopes()->sole();
}

it('is on unless the operator turns it off', function () {
    expect(config('webhooks.enabled'))->toBeTrue();

    $before = $_SERVER['WEBHOOKS_ENABLED'] ?? null;

    try {
        $_SERVER['WEBHOOKS_ENABLED'] = 'false';
        expect((require config_path('webhooks.php'))['enabled'])->toBeFalse();

        $_SERVER['WEBHOOKS_ENABLED'] = 'true';
        expect((require config_path('webhooks.php'))['enabled'])->toBeTrue();
    } finally {
        if ($before === null) {
            unset($_SERVER['WEBHOOKS_ENABLED']);
        } else {
            $_SERVER['WEBHOOKS_ENABLED'] = $before;
        }
    }
});

it('is read from config everywhere, so a cached config works', function () {
    $files = Finder::create()->files()->name('*.php')->contains('/env\(\s*[\'"]WEBHOOKS_/')
        ->in([app_path(), base_path('bootstrap'), base_path('routes'), resource_path('views'), config_path()])
        ->exclude('cache');

    expect(array_values(array_map(fn (SplFileInfo $file): string => $file->getFilename(), iterator_to_array($files))))->toEqualCanonicalizing(['queue.php', 'webhooks.php']);
});

// ---- nothing is sent ---------------------------------------------------------------

it('sends nothing for a job that was queued before it was turned off, and leaves the delivery waiting', function () {
    changeWhileWebhooksAre(true);
    Queue::assertPushed(DeliverWebhook::class, 1);

    config(['webhooks.enabled' => false]);
    $lookups = count($this->dns->lookups);
    runQueuedWebhookJobs();

    Http::assertNothingSent();
    $delivery = onlyWebhookDelivery();
    expect($delivery->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->attempts)->toBe(0)
        ->and($delivery->queued_at)->toBeNull()
        ->and(count($this->dns->lookups))->toBe($lookups);
    Queue::assertPushed(DeliverWebhook::class, 1);
});

it('sends no retry while it is off', function () {
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    Http::fake(['hooks.example.com/*' => Http::response('', 503)]);

    changeWhileWebhooksAre(true);
    runQueuedWebhookJobs();
    Http::assertSentCount(1);
    expect(onlyWebhookDelivery()->attempts)->toBe(1);

    config(['webhooks.enabled' => false]);
    $this->travel(2)->minutes();
    $this->artisan('webhooks:dispatch')->assertSuccessful();
    app()->call([new DeliverWebhook(onlyWebhookDelivery()->id, 1), 'handle']);

    Http::assertSentCount(1);
    Queue::assertPushed(DeliverWebhook::class, 1);
    expect(onlyWebhookDelivery()->attempts)->toBe(1);
});

it('sends no test event and nothing again from the log while it is off', function () {
    changeWhileWebhooksAre(true);
    runQueuedWebhookJobs();
    Http::assertSentCount(1);

    // The page was open when the switch was thrown; its route is closed too
    // (below), and the actions behind its buttons refuse on their own.
    $page = Livewire::actingAs($this->owner)->test('pages::settings.webhooks', ['company' => $this->company]);
    config(['webhooks.enabled' => false]);
    $page->call('sendTest', $this->endpoint->id);
    $page->call('sendAgain', onlyWebhookDelivery()->id);

    Http::assertSentCount(1);
    Queue::assertPushed(DeliverWebhook::class, 1);
    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('records no event while it is off, even where an endpoint was known to be listening', function () {
    changeWhileWebhooksAre(true);
    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(1);

    changeWhileWebhooksAre(false);
    expect(app(WebhookEventRecorder::class)->pending())->toBe([])
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(1);
});

// ---- nothing is reachable -----------------------------------------------------------

it('takes the page, its menu entry and the links to it away', function () {
    $invoices = route('settings.invoices', ['company' => $this->company->slug]);
    $this->owner->switchCompany($this->company);

    $this->actingAs($this->owner)->withSession($this->steppedUp)->get($this->pageUrl)->assertOk();
    $this->get($invoices)->assertOk()->assertSeeHtml('data-test="nav-webhooks"');

    config(['webhooks.enabled' => false]);

    $this->get($this->pageUrl)->assertNotFound();
    $this->get($invoices)->assertOk()->assertDontSeeHtml('data-test="nav-webhooks"');
    Livewire::actingAs($this->owner)->test('pages::settings.api-keys')
        ->assertDontSeeHtml('data-test="api-keys-webhooks"')
        ->call('openCreateModal')
        ->assertDontSeeHtml('data-test="api-key-scope-webhook-endpoints"');
});

it('closes a page that was already open', function () {
    $snapshot = livewireReplayCapture($this->owner, $this->pageUrl, 'pages::settings.webhooks', $this->steppedUp);

    livewireReplay($snapshot, [['pause', $this->endpoint->id]])->assertOk();
    expect($this->endpoint->refresh()->status)->toBe(WebhookEndpointStatus::Paused);

    config(['webhooks.enabled' => false]);

    livewireReplay($snapshot, [['resume', $this->endpoint->id]])->assertNotFound();
    expect($this->endpoint->refresh()->status)->toBe(WebhookEndpointStatus::Paused)
        ->and(Livewire::getPersistentMiddleware())->toContain(EnsureWebhooksEnabled::class);
});

it('answers 404 to every API operation, and says why', function () {
    ['plaintext' => $plain, 'key' => $key] = CompanyApiKey::mint($this->company, 'Shop', $this->owner->id);
    $mine = makeWebhookEndpoint($this->company, ['created_by_api_key_id' => $key->id]);
    $h = ['Authorization' => "Bearer {$plain}"];
    $this->getJson("/api/v1/webhook-endpoints/{$mine->id}", $h)->assertOk();

    config(['webhooks.enabled' => false]);
    $off = fn (TestResponse $response) => assertApiProblem($response, ProblemType::NotFound, 404, 'Webhooks are turned off on this installation.');

    $base = '/api/v1/webhook-endpoints';
    $off($this->getJson($base, $h));
    $off($this->postJson($base, ['url' => 'https://nowhere.example.com/hook'], $h));
    $off($this->getJson("{$base}/{$mine->id}", $h));
    $off($this->patchJson("{$base}/{$mine->id}", ['description' => 'Renamed'], $h));
    $off($this->postJson("{$base}/{$mine->id}/ping", [], $h));
    $off($this->postJson("{$base}/{$mine->id}/rotate", [], $h));
    $off($this->getJson("{$base}/{$mine->id}/deliveries", $h));
    $off($this->deleteJson("{$base}/{$mine->id}", [], $h));

    // One that doesn't exist gets the same answer, and so does a key without the scope.
    $off($this->getJson("{$base}/999999", $h));
    ['plaintext' => $narrow] = CompanyApiKey::mint($this->company, 'Sales only', $this->owner->id, abilities: ['sales:read']);
    $off($this->getJson($base, ['Authorization' => "Bearer {$narrow}"]));

    // Nobody's address was looked up for it, and it is still there.
    expect($this->dns->lookups)->not->toContain('nowhere.example.com')
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(2)
        ->and($mine->refresh()->description)->toBeNull();
});

it('puts the switch on every webhook route of the API', function () {
    $routes = collect(Route::getRoutes()->getRoutesByName())->filter(fn ($route, string $name): bool => str_starts_with($name, 'api.v1.webhook-endpoints.'));

    expect($routes)->toHaveCount(8)
        ->and($routes->reject(fn ($route): bool => in_array(EnsureWebhooksEnabled::class, Route::gatherRouteMiddleware($route), true))->keys()->all())->toBe([]);
});

it('tells GET /me that the key can do nothing with them', function () {
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Shop', $this->owner->id);
    $h = ['Authorization' => "Bearer {$plain}"];
    $all = fn (bool $may): array => ['read' => $may, 'create' => $may, 'update' => $may, 'delete' => $may];

    $this->getJson('/api/v1/me', $h)->assertOk()->assertJsonPath('data.access.webhook-endpoints', $all(true));

    config(['webhooks.enabled' => false]);

    $this->getJson('/api/v1/me', $h)->assertOk()
        ->assertJsonPath('data.access.webhook-endpoints', $all(false))
        ->assertJsonPath('data.access.payment-terms', $all(true));
});

// ---- the scheduled commands ---------------------------------------------------------

it('queues nothing from webhooks:dispatch, and says why', function () {
    changeWhileWebhooksAre(true);
    WebhookDelivery::query()->withoutGlobalScopes()->update(['queued_at' => null]);
    config(['webhooks.enabled' => false]);

    $this->artisan('webhooks:dispatch')
        ->expectsOutputToContain('Webhooks are turned off (WEBHOOKS_ENABLED=false). Nothing was queued.')
        ->assertSuccessful();

    Queue::assertPushed(DeliverWebhook::class, 1);
});

it('still prunes the log', function () {
    changeWhileWebhooksAre(true);
    config(['webhooks.enabled' => false]);
    $this->travel(31)->days();

    $this->artisan('webhooks:prune')->assertSuccessful();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(WebhookEndpoint::query()->withoutGlobalScopes()->count())->toBe(1);
});

// ---- back on ------------------------------------------------------------------------

it('works again once it is back on, without what happened meanwhile', function () {
    changeWhileWebhooksAre(false);
    changeWhileWebhooksAre(true);

    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(1);

    runQueuedWebhookJobs();

    Http::assertSentCount(1);
    expect(onlyWebhookDelivery()->status)->toBe(WebhookDeliveryStatus::Succeeded)
        ->and($this->endpoint->refresh()->status)->toBe(WebhookEndpointStatus::Active);
});

it('sends a delivery that was waiting if its retry schedule is not over', function () {
    changeWhileWebhooksAre(true);
    config(['webhooks.enabled' => false]);
    runQueuedWebhookJobs();

    $this->travel(23)->hours();
    config(['webhooks.enabled' => true]);
    $this->artisan('webhooks:dispatch')->assertSuccessful();
    Queue::assertPushed(DeliverWebhook::class, 2);
    runQueuedWebhookJobs(from: 1);

    Http::assertSentCount(1);
    expect(onlyWebhookDelivery()->status)->toBe(WebhookDeliveryStatus::Succeeded);
});

it('drops a delivery that waited longer than its retry schedule, and doesn\'t count it against the endpoint', function () {
    changeWhileWebhooksAre(true);
    config(['webhooks.enabled' => false]);
    runQueuedWebhookJobs();

    $this->travel(25)->hours();
    config(['webhooks.enabled' => true]);
    $this->artisan('webhooks:dispatch')->assertSuccessful();
    runQueuedWebhookJobs(from: 1);

    Http::assertNothingSent();
    $delivery = onlyWebhookDelivery();
    expect($delivery->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->error)->toBe('This waited more than a day to be sent, so it was dropped.')
        ->and($delivery->attempts)->toBe(0)
        ->and($this->endpoint->refresh()->consecutive_failures)->toBe(0);
});

it('never drops a retry that is made on time', function () {
    Http::swap(new HttpFactory);
    Http::fake(['hooks.example.com/*' => Http::response('', 503)]);
    changeWhileWebhooksAre(true);
    $delays = config('webhooks.retry_delays');

    // Each retry a few minutes late: the every-minute command, and a busy queue.
    foreach ([0, ...$delays] as $attempt => $delay) {
        $this->travelTo(now()->addSeconds($delay + ($attempt === 0 ? 0 : 300)));
        app()->call([new DeliverWebhook(onlyWebhookDelivery()->id, $attempt), 'handle']);
    }

    Http::assertSentCount(count($delays) + 1);
    expect(onlyWebhookDelivery()->attempts)->toBe(count($delays) + 1)
        ->and(onlyWebhookDelivery()->error)->toBe('The address answered 503.');
});

it('reads each switch as a person would write it', function (string $variable, string $key) {
    $before = $_SERVER[$variable] ?? null;

    try {
        foreach (['off' => false, 'no' => false, '0' => false, 'false' => false, 'on' => true, 'yes' => true, '1' => true, 'true' => true] as $value => $on) {
            $_SERVER[$variable] = (string) $value;
            expect((require config_path('webhooks.php'))[$key])->toBe($on, "{$variable}={$value}");
        }
    } finally {
        if ($before === null) {
            unset($_SERVER[$variable]);
        } else {
            $_SERVER[$variable] = $before;
        }
    }
})->with([
    ['WEBHOOKS_ENABLED', 'enabled'],
    ['WEBHOOKS_ALLOW_HTTP', 'allow_http'],
    ['WEBHOOKS_ALLOW_PRIVATE_ADDRESSES', 'allow_private_addresses'],
]);
