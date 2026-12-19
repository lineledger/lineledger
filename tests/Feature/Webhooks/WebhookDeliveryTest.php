<?php

use App\Actions\Companies\DeleteCompany;
use App\Actions\Companies\RestoreCompany;
use App\Enums\CompanyRole;
use App\Enums\SecurityEvent;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Company;
use App\Models\Contact;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Notifications\Webhooks\WebhookEndpointDisabledNotification;
use App\Services\Webhooks\WebhookDeliveries;
use App\Services\Webhooks\WebhookSender;
use App\Support\Webhooks\WebhookSignature;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| Webhook deliveries
|--------------------------------------------------------------------------
| What is sent, how a failure is retried, and when an endpoint is switched
| off. HTTP is faked and host names resolve from a table: nothing here touches
| the network.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    fakeWebhookDns();

    $this->company = Company::factory()->create(['name' => 'Northwind Trading']);
    $this->owner = actAsCompanyOwner($this->company);
    $this->endpoint = makeWebhookEndpoint($this->company, ['secret' => 'whsec_abc123', 'created_by_user_id' => $this->owner->id]);
});

afterEach(function () {
    Carbon::setTestNow();
    app()->forgetInstance('current_company');
});

/**
 * A pending delivery for the endpoint, without its job having run.
 */
function pendingWebhookDelivery(WebhookEndpoint $endpoint, string $type = 'invoices.updated'): WebhookDelivery
{
    Queue::fake([DeliverWebhook::class]);

    app(WebhookDeliveries::class)->queueEvents([[
        'company_id' => $endpoint->company_id,
        'resource' => explode('.', $type)[0],
        'id' => 901,
        'kind' => explode('.', $type)[1],
        'row_version' => 7,
        'document_number' => 'INV-000123',
    ]]);

    return WebhookDelivery::query()->withoutGlobalScopes()->where('webhook_endpoint_id', $endpoint->id)->latest('id')->firstOrFail();
}

/**
 * Run the job for the delivery's next attempt, as the queue would.
 */
function attemptWebhookDelivery(WebhookDelivery $delivery): WebhookDelivery
{
    app(WebhookSender::class)->attempt($delivery->id, $delivery->refresh()->attempts);

    return $delivery->refresh();
}

// ---- the request ---------------------------------------------------------------

it('posts the small payload, signed, with the event and delivery headers and no redirects', function () {
    Carbon::setTestNow('2026-12-19 17:03:11');
    $sent = [];
    Http::fake(function (Request $request, array $options) use (&$sent) {
        $sent[] = [$request, $options];

        return Http::response('', 204);
    });

    $delivery = attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));

    expect($sent)->toHaveCount(1);
    [$request, $options] = $sent[0];
    $body = $request->body();

    expect($request->method())->toBe('POST')
        ->and($request->url())->toBe('https://hooks.example.com/lineledger')
        ->and($request->header('Content-Type')[0])->toBe('application/json')
        ->and($request->header('LineLedger-Event')[0])->toBe('invoices.updated')
        ->and($request->header('LineLedger-Delivery')[0])->toBe((string) $delivery->id)
        ->and($request->header('User-Agent')[0])->toBe('LineLedger/'.config('version.app').' (webhooks)')
        ->and(json_decode($body, true))->toBe([
            'id' => $delivery->event_id,
            'type' => 'invoices.updated',
            'created_at' => '2026-12-19T17:03:11Z',
            'data' => [
                'resource' => 'invoices',
                'id' => 901,
                'row_version' => 7,
                'document_number' => 'INV-000123',
                'url' => 'http://localhost/api/v1/invoices/901',
            ],
        ])
        ->and($delivery->event_id)->toStartWith('evt_')
        // Exactly the stored bytes, so the signature a receiver computes matches.
        ->and($body)->toBe($delivery->payload);

    $timestamp = Carbon::parse('2026-12-19 17:03:11')->getTimestamp();
    $signature = $request->header('LineLedger-Signature')[0];

    expect($signature)->toBe('t='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_abc123'))
        ->and($signature)->toBe(WebhookSignature::header('whsec_abc123', $timestamp, $body));

    // Pinned to the address the guard checked, with the check of where curl
    // really connected; short timeouts; no redirects; and the answer's body
    // neither inflated nor read past a few kilobytes.
    expect($options['curl'][CURLOPT_RESOLVE])->toBe(['hooks.example.com:443:93.184.216.34'])
        ->and($options['curl'][CURLOPT_PREREQFUNCTION])->toBeInstanceOf(Closure::class)
        ->and($options['allow_redirects'])->toBeFalse()
        ->and($options['timeout'])->toBe(10)
        ->and($options['connect_timeout'])->toBe(5)
        ->and($options['decode_content'])->toBeFalse()
        ->and($options['on_headers'])->toBeInstanceOf(Closure::class)
        ->and($options['progress'](0, WebhookSender::MAX_RESPONSE_BYTES))->toBeFalse()
        ->and($options['progress'](0, WebhookSender::MAX_RESPONSE_BYTES + 1))->toBeTrue()
        ->and($options)->not->toHaveKey('stream');
});

