<?php

namespace App\Support\Webhooks;

use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Audit\SecurityLogRecorder;

/**
 * The security-log entry for a change to a webhook endpoint, the same from the
 * web app and the API. It names the endpoint by id and host: never its secret,
 * and never the rest of its address, which often carries a token.
 */
final class WebhookEndpointLog
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public static function record(SecurityEvent $event, WebhookEndpoint $endpoint, ?User $actor = null, ?CompanyApiKey $apiKey = null, array $extra = []): void
    {
        $company = Company::query()->find($endpoint->company_id);

        app(SecurityLogRecorder::class)->record($event, $actor, metadata: [
            'company_id' => $endpoint->company_id,
            'webhook_endpoint_id' => $endpoint->id,
            'host' => parse_url($endpoint->url, PHP_URL_HOST) ?: null,
            'via' => $apiKey !== null ? 'api' : ($actor !== null ? 'web' : 'system'),
            ...($apiKey !== null ? ['api_key_id' => $apiKey->id] : []),
            ...$extra,
        ], company: $company);
    }
}
