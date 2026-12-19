<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Webhooks\DeleteWebhookEndpoint;
use App\Actions\Webhooks\RotateWebhookEndpointSecret;
use App\Actions\Webhooks\SaveWebhookEndpoint;
use App\Actions\Webhooks\SendWebhookPing;
use App\Http\Api\ListConfig;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Requests\Api\V1\StoreWebhookEndpointRequest;
use App\Http\Requests\Api\V1\UpdateWebhookEndpointRequest;
use App\Http\Resources\Api\V1\WebhookDeliveryResource;
use App\Http\Resources\Api\V1\WebhookEndpointResource;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Support\Access\ApiReadableResources;
use App\Support\Api\IdempotencyClaims;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Webhook endpoints: the addresses LineLedger calls when a record changes. An
 * integration registers its own with its API key, capped like every other
 * call at what the key's creator may do (Activity::ApiKeys). Every write goes
 * through the same Actions as Settings → Webhooks.
 *
 * A key is only ever told about records it could read: an endpoint is sent
 * only events for resources whoever set it up may read (WebhookDeliveries),
 * and the delivery log shows a key only those rows.
 *
 * The signing secret is in the response to a create and to a rotate, and
 * nowhere else. Those two responses are kept encrypted for Idempotency-Key
 * replays (IdempotencyClaims::seal()).
 */
class WebhookEndpointController extends ApiController
{
    use AppliesApiListFilters;

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = WebhookEndpoint::query();

        $this->applyApiListFilters($query, $request, ListConfig::for('webhook-endpoints'));

        return WebhookEndpointResource::collection($this->paginateApi($query, $request));
    }

    public function show(WebhookEndpoint $webhookEndpoint): WebhookEndpointResource
    {
        return new WebhookEndpointResource($webhookEndpoint);
    }

    public function store(StoreWebhookEndpointRequest $request): JsonResponse
    {
        $secret = null;

        $endpoint = $this->writing(function () use ($request, &$secret): WebhookEndpoint {
            ['endpoint' => $endpoint, 'secret' => $secret] = app(SaveWebhookEndpoint::class)
                ->handle($this->company(), $request->validated(), null, $this->actor(), $this->apiKey());

            return $endpoint;
        });

        IdempotencyClaims::seal();

        return (new WebhookEndpointResource($endpoint))->withSecret($secret)->response()->setStatusCode(201);
    }

    public function update(UpdateWebhookEndpointRequest $request, WebhookEndpoint $webhookEndpoint): WebhookEndpointResource
    {
        $endpoint = $this->posting(fn (): WebhookEndpoint => app(SaveWebhookEndpoint::class)
            ->handle($this->company(), $request->validated(), $webhookEndpoint, $this->actor(), $this->apiKey())['endpoint']);

        return new WebhookEndpointResource($endpoint);
    }

    public function destroy(WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $this->posting(fn () => app(DeleteWebhookEndpoint::class)->handle($webhookEndpoint, $this->actor(), $this->apiKey()));

        return response()->json(null, 204);
    }

    /**
     * POST …/ping: queue a `ping` event for this endpoint. 202 with the
     * delivery; read how it went from the delivery log.
     */
    public function ping(WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        if (! $webhookEndpoint->isActive()) {
            $this->conflict("This endpoint is {$webhookEndpoint->status->value}, so nothing is sent to it. Set its status to active first.");
        }

        $delivery = $this->posting(fn () => app(SendWebhookPing::class)->handle($webhookEndpoint));

        // The job is queued once the write above has committed. On the sync
        // queue it has run by now, so read what came of it.
        return (new WebhookDeliveryResource($delivery->refresh()))->response()->setStatusCode(202);
    }

    /**
     * POST …/rotate: a new signing secret, returned once. The old one stops
     * signing immediately.
     */
    public function rotate(WebhookEndpoint $webhookEndpoint): WebhookEndpointResource
    {
        $secret = $this->posting(fn (): string => app(RotateWebhookEndpointSecret::class)->handle($webhookEndpoint, $this->actor(), $this->apiKey()));

        IdempotencyClaims::seal();

        return (new WebhookEndpointResource($webhookEndpoint))->withSecret($secret);
    }

    /**
     * GET …/deliveries: the endpoint's delivery log, newest first. A row is
     * shown only if the key could read the resource it is about (its scopes,
     * and its creator's View permission), the rule GET /deletions follows: the
     * log names records, and must not name any the key couldn't list. Test
     * events are about no record and are always shown.
     */
    public function deliveries(Request $request, WebhookEndpoint $webhookEndpoint): AnonymousResourceCollection
    {
        $readable = ApiReadableResources::forKey($this->apiKey() ?? abort(401), $this->company());

        $query = $webhookEndpoint->deliveries()->getQuery()
            ->orderByDesc('id')
            ->where(fn (Builder $visible) => $visible->whereNull('resource')->orWhereIn('resource', $readable));

        return WebhookDeliveryResource::collection($this->paginateApi($query, $request));
    }

    private function apiKey(): ?CompanyApiKey
    {
        $key = app()->bound('current_api_key') ? app('current_api_key') : null;

        return $key instanceof CompanyApiKey ? $key : null;
    }

    /**
     * The person the key acts for: whoever created it.
     */
    private function actor(): ?User
    {
        $actor = $this->apiKey()?->createdByUser;

        return $actor instanceof User ? $actor : null;
    }
}
