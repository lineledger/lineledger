<?php

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Company;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookDeliveries;
use App\Services\Webhooks\WebhookSender;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Symfony\Component\Yaml\Yaml;

/*
|--------------------------------------------------------------------------
| Webhooks and the queue they share
|--------------------------------------------------------------------------
| A delivery calls an address a member typed, which can take its whole timeout
| and never answer. However many one organization has waiting, the mail, backups
| and recurring documents on the same queue, and everyone else's webhooks, must
| get their turn.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    fakeWebhookDns();
    Carbon::setTestNow('2026-12-19 10:00:00');
    $this->jobsRun = 0;

    $this->company = Company::factory()->create(['name' => 'Northwind Trading']);
    $this->owner = actAsCompanyOwner($this->company);
});

afterEach(function () {
    Carbon::setTestNow();
    app()->forgetInstance('current_company');
});

/**
 * Payment terms created in the organization: $count events for each of its
 * active endpoints, written and handed out as the app does it.
 */
function webhookBurst(Company $company, int $count): void
{
    app(WebhookDeliveries::class)->queueEvents(array_map(fn (int $id): array => [
        'company_id' => $company->id,
        'resource' => 'payment-terms',
        'id' => $id,
        'kind' => 'created',
        'row_version' => 1,
        'document_number' => null,
    ], range(1, $count)));
}

/**
 * Do what a worker on the fake queue would: run the oldest job it hasn't run.
 * False when there is none.
 */
function runNextWebhookJob(): bool
{
    $next = Queue::pushed(DeliverWebhook::class)->values()->get(test()->jobsRun);

    if ($next === null) {
        return false;
    }

    test()->jobsRun++;
    app()->call([$next, 'handle']);

    return true;
}

/**
 * Jobs pushed and not run yet.
 */
function webhookJobsWaiting(): int
{
    return Queue::pushed(DeliverWebhook::class)->count() - test()->jobsRun;
}

/**
 * Have hooks.example.com time out at any of $paths (every path when none is
 * given) and answer everywhere else, counting the calls by path. Http::fake()
 * itself doesn't count a request that ends in an exception.
 */
function webhookTimeouts(string ...$paths): void
{
    $calls = test()->calls = new ArrayObject;

    Http::fake(function (Request $request) use ($paths, $calls) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $calls[$path] = ($calls[$path] ?? 0) + 1;

        return $paths === [] || in_array($path, $paths, true) ? throw new ConnectionException('timed out') : Http::response('', 204);
    });
}

// ---- the queue ------------------------------------------------------------------

it('puts deliveries on the queue WEBHOOKS_QUEUE names, and on the default queue when it names none', function () {
    config(['queue.webhooks' => null]);
    expect((new DeliverWebhook(1, 0))->queue)->toBeNull();

    config(['queue.webhooks' => 'webhooks']);
    expect((new DeliverWebhook(1, 0))->queue)->toBe('webhooks');

    makeWebhookEndpoint($this->company);
    Queue::fake();
    webhookBurst($this->company, 1);
    Queue::assertPushedOn('webhooks', DeliverWebhook::class);
});

it('keeps them on the default queue on an install that sets nothing, so an upgrade goes on sending', function () {
    // config/queue.php as an install that has never heard of the setting loads it.
    $before = getenv('WEBHOOKS_QUEUE');
    putenv('WEBHOOKS_QUEUE');
    unset($_ENV['WEBHOOKS_QUEUE'], $_SERVER['WEBHOOKS_QUEUE']);

    try {
        expect((require config_path('queue.php'))['webhooks'])->toBeNull();
    } finally {
        $before === false ?: putenv("WEBHOOKS_QUEUE={$before}");
    }
});

it('ships Docker and DigitalOcean setups whose worker listens to the queue they name, after the default one', function () {
    // Every service that can queue a webhook names the queue, and the worker takes it last.
    $compose = Yaml::parseFile(base_path('docker/docker-compose.yml'))['services'];

    foreach (['app', 'queue', 'scheduler'] as $service) {
        expect($compose[$service]['environment']['WEBHOOKS_QUEUE'])->toBe('${WEBHOOKS_QUEUE:-webhooks}', $service);
    }

    expect($compose['queue']['command'])->toContain('queue:work --queue=default,${WEBHOOKS_QUEUE:-webhooks} ');

    $app = Yaml::parseFile(base_path('docker/digitalocean/app.yaml'));
    $envs = collect($app['envs'])->pluck('value', 'key');
    $workers = collect($app['workers'])->pluck('run_command')->implode("\n");

    expect($envs['WEBHOOKS_QUEUE'])->toBe('webhooks')
        ->and($workers)->toContain('queue:work --queue=default,webhooks ');

    // The instructions for a server set up by hand say the same.
    expect(file_get_contents(base_path('README.md')))->toContain('php artisan queue:work --queue=default,webhooks ');
});

