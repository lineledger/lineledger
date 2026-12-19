<?php

namespace App\Services\Webhooks;

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Jobs\DeliverWebhook;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Access\ApiReadableResources;
use App\Support\Http\CanonicalUrl;
use App\Support\Webhooks\WebhookEvents;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Turns events into deliveries: one row per event per subscribed endpoint,
 * each handed to the queue as a {@see DeliverWebhook} job.
 *
 * The row is written first and names when it is next due, so a delivery
 * survives whatever happens to its job: `webhooks:dispatch` (every minute)
 * queues anything pending whose time has come. That is also how retries work
 * on any queue driver, with no delayed jobs. Every job names the attempt it is
 * for, so a delivery queued more than once is still sent once per attempt.
 *
 * The payload is small on purpose. It says which record changed and where to
 * read it; the receiver fetches the record with its own API key. Even so, the
 * resource, id and document number are news of their own, so an endpoint is
 * only sent events about resources that whoever set it up may read
 * ({@see self::readableResources()}): a subscription to `*` is everything
 * they may see, not everything there is.
 */
final class WebhookDeliveries
{
    /**
     * Seconds a delivery is left to the job it was just handed to before
     * `webhooks:dispatch` may queue it again (the job was lost, or the worker
     * died mid-attempt). Longer than the job can run.
     */
    public const int CLAIM_SECONDS = 300;

    /**
     * Queue a delivery of each event to every active endpoint of its
     * organization that subscribes to it and may be told about it. Nothing for
     * an organization that has been deleted.
     *
     * @param  list<array{company_id: int, resource: string, id: int, kind: string, row_version: int|null, document_number: string|null}>  $events
     */
    public function queueEvents(array $events): void
    {
        $byCompany = [];

        foreach ($events as $event) {
            $byCompany[$event['company_id']][] = $event;
        }

        foreach ($byCompany as $companyId => $companyEvents) {
            $endpoints = WebhookEndpoint::query()->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('status', WebhookEndpointStatus::Active->value)
                ->get();

            // The query leaves a soft-deleted organization out.
            $company = $endpoints->isEmpty() ? null : Company::query()->find($companyId);

            if ($company === null) {
                continue;
            }

            $now = now();
            $readable = [];

            foreach ($companyEvents as $event) {
                $type = $event['resource'].'.'.$event['kind'];
                $payload = null;

                foreach ($endpoints as $endpoint) {
                    if (! $endpoint->subscribesTo($type)) {
                        continue;
                    }

                    $readable[$endpoint->id] ??= $this->readableResources($endpoint, $company);

                    if (! in_array($event['resource'], $readable[$endpoint->id], true)) {
                        continue;
                    }

                    // One event, one id, whichever endpoints it goes to.
                    $payload ??= self::payload($type, self::recordData($event), $now);

                    $this->queue($endpoint, $type, $event['resource'], $payload);
                }
            }
        }
    }

    /**
     * Queue the test event for one endpoint.
     */
    public function queuePing(WebhookEndpoint $endpoint): WebhookDelivery
    {
        return $this->queue($endpoint, WebhookEvents::PING, null, self::payload(
            WebhookEvents::PING,
            ['webhook_endpoint_id' => (int) $endpoint->id],
            now(),
        ));
    }

    /**
     * Queue the same event again as a new delivery ("Send again"): the same
     * event id and body, a new delivery id.
     */
    public function queueAgain(WebhookDelivery $delivery, WebhookEndpoint $endpoint): WebhookDelivery
    {
        return $this->queue($endpoint, $delivery->event_type, $delivery->resource, ['id' => $delivery->event_id, 'body' => $delivery->payload]);
    }

    /**
     * The resources an endpoint may be sent events about: what the person who
     * set it up may view in the organization, and, when they did so with an
     * API key, what that key's scopes cover. It is asked each time events are
     * queued, so a narrowed role or scope takes effect at once. Nothing once
     * that person is gone or disabled, or the key revoked or expired.
     *
     * @return list<string>
     */
    public function readableResources(WebhookEndpoint $endpoint, Company $company): array
    {
        if ($endpoint->created_by_api_key_id !== null) {
            $key = CompanyApiKey::query()->withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->find($endpoint->created_by_api_key_id);

            return $key !== null && $key->isActive() ? ApiReadableResources::forKey($key, $company) : [];
        }

        $user = $endpoint->created_by_user_id === null ? null : User::query()->find($endpoint->created_by_user_id);

        return $user === null || $user->isDisabled() ? [] : ApiReadableResources::forUser($user, $company);
    }

