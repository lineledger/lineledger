<?php

namespace App\Actions\Webhooks;

use App\Exceptions\Webhooks\WebhookSendRefused;
use App\Models\Company;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookDeliveries;
use Illuminate\Http\Exceptions\ThrottleRequestsException;

/**
 * Queues a `ping` event for one endpoint, so a person can check that the
 * receiver answers and verifies the signature. It is sent once (no retries),
 * and a failure doesn't count towards switching the endpoint off. Shared by
 * the web app's "Send test event" and POST …/ping, which also share one
 * allowance per organization per minute.
 */
final class SendWebhookPing
{
    public function __construct(private readonly WebhookDeliveries $deliveries) {}

    /**
     * @throws WebhookSendRefused when the endpoint isn't active, or the key that registered it no longer works
     * @throws ThrottleRequestsException when the organization has used its allowance
     */
    public function handle(WebhookEndpoint $endpoint): WebhookDelivery
    {
        if (! $endpoint->isActive()) {
            throw new WebhookSendRefused(__('This endpoint is :status, so nothing is sent to it. Turn it back on first.', [
                'status' => mb_strtolower($endpoint->status->label()),
            ]));
        }

        $refusal = $this->deliveries->refusal($endpoint, null, Company::query()->findOrFail($endpoint->company_id));

        if ($refusal !== null) {
            throw new WebhookSendRefused($refusal);
        }

        $this->deliveries->countManualSend((int) $endpoint->company_id);

        return $this->deliveries->queuePing($endpoint);
    }
}
