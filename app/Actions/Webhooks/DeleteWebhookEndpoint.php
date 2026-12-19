<?php

namespace App\Actions\Webhooks;

use App\Enums\SecurityEvent;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Webhooks\WebhookEndpointLog;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a webhook endpoint and its delivery log. Anything still waiting to
 * be sent to it goes with it. Shared by the web app and the API.
 */
final class DeleteWebhookEndpoint
{
    public function handle(WebhookEndpoint $endpoint, ?User $actor = null, ?CompanyApiKey $apiKey = null): void
    {
        DB::transaction(function () use ($endpoint): void {
            WebhookDelivery::query()->withoutGlobalScopes()
                ->where('company_id', $endpoint->company_id)
                ->where('webhook_endpoint_id', $endpoint->id)
                ->delete();

            $endpoint->delete();
        });

        WebhookEndpointLog::record(SecurityEvent::WebhookEndpointDeleted, $endpoint, $actor, $apiKey);
    }
}
