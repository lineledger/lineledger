<?php

namespace App\Services\Webhooks;

use App\Enums\CompanyRole;
use App\Enums\SecurityEvent;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Exceptions\Http\OutboundUrlRefused;
use App\Models\Company;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Notifications\Webhooks\WebhookEndpointDisabledNotification;
use App\Support\Http\OutboundUrlGuard;
use App\Support\Webhooks\WebhookEndpointLog;
use App\Support\Webhooks\WebhookEvents;
use App\Support\Webhooks\WebhookSignature;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Makes one attempt at a delivery and records what came of it.
 *
 * The request is a POST of the stored JSON body, signed with the endpoint's
 * secret. A 2xx answer is success; anything else, a redirect included (none is
 * followed), is a failure. The address is checked again by
 * {@see OutboundUrlGuard} right before the call, and the call is made to the
 * address the guard hands back, held to the IP addresses it passed, so what
 * was safe when the endpoint was saved can't have been pointed at the server's
 * own network since.
 *
 * Nothing of the answer is kept but its status code, and almost nothing of it
 * is read: the status comes from the headers, the body is not decompressed,
 * and the transfer is cut off after a few kilobytes. Storing or showing the
 * body would let a member read whatever an address they typed answers with,
 * and reading it all would let a receiver make the worker download gigabytes.
 * Nor is it recorded how long an attempt took when nothing answered: a port that
 * refuses does so at once and one that is filtered runs into the timeout, so the
 * figure would tell a member which ports are open at an address they typed.
 *
 * What the endpoint may be told is asked again before each attempt, not only
 * when the event was queued: a retry can come a day later, when the endpoint is
 * someone else's or its key has expired.
 *
 * With WEBHOOKS_ENABLED=false nothing is sent at all. That is asked here, where
 * every request starts, so a job queued before the switch was thrown finds it
 * off too; its delivery is left waiting, in case webhooks are soon back on.
 *
 * A failed attempt is retried on the schedule in webhooks.retry_delays. An
 * endpoint whose last few attempts got no answer at all is held: its other
 * deliveries wait, untried, and after a pause that grows to fifteen minutes one
 * of them tries it again, so an address that never answers costs the queue one
 * timeout per pause instead of one per event. An endpoint is switched to
 * disabled once it has failed webhooks.disable_after_failures times in a row AND
 * has been failing for webhooks.disable_after_hours, so a burst of events during
 * a short outage doesn't switch it off; its creator and the organization's
 * owners are told.
 */
final class WebhookSender
{
    /** How much of an answer's body is taken in before the transfer is cut off. */
    public const int MAX_RESPONSE_BYTES = 8192;

    /**
     * Seconds an endpoint is held once webhooks.hold_after_unanswered attempts
     * in a row got no answer, and after each further one; the last repeats. Kept
     * short beside the retry schedule: a receiver that is back should not wait
     * hours to hear what it missed.
     *
     * @var non-empty-list<int>
     */
    public const array HOLD_SECONDS = [60, 300, 900];

    public function __construct(
        private readonly OutboundUrlGuard $guard,
        private readonly WebhookDeliveries $deliveries,
    ) {}

    /**
     * Make the attempt the job was queued for: the delivery's next one when it
     * had already been tried `$attemptsMade` times. Any other job for that same
     * attempt, queued twice or started while this one is on the wire, finds the
     * count has moved and does nothing, so each attempt is sent once and the
     * retry schedule is kept.
     *
     * Once it is over the organization has room on the queue for another, so the
     * next in line is handed out.
     */
    public function attempt(int $deliveryId, int $attemptsMade): void
    {
        $delivery = WebhookDelivery::query()->withoutGlobalScopes()->find($deliveryId);

        if ($delivery === null || $delivery->status !== WebhookDeliveryStatus::Pending || $delivery->attempts !== $attemptsMade) {
            return;
        }

        // Turned off by the operator: put it back, its attempt unspent.
        if (! config('webhooks.enabled')) {
            $this->untried($delivery)->update(['queued_at' => null]);

            return;
        }

        $this->makeAttempt($delivery);
        $this->deliveries->handOut((int) $delivery->company_id);
    }