    /**
     * Hand every pending delivery whose time has come to the queue. Each is
     * claimed first by moving its due time on, with a compare-and-set, so two
     * runs can't both queue it; and the job is told which attempt it is for,
     * so one left over from an earlier run can't send a later attempt early.
     */
    public function dispatchDue(int $limit = 500): int
    {
        $due = WebhookDelivery::query()->withoutGlobalScopes()
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')
            ->limit($limit)
            ->get(['id', 'attempts', 'next_attempt_at']);

        $dispatched = 0;

        foreach ($due as $delivery) {
            $claimed = WebhookDelivery::query()->withoutGlobalScopes()
                ->whereKey($delivery->id)
                ->where('status', WebhookDeliveryStatus::Pending->value)
                ->where('attempts', $delivery->attempts)
                ->where('next_attempt_at', $delivery->getRawOriginal('next_attempt_at'))
                ->update(['next_attempt_at' => now()->addSeconds(self::CLAIM_SECONDS)]);

            if ($claimed === 1) {
                DeliverWebhook::dispatch((int) $delivery->id, (int) $delivery->attempts);
                $dispatched++;
            }
        }

        return $dispatched;
    }

    /**
     * Stop sending what is still pending for an endpoint that was paused or
     * disabled. A delivery that was never tried says why it wasn't; one that
     * failed and was waiting for a retry keeps the error of its last attempt.
     */
    public function cancelPending(WebhookEndpoint $endpoint, string $reason): void
    {
        $this->cancel(fn () => WebhookDelivery::query()->withoutGlobalScopes()->where('webhook_endpoint_id', $endpoint->id), $reason);
    }

    /**
     * Stop sending everything still pending for an organization (it was deleted).
     */
    public function cancelPendingForCompany(Company $company, string $reason): void
    {
        $this->cancel(fn () => WebhookDelivery::query()->withoutGlobalScopes()->where('company_id', $company->id), $reason);
    }

    /**
     * Count one test event or "send again" against the organization's allowance
     * (webhooks.manual_sends_per_minute), and refuse once it is used up. These
     * are requests a person makes the server send, at the press of a button.
     *
     * @throws ThrottleRequestsException
     */
    public function countManualSend(int $companyId): void
    {
        $key = 'webhooks:manual-send:'.$companyId;
        $allowed = max(1, (int) config('webhooks.manual_sends_per_minute', 6));

        if (RateLimiter::tooManyAttempts($key, $allowed)) {
            $seconds = RateLimiter::availableIn($key);

            throw new ThrottleRequestsException(
                __('That is enough test sends for now. Wait a minute, then try again.'),
                null,
                ['Retry-After' => (string) max(1, $seconds)],
            );
        }

        RateLimiter::hit($key, 60);
    }

    /**
     * @param  callable(): Builder<WebhookDelivery>  $deliveries
     */
    private function cancel(callable $deliveries, string $reason): void
    {
        $pending = fn () => $deliveries()->where('status', WebhookDeliveryStatus::Pending->value);

        $pending()->whereNull('error')->update(['error' => $reason]);

        $pending()->update([
            'status' => WebhookDeliveryStatus::Failed->value,
            'next_attempt_at' => null,
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array{id: string, body: string}  $payload
     */
    private function queue(WebhookEndpoint $endpoint, string $type, ?string $resource, array $payload): WebhookDelivery
    {
        $delivery = new WebhookDelivery;

        // Saved without model events: the tenant trait would otherwise stamp
        // whichever organization happens to be bound right now, and by the time
        // events are flushed that may not be the one they belong to.
        $delivery->forceFill([
            'company_id' => $endpoint->company_id,
            'webhook_endpoint_id' => $endpoint->id,
            'event_id' => $payload['id'],
            'event_type' => $type,
            'resource' => $resource,
            'payload' => $payload['body'],
            'status' => WebhookDeliveryStatus::Pending->value,
            'attempts' => 0,
            'next_attempt_at' => now()->addSeconds(self::CLAIM_SECONDS),
        ])->saveQuietly();

        DeliverWebhook::dispatch((int) $delivery->id, 0);

        return $delivery;
    }

    /**
     * What an event says about its record. A deleted record has no URL to
     * read; every other is at its own API address, built on APP_URL.
     *
     * @param  array{company_id: int, resource: string, id: int, kind: string, row_version: int|null, document_number: string|null}  $event
     * @return array<string, mixed>
     */
    private static function recordData(array $event): array
    {
        $data = [
            'resource' => $event['resource'],
            'id' => $event['id'],
            'row_version' => $event['row_version'],
            'document_number' => $event['document_number'],
        ];

        if ($event['kind'] !== WebhookEvents::DELETED) {
            $data['url'] = CanonicalUrl::to('/api/v1/'.$event['resource'].'/'.$event['id']);
        }

        return $data;
    }

    /**
     * The event as sent: its id, and the exact JSON body.
     *
     * @param  array<string, mixed>  $data
     * @return array{id: string, body: string}
     */
    private static function payload(string $type, array $data, CarbonInterface $at): array
    {
        $id = 'evt_'.Str::lower((string) Str::ulid());

        return [
            'id' => $id,
            'body' => (string) json_encode([
                'id' => $id,
                'type' => $type,
                'created_at' => $at->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
                'data' => $data,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }
}