it('documents a PHP check in the API guide that accepts a real signature and nothing else', function () {
    $guide = (string) file_get_contents(base_path('docs/api-v1.md'));

    expect(preg_match('/^function lineledgerSignatureIsValid\(.*?^}$/ms', $guide, $match))->toBe(1);

    if (! function_exists('lineledgerSignatureIsValid')) {
        eval($match[0]);
    }

    $body = '{"id":"evt_1","type":"invoices.updated"}';
    $header = WebhookSignature::header('whsec_right', time(), $body);

    expect(lineledgerSignatureIsValid($body, $header, 'whsec_right'))->toBeTrue()
        ->and(lineledgerSignatureIsValid($body, $header, 'whsec_wrong'))->toBeFalse()
        ->and(lineledgerSignatureIsValid($body.' ', $header, 'whsec_right'))->toBeFalse()
        ->and(lineledgerSignatureIsValid($body, WebhookSignature::header('whsec_right', time() - 900, $body), 'whsec_right'))->toBeFalse()
        ->and(lineledgerSignatureIsValid($body, '', 'whsec_right'))->toBeFalse();
});

// ---- success and failure --------------------------------------------------------

it('marks a 2xx answer delivered and clears the endpoint\'s run of failures', function () {
    Http::fake(['hooks.example.com/*' => Http::response('{"ok":true}', 200)]);
    Carbon::setTestNow('2026-12-19 10:00:00');
    $this->endpoint->forceFill(['consecutive_failures' => 4, 'failing_since' => '2026-12-19 08:00:00', 'updated_at' => '2026-12-18 09:00:00'])->saveQuietly();

    $delivery = attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));
    $endpoint = $this->endpoint->refresh();

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Succeeded)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->response_status)->toBe(200)
        ->and($delivery->error)->toBeNull()
        ->and($delivery->delivered_at)->not->toBeNull()
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($endpoint->consecutive_failures)->toBe(0)
        ->and($endpoint->failing_since)->toBeNull()
        ->and($endpoint->last_success_at->toDateTimeString())->toBe('2026-12-19 10:00:00')
        // A delivery result is not a change to the endpoint: neither its
        // version nor its updated_at (what `updated_since` reads) moves.
        ->and($endpoint->row_version)->toBe(1)
        ->and($endpoint->updated_at->toDateTimeString())->toBe('2026-12-18 09:00:00');
});

it('keeps nothing of the answer but its status', function () {
    Http::fake(['hooks.example.com/*' => Http::response('internal page: root:x:0:0', 500)]);

    $delivery = attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));

    expect($delivery->response_status)->toBe(500)
        ->and($delivery->error)->toBe('The address answered 500.')
        ->and(json_encode($delivery->getAttributes()))->not->toContain('root:x');
});

it('counts a redirect as a failure and never follows it', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/'])]);

    $delivery = attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->response_status)->toBe(302)
        ->and($delivery->error)->toContain('Redirects are not followed');
    Http::assertSentCount(1);
});

