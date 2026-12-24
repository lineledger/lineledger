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
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns events into deliveries: one row per event per subscribed endpoint,
 * each handed to the queue as a {@see DeliverWebhook} job when its turn comes.
 *
 * The row is written first and names when it is next due, so a delivery
 * survives whatever happens to its job: `webhooks:dispatch` (every minute)
 * hands out anything pending whose time has come. That is also how retries work
 * on any queue driver, with no delayed jobs. Every job names the attempt it is
 * for, so a delivery queued more than once is still sent once per attempt.
 *
 * Each delivery calls an address a member typed, which may take its whole
 * timeout and never answer, on a queue other organizations (and perhaps mail
 * and backups) use too. So {@see self::handOut()} keeps at most
 * webhooks.max_queued_per_organization of one organization's on the queue, and
 * hands out the next as each finishes: however much one organization has to
 * send, everyone else waits behind no more than that many. One person can have
 * many organizations, so where webhooks share the default queue (no
 * WEBHOOKS_QUEUE) webhooks.max_queued_on_shared_queue limits all of them
 * together, and each place that comes free goes to the organization with the
 * fewest there ({@see self::handOutInTurn()}). What finds no room stays pending.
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
     * Seconds a delivery is left to the job it was just handed to before it may
     * be handed out again (the job was lost, or the worker died mid-attempt).
     * Longer than the job can run.
     */
    public const int CLAIM_SECONDS = 300;

    /**
     * Seconds past the end of the retry schedule a delivery may still go out:
     * each retry waits for the every-minute command and its turn on the queue.
     */
    private const int LATENESS_ALLOWED_SECONDS = 3600;

    /** Seconds to wait for another process that is handing out for the same organization. */
    private const int LOCK_WAIT_SECONDS = 3;

    /**
     * The organizations this process is handing out for right now, and whether
     * another round was asked for meanwhile. On the sync queue a job runs where
     * it is dispatched, and finishing it asks for the next: without this, a
     * thousand waiting deliveries would be a thousand calls deep.
     *
     * @var array<int, bool>
     */
    private static array $handingOut = [];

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

                    $this->write($endpoint, $type, $event['resource'], $payload);
                }
            }

            $this->handOutAfterCommit($companyId);
        }
    }

    /**
     * Queue the test event for one endpoint.
     */
    public function queuePing(WebhookEndpoint $endpoint): WebhookDelivery
    {
        $delivery = $this->write($endpoint, WebhookEvents::PING, null, self::payload(
            WebhookEvents::PING,
            ['webhook_endpoint_id' => (int) $endpoint->id],
            now(),
        ));

        $this->handOutAfterCommit((int) $endpoint->company_id);

        return $delivery;
    }

    /**
     * Queue the same event again as a new delivery ("Send again"): the same
     * event id and body, a new delivery id.
     */
    public function queueAgain(WebhookDelivery $delivery, WebhookEndpoint $endpoint): WebhookDelivery
    {
        $again = $this->write($endpoint, $delivery->event_type, $delivery->resource, ['id' => $delivery->event_id, 'body' => $delivery->payload]);

        $this->handOutAfterCommit((int) $endpoint->company_id);

        return $again;
    }

    /**
     * The resources an endpoint may be sent events about: what the person who
     * set it up may view in the organization, and, when they did so with an
     * API key, what that key's scopes cover. It is asked each time events are
     * queued and again each time one is sent, so a narrowed role or scope takes
     * effect at once. Nothing once that person is gone or disabled, or the key
     * revoked or expired.
     *
     * @return list<string>
     */
    public function readableResources(WebhookEndpoint $endpoint, Company $company): array
    {
        if ($endpoint->created_by_api_key_id !== null) {
            $key = $this->activeKey($endpoint);

            return $key === null ? [] : ApiReadableResources::forKey($key, $company);
        }

        $user = $endpoint->created_by_user_id === null ? null : User::query()->find($endpoint->created_by_user_id);

        return $user === null || $user->isDisabled() ? [] : ApiReadableResources::forUser($user, $company);
    }

    /**
     * Why an endpoint, as it stands now, may not be sent something about this
     * resource (null for a test event), or null when it may. Asked before every
     * attempt and before anything is sent again by hand: a delivery can wait a
     * day for its retry, and in that time the key can expire, its creator's role
     * can change, and the endpoint can pass to someone who may see less.
     */
    public function refusal(WebhookEndpoint $endpoint, ?string $resource, Company $company): ?string
    {
        if (! config('webhooks.enabled')) {
            return __('Webhooks are turned off on this installation.');
        }

        if ($endpoint->created_by_api_key_id !== null && $this->activeKey($endpoint) === null) {
            return __('The API key that registered this endpoint has expired or been revoked. Pause the endpoint and turn it back on to take it over.');
        }

        if ($resource !== null && ! in_array($resource, $this->readableResources($endpoint, $company), true)) {
            return __('This endpoint is no longer sent events about :resource, because whoever set it up can\'t read them.', [
                'resource' => $resource,
            ]);
        }

        return null;
    }

    /**
     * Hand out every organization's deliveries whose time has come, each as far
     * as it has room on the queue. The organizations are taken in no particular
     * order, so one with a long backlog is not served before the others; on a
     * shared queue, in turn.
     */
    public function dispatchDue(int $limit = 500): int
    {
        if (! config('webhooks.enabled')) {
            return 0;
        }

        $this->warnOfUnservedQueue();

        if (self::sharedQueueLimit() !== null) {
            return $this->handOutInTurn($limit);
        }

        $companies = $this->waiting()
            ->where('next_attempt_at', '<=', now())
            ->distinct()
            ->pluck('company_id')
            ->shuffle();

        $dispatched = 0;

        foreach ($companies as $companyId) {
            if ($dispatched >= $limit) {
                break;
            }

            $dispatched += $this->handOut((int) $companyId, $limit - $dispatched);
        }

        return $dispatched;
    }

    /**
     * Hand an organization's next due deliveries to the queue, oldest first, up
     * to the number it may have there at once. Called when events are written,
     * when an attempt ends, and every minute. Returns how many were handed out:
     * none while the operator has webhooks turned off.
     */
    public function handOut(int $companyId, int $most = PHP_INT_MAX): int
    {
        if (! config('webhooks.enabled')) {
            return 0;
        }

        if (isset(self::$handingOut[$companyId])) {
            self::$handingOut[$companyId] = true;

            return 0;
        }

        self::$handingOut[$companyId] = false;
        $handedOut = 0;

        try {
            do {
                // Claimed under a lock, queued after it is let go: on the sync
                // queue the job runs right here.
                foreach ($this->claimNext($companyId, $most - $handedOut) as $deliveryId => $attemptsMade) {
                    DeliverWebhook::dispatch($deliveryId, $attemptsMade);
                    $handedOut++;
                }
            } while ($handedOut < $most && self::askedAgain($companyId));
        } finally {
            unset(self::$handingOut[$companyId]);
        }

        return $handedOut;
    }

    /**
     * An attempt of this organization's has ended: hand out what follows it. On
     * a shared queue its place goes to whoever's turn it is, which may be
     * another organization.
     */
    public function handOutNext(int $companyId): int
    {
        // Within a hand-out the job ran where it was dispatched (the sync
        // queue), and whoever is handing out carries on once this returns.
        if (self::sharedQueueLimit() === null || self::$handingOut !== []) {
            return $this->handOut($companyId);
        }

        return $this->handOutInTurn();
    }

    /**
     * Fill the places webhooks have on a shared queue one at a time, each with a
     * delivery of the organization that has the fewest there, whichever that is
     * among equals.
     */
    private function handOutInTurn(int $most = PHP_INT_MAX): int
    {
        if (! config('webhooks.enabled')) {
            return 0;
        }

        $handedOut = 0;
        $passedOver = [];

        while ($handedOut < $most) {
            $companyId = $this->nextInTurn($passedOver);

            if ($companyId === null) {
                break;
            }

            if ($this->handOut($companyId, 1) === 0) {
                $passedOver[] = $companyId;
            } else {
                $handedOut++;
            }
        }

        return $handedOut;
    }

    /**
     * The organization whose turn it is for a place on a shared queue, or null
     * when there is no place or nothing to send.
     *
     * @param  list<int>  $passedOver  organizations that turned out to have nothing to hand out
     */
    private function nextInTurn(array $passedOver): ?int
    {
        $queued = $this->queued()
            ->toBase()
            ->selectRaw('company_id, count(*) as deliveries')
            ->groupBy('company_id')
            ->pluck('deliveries', 'company_id')
            ->map(fn (mixed $count): int => (int) $count);

        if ($queued->sum() >= (self::sharedQueueLimit() ?? PHP_INT_MAX)) {
            return null;
        }

        $full = $queued->filter(fn (int $count): bool => $count >= self::organizationLimit())->keys()->all();

        $next = $this->waiting()
            ->where('next_attempt_at', '<=', now())
            ->whereNotIn('company_id', [...$full, ...$passedOver])
            ->where(fn (Builder $query) => $query
                ->whereNotIn('webhook_endpoint_id', WebhookEndpoint::query()->withoutGlobalScopes()->select('id')->where('held_until', '>', now()))
                ->orWhere('event_type', WebhookEvents::PING))
            ->distinct()
            ->pluck('company_id')
            ->shuffle()
            ->sortBy(fn (int $companyId): int => $queued->get($companyId, 0))
            ->first();

        return $next === null ? null : (int) $next;
    }

    /**
     * Most deliveries of one organization on the queue at once.
     */
    private static function organizationLimit(): int
    {
        return max(1, (int) config('webhooks.max_queued_per_organization', 3));
    }

    /**
     * Most deliveries of all organizations together on a queue that carries
     * other work too, or null when webhooks have their own.
     */
    private static function sharedQueueLimit(): ?int
    {
        return config('queue.webhooks') === null
            ? max(1, (int) config('webhooks.max_queued_on_shared_queue', 6))
            : null;
    }

    /**
     * Stop sending what is still pending for an endpoint that was paused,
     * disabled or taken over. A delivery that was never tried says why it
     * wasn't; one that failed and was waiting for a retry keeps the error of its
     * last attempt.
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
            'queued_at' => null,
            'updated_at' => now(),
        ]);
    }

    /**
     * The key that registered the endpoint, while it still works.
     */
    private function activeKey(WebhookEndpoint $endpoint): ?CompanyApiKey
    {
        $key = CompanyApiKey::query()->withoutGlobalScopes()
            ->where('company_id', $endpoint->company_id)
            ->find($endpoint->created_by_api_key_id);

        return $key !== null && $key->isActive() ? $key : null;
    }

    /**
     * Hand out once the rows just written are committed, or at once when no
     * transaction is open. A failure here (the queue or the cache is down) is
     * reported, not thrown: the rows are safe, and webhooks:dispatch takes them
     * up within the minute.
     */
    private function handOutAfterCommit(int $companyId): void
    {
        DB::afterCommit(function () use ($companyId): void {
            try {
                $this->handOut($companyId);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Whether a job that ran while this process was handing out asked for another
     * round. Asking answers it.
     */
    private static function askedAgain(int $companyId): bool
    {
        $asked = self::$handingOut[$companyId] ?? false;
        self::$handingOut[$companyId] = false;

        return $asked;
    }

    /**
     * Pending deliveries no job is looking after: never handed out, or handed
     * out so long ago that the job must have been lost.
     *
     * @return Builder<WebhookDelivery>
     */
    private function waiting(): Builder
    {
        return WebhookDelivery::query()->withoutGlobalScopes()
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where(fn (Builder $query) => $query
                ->whereNull('queued_at')
                ->orWhere('queued_at', '<=', now()->subSeconds(self::CLAIM_SECONDS)));
    }

    /**
     * Deliveries that are on the queue, or being sent.
     *
     * @return Builder<WebhookDelivery>
     */
    private function queued(): Builder
    {
        return WebhookDelivery::query()->withoutGlobalScopes()
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where('queued_at', '>', now()->subSeconds(self::CLAIM_SECONDS));
    }

    /**
     * Claim the organization's next due deliveries, one at a time, while it has
     * room on the queue. An endpoint that is being held gets nothing but test
     * events, and one whose hold has just run out gets a single delivery to try
     * it with. One process at a time: two that each counted the room first would
     * both fill it. The places on a shared queue are counted for everyone, so
     * there it is one process at a time across the installation too.
     *
     * @return array<int, int> delivery id => the attempts it had already had
     */
    private function claimNext(int $companyId, int $most): array
    {
        $lock = Cache::lock('webhooks:hand-out:'.$companyId, 30);

        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            // Whoever holds it is handing out; what it leaves goes out as those
            // attempts end, or with the next webhooks:dispatch.
            return [];
        }

        $sharedLimit = self::sharedQueueLimit();
        $sharedLock = $sharedLimit === null ? null : Cache::lock('webhooks:hand-out-shared', 30);

        try {
            $sharedLock?->block(self::LOCK_WAIT_SECONDS);
        } catch (Throwable $e) {
            $lock->release();

            return $e instanceof LockTimeoutException ? [] : throw $e;
        }

        try {
            $queued = $this->queued()->where('company_id', $companyId)->pluck('webhook_endpoint_id');

            $room = min($most, self::organizationLimit() - $queued->count());

            if ($sharedLimit !== null) {
                $room = min($room, $sharedLimit - $this->queued()->count());
            }

            if ($room < 1) {
                return [];
            }

            // The endpoints whose last attempts got no answer.
            $unanswered = WebhookEndpoint::query()->withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('unanswered_attempts', '>=', self::holdAfter())
                ->get(['id', 'held_until']);

            $skip = $unanswered
                ->filter(fn (WebhookEndpoint $endpoint): bool => $endpoint->isHeld() || $queued->contains($endpoint->id))
                ->modelKeys();

            $claimed = [];

            while (count($claimed) < $room) {
                $next = $this->waiting()
                    ->where('company_id', $companyId)
                    ->where('next_attempt_at', '<=', now())
                    ->where(fn (Builder $query) => $query
                        ->whereNotIn('webhook_endpoint_id', $skip)
                        ->orWhere('event_type', WebhookEvents::PING))
                    ->orderBy('next_attempt_at')
                    ->orderBy('id')
                    ->first(['id', 'attempts', 'webhook_endpoint_id']);

                if ($next === null) {
                    break;
                }

                // Compare-and-set: the attempt that was under way when its claim
                // ran out may be recording its result at this moment.
                $won = $this->waiting()
                    ->whereKey($next->id)
                    ->where('attempts', $next->attempts)
                    ->update(['queued_at' => now()]);

                if ($won === 1) {
                    $claimed[(int) $next->id] = (int) $next->attempts;
                }

                if ($unanswered->contains($next->webhook_endpoint_id)) {
                    $skip[] = $next->webhook_endpoint_id;
                }
            }

            return $claimed;
        } finally {
            $sharedLock?->release();
            $lock->release();
        }
    }

    /**
     * Whether a delivery has outlived its retry schedule. One that is tried on
     * time is finished by then; one still waiting was left lying, because no
     * worker ran or the operator had webhooks turned off, and what it reports is
     * old news that the receiver's own sync has picked up.
     */
    public static function isTooOld(WebhookDelivery $delivery): bool
    {
        $life = array_sum((array) config('webhooks.retry_delays')) + self::LATENESS_ALLOWED_SECONDS;

        return $delivery->created_at !== null && $delivery->created_at->lt(now()->subSeconds($life));
    }

    /**
     * How many attempts in a row may go unanswered before an endpoint is held.
     */
    public static function holdAfter(): int
    {
        return max(1, (int) config('webhooks.hold_after_unanswered', 3));
    }

    /**
     * WEBHOOKS_QUEUE names a queue, and only the operator knows whether a worker
     * listens to it. One that nothing listens to would leave every webhook
     * unsent without a word, so say so in the log, once an hour, when deliveries
     * were handed to it and never taken up.
     */
    private function warnOfUnservedQueue(): void
    {
        $queue = config('queue.webhooks');

        if ($queue === null) {
            return;
        }

        $untouched = WebhookDelivery::query()->withoutGlobalScopes()
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where('queued_at', '<=', now()->subSeconds(self::CLAIM_SECONDS))
            ->where(fn (Builder $query) => $query->whereNull('last_attempt_at')->orWhereColumn('last_attempt_at', '<', 'queued_at'))
            ->count();

        if ($untouched > 0 && Cache::add('webhooks:unserved-queue-warning', true, now()->addHour())) {
            Log::warning('Webhooks are waiting and no queue worker has taken them up. WEBHOOKS_QUEUE names the queue they are on: a worker must listen to it (php artisan queue:work --queue=default,'.$queue.'), or leave WEBHOOKS_QUEUE empty to send them on the default queue.', [
                'queue' => $queue,
                'waiting' => $untouched,
            ]);
        }
    }

    /**
     * Write a delivery, due now and waiting its turn.
     *
     * @param  array{id: string, body: string}  $payload
     */
    private function write(WebhookEndpoint $endpoint, string $type, ?string $resource, array $payload): WebhookDelivery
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
            'next_attempt_at' => now(),
        ])->saveQuietly();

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