    private function makeAttempt(WebhookDelivery $delivery): void
    {
        $attemptsMade = $delivery->attempts;
        $isPing = $delivery->event_type === WebhookEvents::PING;

        $endpoint = WebhookEndpoint::query()->withoutGlobalScopes()
            ->where('company_id', $delivery->company_id)
            ->find($delivery->webhook_endpoint_id);

        // The query leaves an organization that has been deleted out.
        $company = Company::query()->find($delivery->company_id);

        $refusal = match (true) {
            $endpoint === null || ! $endpoint->isActive() => __('The endpoint was paused or switched off before this could be sent.'),
            $company === null => __('The organization was deleted before this could be sent.'),
            WebhookDeliveries::isTooOld($delivery) => __('This waited more than a day to be sent, so it was dropped.'),
            default => $this->deliveries->refusal($endpoint, $delivery->resource, $company),
        };

        if ($endpoint === null || $refusal !== null) {
            $this->untried($delivery)->update([
                'status' => WebhookDeliveryStatus::Failed->value,
                'response_status' => null,
                'error' => mb_substr((string) $refusal, 0, 255),
                'duration_ms' => null,
                'next_attempt_at' => null,
                'queued_at' => null,
            ]);

            return;
        }

        // Held since this was queued: put it back, its attempt unspent.
        if ($endpoint->isHeld() && ! $isPing) {
            $this->untried($delivery)->update(['queued_at' => null]);

            return;
        }

        $startedAt = now();

        // Claim the attempt: only the job that moves the count from the number
        // it was queued for sends.
        $claimed = $this->untried($delivery)->update([
            'attempts' => $attemptsMade + 1,
            'last_attempt_at' => $startedAt,
            'queued_at' => $startedAt,
        ]);

        if ($claimed !== 1) {
            return;
        }

        $delivery->attempts = $attemptsMade + 1;

        [$status, $error, $milliseconds] = $this->send($delivery, $endpoint);

        if ($error === null) {
            $this->finish($delivery, WebhookDeliveryStatus::Succeeded, $status, null, $milliseconds);
            $this->recordSuccess($endpoint);

            return;
        }

        $delay = $isPing ? null : (config('webhooks.retry_delays')[$delivery->attempts - 1] ?? null);

        // Timed from the start of the attempt, like everything recorded below:
        // counted from its end, the next attempt would give away how long this
        // one took.
        $this->finish(
            $delivery,
            $delay === null ? WebhookDeliveryStatus::Failed : WebhookDeliveryStatus::Pending,
            $status,
            $error,
            $milliseconds,
            $delay === null ? null : $startedAt->copy()->addSeconds((int) $delay),
        );

        if ($status !== null) {
            $this->endHold($endpoint);
        }

        // A test event that fails says the receiver isn't ready; it doesn't
        // count against an endpoint the way a real event going undelivered does.
        if ($isPing) {
            return;
        }

        if ($status === null) {
            $this->recordUnanswered($endpoint);
        }

        $this->recordFailure($endpoint, $error, $startedAt);
    }

    /**
     * The delivery's row as long as nobody else has made the attempt this job is
     * for, or finished it.
     *
     * @return EloquentBuilder<WebhookDelivery>
     */
    private function untried(WebhookDelivery $delivery): EloquentBuilder
    {
        return WebhookDelivery::query()->withoutGlobalScopes()
            ->whereKey($delivery->id)
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where('attempts', $delivery->attempts);
    }