it('doesn\'t give away how long an attempt took when nothing answered', function () {
    // A port that refuses does so at once; one that is filtered runs into the
    // timeout. Either way every time that is kept is when the attempt began.
    foreach ([0, 9] as $seconds) {
        Carbon::setTestNow('2026-12-19 10:00:00');
        Http::swap(new Factory);
        Http::fake(function () use ($seconds) {
            $this->travel($seconds)->seconds();

            throw new ConnectionException('no answer');
        });
        $endpoint = makeWebhookEndpoint($this->company, ['url' => "https://hooks.example.com/{$seconds}"]);
        $delivery = attemptWebhookDelivery(pendingWebhookDelivery($endpoint));
        $endpoint->refresh();

        $seen[] = [
            $delivery->duration_ms, $delivery->last_attempt_at->toDateTimeString(), $delivery->next_attempt_at->toDateTimeString(), $delivery->error,
            $endpoint->last_failure_at->toDateTimeString(), $endpoint->failing_since->toDateTimeString(),
        ];
    }

    expect($seen[0])->toBe([null, '2026-12-19 10:00:00', '2026-12-19 10:01:00', 'Could not connect, or no answer came in time.', '2026-12-19 10:00:00', '2026-12-19 10:00:00'])
        ->and($seen[1])->toBe($seen[0]);

    // An answer, even a bad one, says how long it took.
    Http::swap(new Factory);
    Http::fake(['hooks.example.com/*' => Http::response('', 503)]);
    expect(attemptWebhookDelivery($delivery)->duration_ms)->toBeInt();
});

it('records a connection failure and schedules a retry', function () {
    Carbon::setTestNow('2026-12-19 10:00:00');
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to 93.184.216.34 port 443'));
    $this->endpoint->forceFill(['updated_at' => '2026-12-18 09:00:00'])->saveQuietly();

    $delivery = attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));
    $endpoint = $this->endpoint->refresh();

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->response_status)->toBeNull()
        // No internal detail (the address it resolved to) in what a member reads.
        ->and($delivery->error)->toBe('Could not connect, or no answer came in time.')
        ->and($delivery->next_attempt_at->toDateTimeString())->toBe('2026-12-19 10:01:00')
        ->and($endpoint->consecutive_failures)->toBe(1)
        ->and($endpoint->failing_since->toDateTimeString())->toBe('2026-12-19 10:00:00')
        ->and($endpoint->last_failure_reason)->toBe('Could not connect, or no answer came in time.')
        ->and($endpoint->last_failure_at->toDateTimeString())->toBe('2026-12-19 10:00:00')
        // A delivery result isn't a change to the endpoint record.
        ->and($endpoint->row_version)->toBe(1)
        ->and($endpoint->updated_at->toDateTimeString())->toBe('2026-12-18 09:00:00');

    // The run began with the first failure; a second doesn't move its start.
    Carbon::setTestNow('2026-12-19 10:01:00');
    attemptWebhookDelivery($delivery);

    expect($this->endpoint->refresh()->consecutive_failures)->toBe(2)
        ->and($this->endpoint->failing_since->toDateTimeString())->toBe('2026-12-19 10:00:00');
});

it('retries with growing delays over about a day, then gives up', function () {
    config(['webhooks.disable_after_failures' => 100]);
    Http::fake(['hooks.example.com/*' => Http::response('', 503)]);
    Carbon::setTestNow($start = Carbon::parse('2026-12-19 10:00:00'));

    $delivery = pendingWebhookDelivery($this->endpoint);
    $waits = [];

    while (true) {
        $delivery = attemptWebhookDelivery($delivery);

        if ($delivery->status !== WebhookDeliveryStatus::Pending) {
            break;
        }

        $waits[] = (int) now()->diffInSeconds($delivery->next_attempt_at);
        Carbon::setTestNow($delivery->next_attempt_at);
    }

    expect($waits)->toBe([60, 300, 900, 3600, 7200, 14400, 28800, 28800])
        ->and($delivery->attempts)->toBe(9)
        ->and($delivery->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and((int) $start->diffInHours(now()))->toBe(23);
    Http::assertSentCount(9);
});

it('sends a delivery once however many jobs are queued for it', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 200)]);
    $delivery = pendingWebhookDelivery($this->endpoint);

    foreach (range(1, 3) as $n) {
        app(WebhookSender::class)->attempt($delivery->id, 0);
    }

    Http::assertSentCount(1);
    expect($delivery->refresh()->attempts)->toBe(1);
});

