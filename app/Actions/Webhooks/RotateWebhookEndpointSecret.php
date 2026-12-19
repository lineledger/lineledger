<?php

namespace App\Actions\Webhooks;

use App\Enums\SecurityEvent;
use App\Enums\SensitiveFeature;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Support\Security\SensitiveFeatureGate;
use App\Support\Webhooks\WebhookEndpointLog;

/**
 * Gives a webhook endpoint a new signing secret and returns it, once. The old
 * secret stops signing at that moment: deliveries still waiting are signed
 * with the new one when they are sent. Shared by the web app and the API, and
 * behind the same two-factor rule as creating an endpoint.
 */
final class RotateWebhookEndpointSecret
{
    public function __construct(private readonly SensitiveFeatureGate $gate) {}

    public function handle(WebhookEndpoint $endpoint, ?User $actor = null, ?CompanyApiKey $apiKey = null): string
    {
        $company = Company::query()->findOrFail($endpoint->company_id);

        $this->gate->ensure(SensitiveFeature::Api, $company, $apiKey === null ? $actor : null);

        $secret = WebhookEndpoint::newSecret();

        $endpoint->forceFill([
            'secret' => $secret,
            'updated_by_user_id' => $actor?->id,
            'updated_by_api_key_id' => $apiKey?->id,
        ])->save();

        WebhookEndpointLog::record(SecurityEvent::WebhookEndpointSecretRotated, $endpoint, $actor, $apiKey);

        return $secret;
    }
}