    /**
     * @return array{0: int|null, 1: string|null, 2: int|null} response status, error (null on success), milliseconds taken (null when nothing answered)
     */
    private function send(WebhookDelivery $delivery, WebhookEndpoint $endpoint): array
    {
        $started = microtime(true);
        $status = null;
        $failure = null;

        try {
            // Without curl there is no way to hold the connection to the checked address.
            if (! extension_loaded('curl')) {
                throw new OutboundUrlRefused(OutboundUrlGuard::REASON_BLOCKED, __('Webhooks need PHP\'s curl extension, which this server doesn\'t have.'));
            }

            $target = $this->guard->resolve($endpoint->url);
            $timestamp = now()->getTimestamp();

            // Looking the name up is part of the attempt: a slow name server
            // takes from the time the call has, not on top of it.
            $secondsLeft = max(1, (int) config('webhooks.timeout', 10) - (int) floor(microtime(true) - $started));

            $response = Http::withHeaders([
                'LineLedger-Event' => $delivery->event_type,
                'LineLedger-Delivery' => (string) $delivery->id,
                WebhookSignature::HEADER => WebhookSignature::header($endpoint->secret, $timestamp, $delivery->payload),
            ])
                ->withUserAgent('LineLedger/'.config('version.app').' (webhooks)')
                ->withBody($delivery->payload, 'application/json')
                ->accept('application/json')
                ->connectTimeout(min($secondsLeft, (int) config('webhooks.connect_timeout', 5)))
                ->timeout($secondsLeft)
                ->withoutRedirecting()
                ->withOptions([
                    ...$target->pinnedOptions(),
                    // The status is all that is wanted: take it from the headers,
                    // leave the body as sent (a compressed one is not inflated)
                    // and stop the transfer once it runs past a few kilobytes.
                    'decode_content' => false,
                    'on_headers' => function (ResponseInterface $answer) use (&$status): void {
                        $status = $answer->getStatusCode();
                    },
                    'progress' => fn (int $expected, int $received): bool => $received > self::MAX_RESPONSE_BYTES,
                ])
                ->post($target->url);

            $status ??= $response->status();
        } catch (OutboundUrlRefused $refused) {
            $failure = $refused->getMessage();
        } catch (ConnectionException) {
            $failure = __('Could not connect, or no answer came in time.');
        } catch (Throwable $e) {
            // Cutting the transfer off after the headers ends in an exception
            // too; that one is expected and says nothing.
            if ($status === null) {
                report($e);
            }

            $failure = __('The request could not be sent.');
        }

        $milliseconds = (int) round((microtime(true) - $started) * 1000);

        // Once the headers have arrived the answer is known, whatever became of
        // the rest of the transfer (cut off above, or dropped by the receiver).
        if ($status !== null) {
            return [$status, match (true) {
                $status >= 200 && $status < 300 => null,
                $status >= 300 && $status < 400 => __('The address answered with a redirect (:status). Redirects are not followed; enter the final address.', ['status' => $status]),
                default => __('The address answered :status.', ['status' => $status]),
            }, $milliseconds];
        }

        return [null, $failure ?? __('The request could not be sent.'), null];
    }

    /**
     * Record what came of an attempt that was made. A retry is only scheduled
     * while the delivery is still pending: it may have been dropped while the
     * request was out, because the endpoint was paused or changed hands, and must
     * not come back to life for whoever has it now.
     */
    private function finish(WebhookDelivery $delivery, WebhookDeliveryStatus $status, ?int $responseStatus, ?string $error, ?int $milliseconds, ?CarbonInterface $nextAttemptAt = null): void
    {
        $now = now();

        WebhookDelivery::query()->withoutGlobalScopes()
            ->whereKey($delivery->id)
            ->when($status === WebhookDeliveryStatus::Pending, fn (EloquentBuilder $query) => $query->where('status', WebhookDeliveryStatus::Pending->value))
            ->update([
                'status' => $status->value,
                'response_status' => $responseStatus,
                'error' => $error === null ? null : mb_substr($error, 0, 255),
                'duration_ms' => $milliseconds,
                'delivered_at' => $status === WebhookDeliveryStatus::Succeeded ? $now : null,
                'next_attempt_at' => $nextAttemptAt,
                'queued_at' => null,
                'updated_at' => $now,
            ]);
    }

    /**
     * The endpoint's row, for bookkeeping: a plain query, so a delivery result
     * moves neither its row_version nor its updated_at. Neither is a change to
     * the endpoint, and updated_at is what `updated_since` reads.
     */
    private function bookkeeping(WebhookEndpoint $endpoint): Builder
    {
        return WebhookEndpoint::query()->withoutGlobalScopes()->whereKey($endpoint->id)->toBase();
    }

    private function recordSuccess(WebhookEndpoint $endpoint): void
    {
        $this->bookkeeping($endpoint)->update([
            'consecutive_failures' => 0,
            'failing_since' => null,
            'unanswered_attempts' => 0,
            'held_until' => null,
            'last_success_at' => now(),
        ]);
    }