it('makes each attempt once when a failing delivery has piled up jobs, keeping the retry schedule and the count honest', function () {
    Carbon::setTestNow('2026-12-19 10:00:00');
    Http::fake(['hooks.example.com/*' => Http::response('', 503)]);
    $delivery = pendingWebhookDelivery($this->endpoint);

    // No worker for half an hour: the dispatcher has queued the same first
    // attempt seven times over. Then they all run in the same second.
    foreach (range(1, 7) as $n) {
        app(WebhookSender::class)->attempt($delivery->id, 0);
    }

    Http::assertSentCount(1);

    expect($delivery->refresh()->attempts)->toBe(1)
        ->and($delivery->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->next_attempt_at->toDateTimeString())->toBe('2026-12-19 10:01:00')
        ->and($this->endpoint->refresh()->consecutive_failures)->toBe(1);

    // The second attempt, when its time comes: once, and a straggler from the
    // first does nothing.
    Carbon::setTestNow('2026-12-19 10:01:00');
    app(WebhookSender::class)->attempt($delivery->id, 1);
    app(WebhookSender::class)->attempt($delivery->id, 1);
    app(WebhookSender::class)->attempt($delivery->id, 0);

    Http::assertSentCount(2);

    expect($delivery->refresh()->attempts)->toBe(2)
        ->and($delivery->next_attempt_at->toDateTimeString())->toBe('2026-12-19 10:06:00')
        ->and($this->endpoint->refresh()->consecutive_failures)->toBe(2);
});

it('doesn\'t send a second time when another job for the same attempt starts while the first is on the wire', function () {
    $sent = 0;
    $delivery = pendingWebhookDelivery($this->endpoint);

    Http::fake(function () use (&$sent, $delivery) {
        $sent++;

        // The request is out and unanswered. A second worker picks up a job
        // queued for the same attempt.
        if ($sent === 1) {
            app(WebhookSender::class)->attempt($delivery->id, 0);
        }

        return Http::response('', 200);
    });

    app(WebhookSender::class)->attempt($delivery->id, 0);

    expect($sent)->toBe(1)
        ->and($delivery->refresh()->attempts)->toBe(1)
        ->and($delivery->status)->toBe(WebhookDeliveryStatus::Succeeded);
});

it('queues one job per attempt from the dispatcher, each naming the attempt it is for', function () {
    Carbon::setTestNow('2026-12-19 10:00:00');
    Http::fake(['hooks.example.com/*' => Http::response('', 503)]);
    $delivery = pendingWebhookDelivery($this->endpoint);

    // Half an hour with no worker: the first job is still waiting, and the
    // dispatcher adds another each time the claim lapses.
    foreach (range(1, 6) as $n) {
        Carbon::setTestNow(now()->addSeconds(WebhookDeliveries::CLAIM_SECONDS + 1));
        $this->artisan('webhooks:dispatch')->assertSuccessful();
    }

    Queue::assertPushed(DeliverWebhook::class, 7);
    Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->deliveryId === $delivery->id && $job->attemptsMade === 0);

    // The worker comes back and drains them all.
    Queue::pushed(DeliverWebhook::class)->each(fn (DeliverWebhook $job) => app()->call([$job, 'handle']));

    Http::assertSentCount(1);

    expect($delivery->refresh()->attempts)->toBe(1)
        ->and($this->endpoint->refresh()->consecutive_failures)->toBe(1)
        ->and((int) now()->diffInSeconds($delivery->next_attempt_at))->toBe(60);
});

