<?php

use App\Enums\WebhookDeliveryStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Company;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookDeliveries;
use App\Services\Webhooks\WebhookSender;
use App\Support\Http\OutboundTarget;
use App\Support\Webhooks\WebhookSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Webhooks\LoopbackReceiver;

/*
|--------------------------------------------------------------------------
| Webhooks over real curl
|--------------------------------------------------------------------------
| Http::fake() sees the options the sender asks for, never what curl does
| with them. These tests make real requests, to a listener this test starts
| on 127.0.0.1 and nowhere else, to prove the things that only show on the
| wire: the connection goes to the address the guard checked and no other,
| through no proxy, and an answer's body is not taken in.
|
| Skipped where a child process can't be started.
*/

beforeEach(function () {
    $this->receiver = LoopbackReceiver::start();

    if ($this->receiver === null) {
        $this->markTestSkipped('A loopback listener could not be started (proc_open unavailable).');
    }

    Queue::fake([DeliverWebhook::class]);
    config(['webhooks.allow_http' => true, 'webhooks.allow_private_addresses' => true]);

    // A name that exists in no DNS: the only way to reach it is the pin.
    fakeWebhookDns(['receiver.test' => ['127.0.0.1']]);

    $this->company = Company::factory()->create();
    $this->endpoint = fn (string $url): WebhookEndpoint => makeWebhookEndpoint($this->company, ['url' => $url, 'secret' => 'whsec_real']);

    $this->deliver = function (WebhookEndpoint $endpoint): WebhookDelivery {
        app(WebhookDeliveries::class)->queueEvents([[
            'company_id' => $endpoint->company_id, 'resource' => 'invoices', 'id' => 901, 'kind' => 'updated', 'row_version' => 7, 'document_number' => 'INV-000123',
        ]]);

        $delivery = WebhookDelivery::query()->withoutGlobalScopes()->where('webhook_endpoint_id', $endpoint->id)->latest('id')->firstOrFail();

        app(WebhookSender::class)->attempt($delivery->id, 0);

        return $delivery->refresh();
    };
});

afterEach(function () {
    $this->receiver?->stop();
});

it('connects to the address the guard checked, for a name only the pin can resolve', function () {
    $delivery = ($this->deliver)(($this->endpoint)("http://receiver.test:{$this->receiver->port}/ok"));

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Succeeded)
        ->and($delivery->response_status)->toBe(204);

    $hits = $this->receiver->hits();

    expect($hits)->toHaveCount(1)
        ->and($hits[0]['method'])->toBe('POST')
        ->and($hits[0]['host'])->toBe("receiver.test:{$this->receiver->port}")
        ->and($hits[0]['remote'])->toBe('127.0.0.1')
        ->and($hits[0]['event'])->toBe('invoices.updated')
        ->and($hits[0]['delivery'])->toBe((string) $delivery->id)
        ->and($hits[0]['body'])->toBe($delivery->payload)
        // No "Accept-Encoding": the answer is not asked for compressed, nor inflated.
        ->and($hits[0]['accept_encoding'])->toBeNull();

    [$t, $v1] = explode(',', $hits[0]['signature']);

    expect(substr($v1, 3))->toBe(WebhookSignature::sign('whsec_real', (int) substr($t, 2), $delivery->payload));
});

it('sends nothing for a host with a dot at the end, which curl would have resolved for itself', function () {
    // As a row saved before the guard refused these would hold it. "localhost."
    // resolves on the machine itself, so if this request were made it would
    // arrive here, at an address the guard never returned.
    $delivery = ($this->deliver)(($this->endpoint)("http://foo.localhost.:{$this->receiver->port}/dot"));

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->response_status)->toBeNull()
        ->and($delivery->error)->toBe('Enter a full web address, such as https://example.com/webhooks.')
        ->and($this->receiver->hits())->toBe([]);
});

it('aborts before a byte is sent when curl connects somewhere the guard did not check', function () {
    // What a pin that curl doesn't consult looks like: the entry is for one
    // host, the address names another, so curl looks "localhost" up itself
    // and connects to this machine. The checked list doesn't hold that address.
    $missed = new OutboundTarget("http://localhost:{$this->receiver->port}/missed", 'http', 'pinned.invalid', $this->receiver->port, ['203.0.113.7']);

    expect(fn () => Http::withOptions($missed->pinnedOptions())->timeout(5)->withBody('{}', 'application/json')->post($missed->url))
        ->toThrow(ConnectionException::class);

    expect($this->receiver->hits())->toBe([]);

    // The same request with the address curl reaches on the list goes through.
    $checked = new OutboundTarget("http://localhost:{$this->receiver->port}/ok", 'http', 'pinned.invalid', $this->receiver->port, ['127.0.0.1', '::1']);

    expect(Http::withOptions($checked->pinnedOptions())->timeout(5)->withBody('{}', 'application/json')->post($checked->url)->status())->toBe(204)
        ->and(array_column($this->receiver->hits(), 'path'))->toBe(['/ok']);
});

it('goes straight to the receiver when the server has an outbound proxy set', function (string $variable) {
    // A proxy is given the name to look up for itself, past the checked address.
    $proxy = LoopbackReceiver::start() ?? $this->markTestSkipped('A second loopback listener could not be started.');
    $before = getenv($variable);
    putenv("{$variable}=http://127.0.0.1:{$proxy->port}");

    try {
        // The setting is live: a request that says nothing about proxies uses it.
        Http::timeout(5)->get("http://127.0.0.1:{$this->receiver->port}/ordinary");
        expect(array_column($proxy->hits(), 'path'))->toBe(['/ordinary'])
            ->and($this->receiver->hits())->toBe([]);

        $delivery = ($this->deliver)(($this->endpoint)("http://receiver.test:{$this->receiver->port}/ok"));

        expect($delivery->status)->toBe(WebhookDeliveryStatus::Succeeded)
            ->and(array_column($this->receiver->hits(), 'path'))->toBe(['/ok'])
            ->and($proxy->hits())->toHaveCount(1);
    } finally {
        putenv($before === false ? $variable : "{$variable}={$before}");
        $proxy->stop();
    }
})->with(['ALL_PROXY', 'http_proxy', 'HTTP_PROXY']);

it('does not follow a redirect', function () {
    $delivery = ($this->deliver)(($this->endpoint)("http://receiver.test:{$this->receiver->port}/redirect"));

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->response_status)->toBe(302)
        ->and($delivery->error)->toContain('Redirects are not followed')
        ->and(array_column($this->receiver->hits(), 'path'))->toBe(['/redirect']);
});

it('takes the status from the headers and leaves a large answer unread', function () {
    $delivery = ($this->deliver)(($this->endpoint)("http://receiver.test:{$this->receiver->port}/big"));

    // The answer was a 200: that is a delivery, whatever came after the headers.
    expect($delivery->status)->toBe(WebhookDeliveryStatus::Succeeded)
        ->and($delivery->response_status)->toBe(200)
        ->and($delivery->error)->toBeNull();

    // The receiver had 30 MB to send. It got a small part of it out before the
    // connection was closed on it (what the operating system had buffered).
    $written = $this->receiver->bytesWritten();

    expect($written)->not->toBeNull()
        ->and($written)->toBeLessThan(8 * 1024 * 1024);
});