it('says so in the log, once an hour, when nothing takes webhooks off the queue that was named', function () {
    config(['queue.webhooks' => 'webhooks']);
    makeWebhookEndpoint($this->company);
    Queue::fake();
    Log::spy();
    webhookBurst($this->company, 2);

    // On the queue for a few minutes is nothing to mention.
    $this->travel(2)->minutes();
    $this->artisan('webhooks:dispatch')->assertSuccessful();
    Log::shouldNotHaveReceived('warning');

    foreach (range(1, 3) as $n) {
        $this->travel(WebhookDeliveries::CLAIM_SECONDS + 1)->seconds();
        $this->artisan('webhooks:dispatch')->assertSuccessful();
    }

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, '--queue=default,webhooks') && $context === ['queue' => 'webhooks', 'waiting' => 2]);
});

it('says nothing about the default queue, which every worker takes', function () {
    makeWebhookEndpoint($this->company);
    Queue::fake();
    Log::spy();
    webhookBurst($this->company, 1);

    $this->travel(WebhookDeliveries::CLAIM_SECONDS + 1)->seconds();
    $this->artisan('webhooks:dispatch')->assertSuccessful();

    Log::shouldNotHaveReceived('warning');
});

// ---- one organization's share -----------------------------------------------------

it('queues only a few of an organization\'s deliveries at once, however many it has', function () {
    foreach (range(1, 10) as $n) {
        makeWebhookEndpoint($this->company, ['url' => "https://hooks.example.com/{$n}"]);
    }

    Queue::fake();
    webhookBurst($this->company, 50);

    expect(WebhookDelivery::query()->withoutGlobalScopes()->where('status', 'pending')->count())->toBe(500)
        ->and(webhookJobsWaiting())->toBe(3);

    // More events, and the dispatcher's next run, add none while those wait.
    webhookBurst($this->company, 5);
    $this->artisan('webhooks:dispatch')->assertSuccessful();
    expect(webhookJobsWaiting())->toBe(3);

    // Another organization's first event is right behind them.
    $other = Company::factory()->create();
    makeWebhookEndpoint($other);
    webhookBurst($other, 1);

    $fourth = Queue::pushed(DeliverWebhook::class)->last();
    expect(webhookJobsWaiting())->toBe(4)
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->findOrFail($fourth->deliveryId)->company_id)->toBe($other->id);
});

it('hands out the next as each finishes, oldest first, until all are sent', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 204)]);
    makeWebhookEndpoint($this->company);
    Queue::fake();
    webhookBurst($this->company, 12);

    while (runNextWebhookJob()) {
        expect(webhookJobsWaiting())->toBeLessThanOrEqual(3);
    }

    Http::assertSentCount(12);
    $order = Queue::pushed(DeliverWebhook::class)->map(fn (DeliverWebhook $job): int => $job->deliveryId)->all();

    expect($order)->toBe(WebhookDelivery::query()->withoutGlobalScopes()->orderBy('id')->pluck('id')->all())
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->where('status', 'succeeded')->whereNull('queued_at')->count())->toBe(12);
});

it('takes the size of that share from WEBHOOKS_MAX_QUEUED, and never less than one', function (int $setting, int $expected) {
    config(['webhooks.max_queued_per_organization' => $setting]);
    makeWebhookEndpoint($this->company);
    Queue::fake();
    webhookBurst($this->company, 9);

    expect(webhookJobsWaiting())->toBe($expected);
})->with([[5, 5], [1, 1], [0, 1]]);