// ---- the address is checked again at send time ----------------------------------

it('refuses at send time an address that has come to point inside the network, without calling it', function () {
    Http::fake();
    $delivery = pendingWebhookDelivery($this->endpoint);

    // The name was public when the endpoint was saved; now it resolves to the metadata service.
    fakeWebhookDns(['hooks.example.com' => ['169.254.169.254']]);

    $delivery = attemptWebhookDelivery($delivery);

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->error)->toBe('Webhooks can\'t be sent to hooks.example.com. Enter an address that can be reached on the public internet.')
        ->and($this->endpoint->refresh()->consecutive_failures)->toBe(1);
    Http::assertNothingSent();
});

it('connects only to the addresses it checked', function () {
    $pinned = null;
    Http::fake(function (Request $request, array $options) use (&$pinned) {
        $pinned = $options['curl'][CURLOPT_RESOLVE];

        return Http::response('', 200);
    });
    fakeWebhookDns(['hooks.example.com' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']]);
    $this->endpoint->forceFill(['url' => 'https://hooks.example.com:8443/in'])->saveQuietly();

    attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));

    expect($pinned)->toBe(['hooks.example.com:8443:93.184.216.34,[2606:2800:220:1:248:1893:25c8:1946]']);
});

it('delivers to a private address only when the operator allows them', function () {
    Http::fake(['10.20.30.40:8146/*' => Http::response('', 200)]);
    config(['webhooks.allow_http' => true]);
    $this->endpoint->forceFill(['url' => 'http://10.20.30.40:8146/hook'])->saveQuietly();

    $refused = attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));

    expect($refused->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($refused->error)->toContain('reached on the public internet');
    Http::assertNothingSent();

    config(['webhooks.allow_private_addresses' => true]);
    $delivered = attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));

    expect($delivered->status)->toBe(WebhookDeliveryStatus::Succeeded);
    Http::assertSentCount(1);
});

// ---- switching an endpoint off ---------------------------------------------------