    /**
     * Something answered, whatever it said: the endpoint's other deliveries no
     * longer wait to find out whether anything is there.
     */
    private function endHold(WebhookEndpoint $endpoint): void
    {
        $this->bookkeeping($endpoint)->where('unanswered_attempts', '>', 0)->update(['unanswered_attempts' => 0, 'held_until' => null]);
    }

    /**
     * Nothing answered. Once that has happened webhooks.hold_after_unanswered
     * times in a row the endpoint is held, longer each time the one delivery sent
     * after a hold goes unanswered too. An attempt that was already out when the
     * hold began says nothing new, and counts for nothing.
     */
    private function recordUnanswered(WebhookEndpoint $endpoint): void
    {
        $now = now();

        $counted = $this->bookkeeping($endpoint)
            ->where(fn (Builder $query) => $query->whereNull('held_until')->orWhere('held_until', '<=', $now))
            ->update(['unanswered_attempts' => DB::raw('unanswered_attempts + 1')]);

        $over = (int) $this->bookkeeping($endpoint)->value('unanswered_attempts') - WebhookDeliveries::holdAfter();

        if ($counted === 1 && $over >= 0) {
            $this->bookkeeping($endpoint)->update([
                'held_until' => $now->copy()->addSeconds(self::HOLD_SECONDS[min($over, count(self::HOLD_SECONDS) - 1)]),
            ]);
        }
    }

    private function recordFailure(WebhookEndpoint $endpoint, string $error, CarbonInterface $startedAt): void
    {
        $now = now();

        $this->bookkeeping($endpoint)->update([
            'consecutive_failures' => DB::raw('consecutive_failures + 1'),
            'last_failure_at' => $startedAt,
            'last_failure_reason' => mb_substr($error, 0, 255),
        ]);

        // The run of failures began with the first of them.
        $this->bookkeeping($endpoint)->whereNull('failing_since')->update(['failing_since' => $startedAt]);

        // Switched off only when it has failed often enough AND for long enough:
        // twenty events during a one-minute outage are twenty failures, and no
        // reason to stop. Whichever attempt crosses both lines does it, once:
        // the compare-and-set on status lets only one through. This one is a
        // change to the endpoint, so its version and updated_at move.
        $disabled = $this->bookkeeping($endpoint)
            ->where('status', WebhookEndpointStatus::Active->value)
            ->where('consecutive_failures', '>=', max(1, (int) config('webhooks.disable_after_failures', 20)))
            ->where('failing_since', '<=', $now->copy()->subHours(max(0, (int) config('webhooks.disable_after_hours', 24))))
            ->update([
                'status' => WebhookEndpointStatus::Disabled->value,
                'disabled_at' => $now,
                'row_version' => DB::raw('row_version + 1'),
                'updated_at' => $now,
            ]);

        if ($disabled !== 1) {
            return;
        }

        WebhookEventRecorder::forget((int) $endpoint->company_id);

        $endpoint->refresh();
        $this->deliveries->cancelPending($endpoint, __('The endpoint was switched off after repeated failures.'));

        WebhookEndpointLog::record(SecurityEvent::WebhookEndpointDisabled, $endpoint, extra: [
            'consecutive_failures' => $endpoint->consecutive_failures,
            'failing_since' => $endpoint->failing_since?->toIso8601String(),
        ]);

        $this->notifyDisabled($endpoint);
    }

    /**
     * Tell the person who set the endpoint up (while they are still a member)
     * and the organization's owners.
     */
    private function notifyDisabled(WebhookEndpoint $endpoint): void
    {
        $company = Company::query()->find($endpoint->company_id);

        if ($company === null) {
            return;
        }

        $recipients = $company->members()
            ->where(fn ($query) => $query
                ->where('company_members.role', CompanyRole::Owner->value)
                ->orWhere('users.id', $endpoint->created_by_user_id))
            ->get()
            ->reject(fn (User $user): bool => $user->isDisabled())
            ->unique('id');

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new WebhookEndpointDisabledNotification($endpoint, $company));
        }
    }
}
