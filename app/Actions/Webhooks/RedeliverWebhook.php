<?php

namespace App\Actions\Webhooks;

use App\Exceptions\Webhooks\WebhookSendRefused;
use App\Models\Company;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookDeliveries;
use Illuminate\Http\Exceptions\ThrottleRequestsException;

/**
 * "Send again": queues the event of an earlier delivery as a new delivery to
 * the same endpoint. The receiver sees the same event id and body, and a new
 * delivery id. The endpoint must still be allowed the event: active, and set
 * up by someone who may read that resource today.
 */
final class RedeliverWebhook
{
    public function __construct(private readonly WebhookDeliveries $deliveries) {}

    /**
     * @throws WebhookSendRefused when the endpoint may not be sent it
     * @throws ThrottleRequestsException when the organization has used its allowance
     */
    public function handle(WebhookDelivery $delivery): WebhookDelivery
    {
        $endpoint = WebhookEndpoint::query()->withoutGlobalScopes()
            ->where('company_id', $delivery->company_id)
            ->findOrFail($delivery->webhook_endpoint_id);

        if (! $endpoint->isActive()) {
            throw new WebhookSendRefused(__('This endpoint is :status, so nothing is sent to it. Turn it back on first.', [
                'status' => mb_strtolower($endpoint->status->label()),
            ]));
        }

        $company = Company::query()->findOrFail($endpoint->company_id);

        if ($delivery->resource !== null && ! in_array($delivery->resource, $this->deliveries->readableResources($endpoint, $company), true)) {
            throw new WebhookSendRefused(__('This endpoint is no longer sent events about :resource, because whoever set it up can\'t read them.', [
                'resource' => $delivery->resource,
            ]));
        }

        $this->deliveries->countManualSend((int) $endpoint->company_id);

        return $this->deliveries->queueAgain($delivery, $endpoint);
    }
}