it('switches the endpoint off once it has failed often enough and for long enough, cancels what is waiting and emails whoever set it up and the owners', function () {
    Notification::fake();
    config(['webhooks.disable_after_failures' => 3, 'webhooks.disable_after_hours' => 24]);
    Http::fake(['hooks.example.com/*' => Http::response('', 500)]);
    Carbon::setTestNow('2026-12-19 10:00:00');

    $creator = User::factory()->create();
    $this->company->members()->attach($creator, ['role' => CompanyRole::Admin->value]);
    $bystander = User::factory()->create();
    $this->company->members()->attach($bystander, ['role' => CompanyRole::Admin->value]);
    $this->endpoint->forceFill(['created_by_user_id' => $creator->id])->saveQuietly();

    $first = pendingWebhookDelivery($this->endpoint);
    $second = pendingWebhookDelivery($this->endpoint, 'bills.created');

    // Twenty events in a one-minute outage would look like this: well past
    // the count, and still switched on, because it hasn't been failing long.
    attemptWebhookDelivery($first);
    attemptWebhookDelivery($second);
    Carbon::setTestNow('2026-12-19 10:01:00');
    attemptWebhookDelivery($first);
    Carbon::setTestNow('2026-12-19 10:06:00');
    attemptWebhookDelivery($first);

    $endpoint = $this->endpoint->refresh();

    expect($endpoint->status)->toBe(WebhookEndpointStatus::Active)
        ->and($endpoint->consecutive_failures)->toBe(4)
        ->and($endpoint->failing_since->toDateTimeString())->toBe('2026-12-19 10:00:00');
    Notification::assertNothingSent();

    // A day less a minute after the first failure: still on.
    Carbon::setTestNow('2026-12-20 09:59:00');
    $waiting = pendingWebhookDelivery($this->endpoint, 'customers.updated');
    attemptWebhookDelivery($second);

    expect($this->endpoint->refresh()->status)->toBe(WebhookEndpointStatus::Active);

    // A day after it: the next failure switches it off.
    Carbon::setTestNow('2026-12-20 10:00:00');
    attemptWebhookDelivery($first);

    $endpoint = $this->endpoint->refresh();

    expect($endpoint->status)->toBe(WebhookEndpointStatus::Disabled)
        ->and($endpoint->disabled_at->toDateTimeString())->toBe('2026-12-20 10:00:00')
        ->and($endpoint->consecutive_failures)->toBe(6)
        // Switching off is a change to the record: its version and updated_at move.
        ->and($endpoint->row_version)->toBe(2)
        ->and($endpoint->updated_at->toDateTimeString())->toBe('2026-12-20 10:00:00')
        // Never tried: it says why not. Tried and waiting for a retry: it keeps its own error.
        ->and($waiting->refresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($waiting->error)->toBe('The endpoint was switched off after repeated failures.')
        ->and($second->refresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($second->error)->toBe('The address answered 500.')
        ->and($second->next_attempt_at)->toBeNull()
        ->and(WebhookDelivery::query()->withoutGlobalScopes()->where('status', WebhookDeliveryStatus::Pending->value)->count())->toBe(0);

    Notification::assertSentTo([$this->owner, $creator], WebhookEndpointDisabledNotification::class);
    Notification::assertNotSentTo($bystander, WebhookEndpointDisabledNotification::class);
    Notification::assertCount(2);

    $log = SecurityLog::query()->where('event', SecurityEvent::WebhookEndpointDisabled->value)->sole();
    expect($log->company_id)->toBe($this->company->id)
        ->and($log->user_id)->toBeNull()
        ->and($log->metadata)->toMatchArray(['webhook_endpoint_id' => $endpoint->id, 'host' => 'hooks.example.com', 'via' => 'system', 'consecutive_failures' => 6]);

    // No further deliveries are made for it.
    app()->instance('current_company', $this->company);
    Contact::create(['display_name' => 'After the switch', 'is_customer' => true]);
    flushWebhookEvents();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(3);
});

it('leaves an endpoint on however long it has been failing until it has also failed often enough', function () {
    config(['webhooks.disable_after_failures' => 20, 'webhooks.disable_after_hours' => 24]);
    Http::fake(['hooks.example.com/*' => Http::response('', 500)]);
    Carbon::setTestNow('2026-12-19 10:00:00');

    // One event to a dead address: nine attempts over a day, then given up on.
    $delivery = attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));

    while ($delivery->status === WebhookDeliveryStatus::Pending) {
        Carbon::setTestNow($delivery->next_attempt_at);
        $delivery = attemptWebhookDelivery($delivery);
    }

    expect($delivery->attempts)->toBe(9);

    // And a failure three days on.
    Carbon::setTestNow('2026-12-22 10:00:00');
    attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));

    expect($this->endpoint->refresh()->status)->toBe(WebhookEndpointStatus::Active)
        ->and($this->endpoint->consecutive_failures)->toBe(10)
        ->and($this->endpoint->failing_since->toDateTimeString())->toBe('2026-12-19 10:00:00');
});

it('writes the switched-off email with a link to the organization\'s webhooks page on APP_URL', function () {
    config(['webhooks.disable_after_failures' => 1, 'webhooks.disable_after_hours' => 0]);
    Http::fake(['hooks.example.com/*' => Http::response('', 500)]);
    Carbon::setTestNow('2026-12-19 10:00:00');
    $this->endpoint->forceFill(['url' => 'https://hooks.example.com/in?token=s3cr3t', 'description' => 'Shop sync'])->saveQuietly();

    // The request that happened to trigger the send came in on another host.
    $this->app->instance('request', Illuminate\Http\Request::create('http://attacker.example/'));

    attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));

    $mail = sentMailText();

    expect($mail)->toContain('Northwind Trading has stopped sending events to hooks.example.com')
        ->toContain('Every attempt since 2026-12-19 10:00 UTC has failed, 1 in a row')
        ->toContain('Shop sync')
        ->toContain('The address answered 500.')
        ->toContain('http://localhost/'.$this->company->slug.'/settings/webhooks')
        ->not->toContain('attacker.example')
        // The rest of the address may carry a token.
        ->not->toContain('s3cr3t');
});