it('gives every organization its share of a dispatcher run, whoever has waited longest', function () {
    makeWebhookEndpoint($this->company);
    Queue::fake();
    webhookBurst($this->company, 600);

    $this->travel(30)->minutes();
    $others = Company::factory()->count(3)->create()->each(function (Company $company): void {
        makeWebhookEndpoint($company);
        webhookBurst($company, 1);
    });
    // Nothing is looking after any of them: every job was lost.
    WebhookDelivery::query()->withoutGlobalScopes()->update(['queued_at' => null]);
    $before = webhookJobsWaiting();

    $this->artisan('webhooks:dispatch --limit=500')->expectsOutputToContain('Queued 6')->assertSuccessful();

    $handedOut = Queue::pushed(DeliverWebhook::class)->values()->slice($before)
        ->map(fn (DeliverWebhook $job) => WebhookDelivery::query()->withoutGlobalScopes()->findOrFail($job->deliveryId)->company_id)
        ->countBy()->all();

    expect($handedOut)->toHaveCount(4)
        ->and($handedOut[$this->company->id])->toBe(3);
    $others->each(fn (Company $company) => expect($handedOut[$company->id])->toBe(1));

    // --limit still bounds the run as a whole.
    WebhookDelivery::query()->withoutGlobalScopes()->update(['queued_at' => null]);
    $this->artisan('webhooks:dispatch --limit=2')->expectsOutputToContain('Queued 2')->assertSuccessful();
});

it('leaves the rest for later when another process is already handing out for the organization', function () {
    Sleep::fake(syncWithCarbon: true);
    makeWebhookEndpoint($this->company);
    Queue::fake();

    $lock = Cache::lock("webhooks:hand-out:{$this->company->id}", 60);
    expect($lock->get())->toBeTrue();

    webhookBurst($this->company, 2);
    expect(webhookJobsWaiting())->toBe(0)
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->whereNull('queued_at')->where('status', 'pending')->count())->toBe(2);

    $lock->release();
    $this->artisan('webhooks:dispatch')->assertSuccessful();
    expect(webhookJobsWaiting())->toBe(2);
});

it('sends a long backlog on the sync queue without nesting one delivery inside another', function () {
    $depths = [];
    Http::fake(function () use (&$depths) {
        $depths[] = count(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));

        return Http::response('', 204);
    });
    makeWebhookEndpoint($this->company);
    webhookBurst($this->company, 40);

    expect($depths)->toHaveCount(40)
        ->and(max($depths) - min($depths))->toBeLessThan(5)
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->where('status', '!=', 'succeeded')->count())->toBe(0);
});

// ---- every organization together, on a queue shared with other work ---------------------

/** Organizations of one person, each with an endpoint and $events waiting. */
function webhookOrganizations(int $count, int $events): Collection
{
    return Company::factory()->count($count)->create()->each(function (Company $company) use ($events): void {
        makeWebhookEndpoint($company);
        webhookBurst($company, $events);
    });
}

/** Organization ids of the pushed jobs from the $from-th on, in order. */
function webhookJobCompanies(int $from = 0): array
{
    return Queue::pushed(DeliverWebhook::class)->values()->slice($from)
        ->map(fn (DeliverWebhook $job): int => WebhookDelivery::query()->withoutGlobalScopes()->findOrFail($job->deliveryId)->company_id)
        ->values()->all();
}

it('holds a few deliveries at most on the default queue, however many organizations are sending', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 204)]);
    config(['queue.webhooks' => null]);
    Queue::fake();
    webhookOrganizations(10, 6);

    expect(webhookJobsWaiting())->toBe(6);
    $this->artisan('webhooks:dispatch')->assertSuccessful();
    expect(webhookJobsWaiting())->toBe(6);

    // Nothing is lost or left behind: the rest follow as those finish.
    while (runNextWebhookJob()) {
        expect(webhookJobsWaiting())->toBeLessThanOrEqual(6);
    }

    Http::assertSentCount(60);
    expect(WebhookDelivery::query()->withoutGlobalScopes()->where('status', 'succeeded')->count())->toBe(60);
});

it('gives a place that comes free to the organization with the fewest on the queue', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 204)]);
    config(['queue.webhooks' => null]);
    Queue::fake();
    webhookOrganizations(2, 20);
    expect(webhookJobsWaiting())->toBe(6);

    // It finds no room when it asks, and waits for the next place only.
    $quiet = webhookOrganizations(1, 1)->first();
    expect(webhookJobsWaiting())->toBe(6);

    runNextWebhookJob();
    expect(webhookJobCompanies(6))->toBe([$quiet->id]);
});

it('takes the shared limit from WEBHOOKS_MAX_QUEUED_SHARED, and never less than one', function (int $setting, int $expected) {
    config(['queue.webhooks' => null, 'webhooks.max_queued_on_shared_queue' => $setting]);
    Queue::fake();
    webhookOrganizations(4, 3);

    expect(webhookJobsWaiting())->toBe($expected);
})->with([[8, 8], [2, 2], [0, 1]]);

