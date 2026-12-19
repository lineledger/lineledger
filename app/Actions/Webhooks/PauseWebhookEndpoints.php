<?php

namespace App\Actions\Webhooks;

use App\Enums\SecurityEvent;
use App\Enums\WebhookEndpointStatus;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookDeliveries;
use App\Support\Webhooks\WebhookEndpointLog;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pauses the webhook endpoints someone set up when they stop being able to
 * answer for them: the member was removed, had their role narrowed or their
 * account disabled, or the API key that registered the endpoint was revoked.
 *
 * An endpoint is a standing feed of what changes in the organization, to an
 * address its creator chose, so it must not outlive their access the way a
 * forgotten setting would. It is paused, not deleted: what was waiting to be
 * sent is dropped, the reason is kept on the endpoint and in the security log,
 * and an owner who wants it can turn it back on, which makes it theirs.
 */
final class PauseWebhookEndpoints
{
    public function __construct(private readonly WebhookDeliveries $deliveries) {}

    /**
     * The active endpoints a member set up, in one organization or (for an
     * account disabled across the installation) in all of them.
     */
    public function forUser(User $user, ?Company $company, string $reason): int
    {
        return $this->pause(
            WebhookEndpoint::query()->withoutGlobalScopes()
                ->where('created_by_user_id', $user->id)
                ->when($company !== null, fn (Builder $query) => $query->where('company_id', $company?->id)),
            $reason,
        );
    }

    /**
     * The active endpoints registered with an API key.
     */
    public function forApiKey(CompanyApiKey $key, string $reason): int
    {
        return $this->pause(
            WebhookEndpoint::query()->withoutGlobalScopes()
                ->where('company_id', $key->company_id)
                ->where('created_by_api_key_id', $key->id),
            $reason,
        );
    }

    /**
     * @param  Builder<WebhookEndpoint>  $endpoints
     */
    private function pause(Builder $endpoints, string $reason): int
    {
        $paused = 0;

        foreach ($endpoints->where('status', WebhookEndpointStatus::Active->value)->get() as $endpoint) {
            // Through the model, so its version moves and anyone who asked
            // whether the organization has a listener asks again.
            $endpoint->forceFill([
                'status' => WebhookEndpointStatus::Paused,
                'paused_reason' => mb_substr($reason, 0, 255),
                'consecutive_failures' => 0,
                'failing_since' => null,
            ])->save();

            $this->deliveries->cancelPending($endpoint, $reason);

            WebhookEndpointLog::record(SecurityEvent::WebhookEndpointUpdated, $endpoint, extra: [
                'changed' => ['status'],
                'status_from' => WebhookEndpointStatus::Active->value,
                'status_to' => WebhookEndpointStatus::Paused->value,
                'reason' => $reason,
            ]);

            $paused++;
        }

        return $paused;
    }
}