it('starts the count and the clock again after a success', function () {
    config(['webhooks.disable_after_failures' => 3, 'webhooks.disable_after_hours' => 0]);
    Http::fakeSequence('hooks.example.com/*')->pushStatus(500)->pushStatus(500)->pushStatus(200)->pushStatus(500)->pushStatus(500);

    foreach (range(1, 5) as $n) {
        attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));
    }

    expect($this->endpoint->refresh()->status)->toBe(WebhookEndpointStatus::Active)
        ->and($this->endpoint->consecutive_failures)->toBe(2)
        ->and($this->endpoint->failing_since)->not->toBeNull();
});

it('doesn\'t attempt a delivery whose endpoint was paused or deleted in the meantime', function () {
    Http::fake();
    $delivery = pendingWebhookDelivery($this->endpoint);
    $this->endpoint->forceFill(['status' => WebhookEndpointStatus::Paused])->save();

    $delivery = attemptWebhookDelivery($delivery);

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->attempts)->toBe(0)
        ->and($delivery->error)->toBe('The endpoint was paused or switched off before this could be sent.');
    Http::assertNothingSent();
});

// ---- a deleted organization ----------------------------------------------------------

it('sends nothing for an organization that has been deleted, and drops what was waiting when it is', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 200)]);
    $waiting = pendingWebhookDelivery($this->endpoint);
    $straggler = pendingWebhookDelivery($this->endpoint, 'bills.created');

    app(DeleteCompany::class)->handle($this->company, $this->owner);

    expect($waiting->refresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($waiting->error)->toBe('The organization was deleted before this could be sent.')
        ->and($waiting->next_attempt_at)->toBeNull();

    // A delivery that was somehow still pending isn't sent either.
    WebhookDelivery::query()->withoutGlobalScopes()->whereKey($straggler->id)->update(['status' => 'pending', 'error' => null]);
    $straggler = attemptWebhookDelivery($straggler);

    expect($straggler->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($straggler->attempts)->toBe(0)
        ->and($straggler->error)->toBe('The organization was deleted before this could be sent.');

    // And a write to one of its records queues nothing.
    WebhookDelivery::query()->withoutGlobalScopes()->delete();
    Contact::query()->withoutGlobalScopes()->create(['company_id' => $this->company->id, 'display_name' => 'After the delete', 'is_customer' => true]);
    flushWebhookEvents();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(0);
    Http::assertNothingSent();

    // Restored, it is told about changes again.
    app(RestoreCompany::class)->handle(Company::withTrashed()->findOrFail($this->company->id));
    Contact::query()->withoutGlobalScopes()->create(['company_id' => $this->company->id, 'display_name' => 'After the restore', 'is_customer' => true]);
    flushWebhookEvents();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->pluck('event_type')->all())->toBe(['customers.created']);
});

// ---- the queue, on any driver -----------------------------------------------------

it('queues the job only once the transaction that wrote the delivery has committed', function () {
    expect(new DeliverWebhook(1, 0))->toBeInstanceOf(ShouldQueueAfterCommit::class);

    Http::fake(['hooks.example.com/*' => Http::response('', 200)]);

    // On the sync queue a job runs where it is dispatched. Inside a
    // transaction that would be a request on the wire with the transaction
    // open; on a real queue, a worker reading a row that isn't there yet.
    DB::transaction(function () {
        $delivery = app(WebhookDeliveries::class)->queuePing($this->endpoint);

        Http::assertNothingSent();
        expect($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Pending);
    });

    Http::assertSentCount(1);
    expect(WebhookDelivery::query()->withoutGlobalScopes()->sole()->status)->toBe(WebhookDeliveryStatus::Succeeded);

    // Rolled back: the delivery is gone, and so is its job.
    try {
        DB::transaction(function () {
            app(WebhookDeliveries::class)->queuePing($this->endpoint);

            throw new RuntimeException('no');
        });
    } catch (RuntimeException) {
        // rolled back
    }

    Http::assertSentCount(1);
    expect(WebhookDelivery::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('delivers straight away on the sync queue, end to end from a change to a POST', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 200)]);

    app()->instance('current_company', $this->company);
    $contact = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    flushWebhookEvents();

    Http::assertSent(fn (Request $request) => $request->header('LineLedger-Event')[0] === 'customers.created'
        && $request['data']['id'] === $contact->id);

    expect(WebhookDelivery::query()->withoutGlobalScopes()->sole()->status)->toBe(WebhookDeliveryStatus::Succeeded);
});