it('has no such limit on a queue of their own', function () {
    config(['queue.webhooks' => 'webhooks']);
    Queue::fake();
    webhookOrganizations(4, 3);

    expect(webhookJobsWaiting())->toBe(12);
});

it('gives the places back when the jobs that held them were lost', function () {
    config(['queue.webhooks' => null]);
    Queue::fake();
    webhookOrganizations(4, 3);
    expect(webhookJobsWaiting())->toBe(6);

    $this->travel(WebhookDeliveries::CLAIM_SECONDS + 1)->seconds();
    $this->artisan('webhooks:dispatch')->expectsOutputToContain('Queued 6')->assertSuccessful();
    expect(array_unique(webhookJobCompanies(6)))->toHaveCount(4);
});

// ---- an endpoint that doesn't answer -------------------------------------------------

it('stops calling an endpoint after three attempts in a row with no answer, and holds its other deliveries unspent', function () {
    webhookTimeouts();
    $endpoint = makeWebhookEndpoint($this->company);
    Queue::fake();
    webhookBurst($this->company, 50);

    while (runNextWebhookJob());

    // Three timeouts, not fifty.
    $endpoint->refresh();
    expect($this->calls->getArrayCopy())->toBe(['/lineledger' => 3])
        ->and($endpoint->unanswered_attempts)->toBe(3)
        ->and($endpoint->held_until->toDateTimeString())->toBe('2026-12-19 10:01:00')
        ->and($endpoint->status)->toBe(WebhookEndpointStatus::Active)
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->where('attempts', 0)->where('status', 'pending')->whereNull('queued_at')->count())->toBe(47);

    // Nothing more while it is held, from new events or from the dispatcher.
    webhookBurst($this->company, 5);
    $this->travel(59)->seconds();
    $this->artisan('webhooks:dispatch')->assertSuccessful();
    expect(webhookJobsWaiting())->toBe(0);
});

it('tries it with a single delivery when the hold ends, and holds it longer each time, up to fifteen minutes', function () {
    webhookTimeouts();
    $endpoint = makeWebhookEndpoint($this->company);
    Queue::fake();
    webhookBurst($this->company, 50);

    while (runNextWebhookJob());

    $sent = 3;

    foreach ([300, 900, 900] as $next) {
        $this->travelTo($endpoint->refresh()->held_until);
        $this->artisan('webhooks:dispatch')->expectsOutputToContain('Queued 1')->assertSuccessful();

        // Not even new events get a second one out while the first is on its way.
        webhookBurst($this->company, 1);
        expect(webhookJobsWaiting())->toBe(1);

        while (runNextWebhookJob());

        expect($this->calls['/lineledger'])->toBe(++$sent)
            ->and((int) now()->diffInSeconds($endpoint->refresh()->held_until))->toBe($next);
    }
});

it('sends everything that was held as soon as the endpoint answers again', function () {
    $up = false;
    Http::fake(function () use (&$up) {
        return $up ? Http::response('', 200) : throw new ConnectionException('timed out');
    });
    $endpoint = makeWebhookEndpoint($this->company);
    Queue::fake();
    webhookBurst($this->company, 20);

    while (runNextWebhookJob());
    expect($endpoint->refresh()->isHeld())->toBeTrue();

    $up = true;
    $this->travel(61)->seconds();
    $this->artisan('webhooks:dispatch')->expectsOutputToContain('Queued 1')->assertSuccessful();

    while (runNextWebhookJob());

    expect($endpoint->refresh()->held_until)->toBeNull()
        ->and($endpoint->unanswered_attempts)->toBe(0)
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->where('status', 'succeeded')->count())->toBe(20);
});

it('puts a delivery back, its attempt unspent, when its endpoint was held after it was queued', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 204)]);
    $endpoint = makeWebhookEndpoint($this->company);
    Queue::fake();
    webhookBurst($this->company, 1);

    WebhookEndpoint::query()->withoutGlobalScopes()->whereKey($endpoint->id)->toBase()->update(['unanswered_attempts' => 3, 'held_until' => now()->addMinute()]);
    while (runNextWebhookJob());

    $delivery = WebhookDelivery::query()->withoutGlobalScopes()->sole();
    Http::assertNothingSent();
    expect($delivery->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->attempts)->toBe(0)
        ->and($delivery->queued_at)->toBeNull();
});