it('queues what is due with webhooks:dispatch, and nothing that isn\'t', function () {
    Carbon::setTestNow('2026-12-19 10:00:00');
    Http::fake(['hooks.example.com/*' => Http::response('', 500)]);

    $due = attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));
    $later = attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));
    WebhookDelivery::query()->withoutGlobalScopes()->whereKey($later->id)->update(['next_attempt_at' => '2026-12-19 11:00:00']);

    Queue::fake([DeliverWebhook::class]);

    $this->artisan('webhooks:dispatch')->expectsOutputToContain('Queued 0')->assertSuccessful();

    Carbon::setTestNow('2026-12-19 10:01:00');
    $this->artisan('webhooks:dispatch')->expectsOutputToContain('Queued 1')->assertSuccessful();

    Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job) => $job->deliveryId === $due->id && $job->attemptsMade === 1);
    Queue::assertPushed(DeliverWebhook::class, 1);

    // Claimed: a second run in the same minute doesn't queue it again.
    $this->artisan('webhooks:dispatch')->expectsOutputToContain('Queued 0')->assertSuccessful();
    Queue::assertPushed(DeliverWebhook::class, 1);

    // A job that never ran is picked up again once its claim lapses.
    Carbon::setTestNow('2026-12-19 10:06:01');
    $this->artisan('webhooks:dispatch')->expectsOutputToContain('Queued 1')->assertSuccessful();
});

it('retries through webhooks:dispatch on the sync queue without recursing', function () {
    Carbon::setTestNow('2026-12-19 10:00:00');
    Http::fakeSequence('hooks.example.com/*')->pushStatus(500)->pushStatus(200);

    app()->instance('current_company', $this->company);
    Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    flushWebhookEvents();

    $delivery = WebhookDelivery::query()->withoutGlobalScopes()->sole();
    expect($delivery->status)->toBe(WebhookDeliveryStatus::Pending)->and($delivery->attempts)->toBe(1);
    Http::assertSentCount(1);

    Carbon::setTestNow('2026-12-19 10:01:00');
    $this->artisan('webhooks:dispatch')->assertSuccessful();

    expect($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Succeeded)
        ->and($delivery->attempts)->toBe(2);
    Http::assertSentCount(2);
});

it('prunes deliveries past the retention period', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 200)]);
    config(['webhooks.retention_days' => 30]);

    $old = attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));
    $recent = attemptWebhookDelivery(pendingWebhookDelivery($this->endpoint));
    WebhookDelivery::query()->withoutGlobalScopes()->whereKey($old->id)->update(['created_at' => now()->subDays(31)]);
    WebhookDelivery::query()->withoutGlobalScopes()->whereKey($recent->id)->update(['created_at' => now()->subDays(29)]);

    $this->artisan('webhooks:prune')->expectsOutputToContain('Pruned 1')->assertSuccessful();

    expect(WebhookDelivery::query()->withoutGlobalScopes()->pluck('id')->all())->toBe([$recent->id]);
});

it('schedules the dispatcher every minute and the pruner daily', function () {
    $expression = fn (string $command): ?string => collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, $command))?->expression;

    expect($expression('webhooks:dispatch'))->toBe('* * * * *')
        ->and($expression('webhooks:prune'))->toBe('0 0 * * *');
});