it('never holds an endpoint that answers, however badly', function () {
    $answers = [new ConnectionException('timed out'), new ConnectionException('timed out'), 500];
    $call = 0;
    Http::fake(function () use (&$call, $answers) {
        $answer = $answers[$call++ % 3];

        return $answer instanceof Throwable ? throw $answer : Http::response('', $answer);
    });
    $endpoint = makeWebhookEndpoint($this->company);
    Queue::fake();
    webhookBurst($this->company, 12);

    while (runNextWebhookJob());

    expect($call)->toBe(12)
        ->and($endpoint->refresh()->held_until)->toBeNull();
});

it('holds only the endpoint that doesn\'t answer, not the organization\'s others', function () {
    webhookTimeouts('/dead');
    $dead = makeWebhookEndpoint($this->company, ['url' => 'https://hooks.example.com/dead']);
    $well = makeWebhookEndpoint($this->company, ['url' => 'https://hooks.example.com/well']);
    Queue::fake();
    webhookBurst($this->company, 15);

    while (runNextWebhookJob());

    expect($this->calls->getArrayCopy())->toEqual(['/dead' => 3, '/well' => 15])
        ->and($dead->refresh()->isHeld())->toBeTrue()
        ->and($well->refresh()->isHeld())->toBeFalse()
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->where('webhook_endpoint_id', $well->id)->where('status', 'succeeded')->count())->toBe(15);
});

it('sends a test event to an endpoint that is held, and ends the hold if it is answered', function () {
    $up = false;
    Http::fake(function () use (&$up) {
        return $up ? Http::response('', 500) : throw new ConnectionException('timed out');
    });
    $endpoint = makeWebhookEndpoint($this->company, ['unanswered_attempts' => 4, 'held_until' => now()->addMinutes(5)]);
    Queue::fake();
    webhookBurst($this->company, 2);
    expect(webhookJobsWaiting())->toBe(0);

    // Still down: the test says so, and changes nothing.
    app(WebhookDeliveries::class)->queuePing($endpoint);
    expect(webhookJobsWaiting())->toBe(1);
    while (runNextWebhookJob());
    expect($endpoint->refresh()->unanswered_attempts)->toBe(4)
        ->and($endpoint->held_until->toDateTimeString())->toBe('2026-12-19 10:05:00');

    // Back, even with an error: its deliveries go out.
    $up = true;
    app(WebhookDeliveries::class)->queuePing($endpoint);
    while (runNextWebhookJob());
    expect($endpoint->refresh()->isHeld())->toBeFalse()
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->where('resource', 'payment-terms')->where('attempts', 1)->count())->toBe(2);
});

it('counts an attempt already out when the hold began as nothing new', function () {
    $endpoint = makeWebhookEndpoint($this->company);
    Queue::fake();
    webhookBurst($this->company, 1);
    $delivery = WebhookDelivery::query()->withoutGlobalScopes()->sole();

    Http::fake(function () use ($endpoint) {
        // While this one is on the wire, others go unanswered and the hold begins.
        WebhookEndpoint::query()->withoutGlobalScopes()->whereKey($endpoint->id)->toBase()->update(['unanswered_attempts' => 3, 'held_until' => now()->addMinute()]);

        throw new ConnectionException('timed out');
    });
    app(WebhookSender::class)->attempt($delivery->id, 0);

    expect($endpoint->refresh()->unanswered_attempts)->toBe(3)
        ->and($endpoint->held_until->toDateTimeString())->toBe('2026-12-19 10:01:00');
});

it('says when a held delivery is expected to go out, in the API and on the page', function () {
    $endpoint = makeWebhookEndpoint($this->company, ['unanswered_attempts' => 4, 'held_until' => now()->addMinutes(5)]);
    Queue::fake();
    webhookBurst($this->company, 1);
    $delivery = WebhookDelivery::query()->withoutGlobalScopes()->sole();

    expect($delivery->next_attempt_at->toDateTimeString())->toBe('2026-12-19 10:00:00')
        ->and($delivery->expectedAt()->toDateTimeString())->toBe('2026-12-19 10:05:00');

    // One whose own retry is later than the hold keeps its own time.
    $delivery->next_attempt_at = now()->addHour();
    expect($delivery->expectedAt()->toDateTimeString())->toBe('2026-12-19 11:00:00');
});
