<?php

namespace App\Actions\Webhooks;

use App\Enums\SecurityEvent;
use App\Enums\SensitiveFeature;
use App\Enums\WebhookEndpointStatus;
use App\Exceptions\EditLocks\EditLockLostException;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookDeliveries;
use App\Support\Http\OutboundUrlGuard;
use App\Support\Locales;
use App\Support\Security\SensitiveFeatureGate;
use App\Support\Webhooks\CheckedWebhookAddress;
use App\Support\Webhooks\WebhookEndpointLog;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates or updates a webhook endpoint. Shared by Settings → Webhooks and
 * /api/v1/webhook-endpoints, so both check the address the same way
 * ({@see OutboundUrlGuard}), hold the same limit and leave the same
 * security-log entry.
 *
 * $data, every key optional on an update:
 *   url:         string
 *   description: ?string
 *   events:      list<string>   `*`, `invoices.*`, `invoices.updated`, …
 *   status:      'active' | 'paused'
 *
 * Creating one needs the organization's two-factor rule for API access to be
 * met (SensitiveFeature::Api), like creating an API key. So does pointing one
 * at another address, adding events to it or turning it back on, which come to
 * the same thing. The secret is made here and returned once; it is stored
 * encrypted and never shown again.
 *
 * Whoever makes an endpoint, points it at an address, adds events to it or turns
 * it on answers for it from then on (created_by_*): it is sent only what they
 * may read, and it is paused if they lose their access. What was still waiting
 * to be sent under whoever answered for it before is dropped. Taking events away
 * or changing the description hands nothing over. Every change also records who
 * made it (updated_by_*).
 *
 * The address is looked up first, outside any transaction
 * ({@see CheckedWebhookAddress}), and that can take seconds. So an update then
 * reads the endpoint again, locked, and decides everything on that: the copy it
 * was handed may be out of date by now.
 *
 * The address is stored as the guard hands it back: lower-case scheme and
 * host, nothing after a `#`. That is the form that is called.
 */
final class SaveWebhookEndpoint
{
    /**
     * Columns that move along with a change but aren't one themselves.
     *
     * @var list<string>
     */
    private const array BOOKKEEPING = [
        'consecutive_failures', 'failing_since', 'unanswered_attempts', 'held_until', 'disabled_at', 'paused_reason',
        'created_by_user_id', 'created_by_api_key_id', 'updated_by_user_id', 'updated_by_api_key_id',
    ];

    public function __construct(
        private readonly OutboundUrlGuard $guard,
        private readonly SensitiveFeatureGate $gate,
        private readonly WebhookDeliveries $deliveries,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  User|null  $actor  who is doing this: the signed-in member, or the person who created the API key
     * @param  CompanyApiKey|null  $apiKey  the key, when the API is doing it
     * @param  CheckedWebhookAddress|null  $address  what came of looking `url` up, when the caller has already done it. Required of a caller that is inside a transaction
     * @param  int|null  $seenVersion  the endpoint's row_version as the person saw it; $endpoint's when null. Not asked of an API key, whose caller sends If-Match
     * @return array{endpoint: WebhookEndpoint, secret: string|null} the secret only when the endpoint was just created
     *
     * @throws EditLockLostException when someone else has changed the endpoint since the person saw it
     */
    public function handle(
        Company $company,
        array $data,
        ?WebhookEndpoint $endpoint = null,
        ?User $actor = null,
        ?CompanyApiKey $apiKey = null,
        ?CheckedWebhookAddress $address = null,
        ?int $seenVersion = null,
    ): array {
        $creating = $endpoint === null || ! $endpoint->exists;

        if (array_key_exists('url', $data) || $creating) {
            $typed = (string) ($data['url'] ?? '');

            $data['url'] = ($address?->typed === $typed ? $address : CheckedWebhookAddress::check($this->guard, $typed))->url();
        }

        if (array_key_exists('events', $data)) {
            $this->checkEvents($data['events']);
        }

        return $creating
            ? $this->create($company, $data, $actor, $apiKey)
            : [
                'endpoint' => $this->update($company, $endpoint, $data, $actor, $apiKey, $apiKey === null ? $seenVersion ?? (int) $endpoint->row_version : null),
                'secret' => null,
            ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{endpoint: WebhookEndpoint, secret: string}
     */
    private function create(Company $company, array $data, ?User $actor, ?CompanyApiKey $apiKey): array
    {
        // An API key isn't a person at a keyboard: only the organization's side
        // of the rule (its owner's two-factor) can be asked of it.
        $this->gate->ensure(SensitiveFeature::Api, $company, $apiKey === null ? $actor : null);

        $limit = max(1, (int) config('webhooks.max_endpoints', 10));
        $secret = WebhookEndpoint::newSecret();

        $endpoint = DB::transaction(function () use ($company, $data, $actor, $apiKey, $limit, $secret): WebhookEndpoint {
            $existing = WebhookEndpoint::query()->withoutGlobalScopes()->where('company_id', $company->id)->count();

            if ($existing >= $limit) {
                throw ValidationException::withMessages([
                    'url' => [__('This organization already has :count webhook endpoints, the most it can have. Delete one you no longer use first.', ['count' => $limit])],
                ]);
            }

            $endpoint = new WebhookEndpoint([
                'url' => $data['url'],
                'description' => self::description($data['description'] ?? null),
                'events' => WebhookEvents::normalise($data['events'] ?? null),
            ]);

            $endpoint->forceFill([
                'company_id' => $company->id,
                'created_by_user_id' => $actor?->id,
                'created_by_api_key_id' => $apiKey?->id,
                'updated_by_user_id' => $actor?->id,
                'updated_by_api_key_id' => $apiKey?->id,
                'secret' => $secret,
                'status' => ($data['status'] ?? null) === WebhookEndpointStatus::Paused->value
                    ? WebhookEndpointStatus::Paused
                    : WebhookEndpointStatus::Active,
            ])->save();

            return $endpoint;
        });

        WebhookEndpointLog::record(SecurityEvent::WebhookEndpointCreated, $endpoint, $actor, $apiKey, ['events' => $endpoint->events]);

        return ['endpoint' => $endpoint, 'secret' => $secret];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  int|null  $seenVersion  refuse if the endpoint has moved on from this version; null not to ask
     */
    private function update(Company $company, WebhookEndpoint $seen, array $data, ?User $actor, ?CompanyApiKey $apiKey, ?int $seenVersion): WebhookEndpoint
    {
        $before = null;
        $changed = [];

        $endpoint = DB::transaction(function () use ($company, $seen, $data, $actor, $apiKey, $seenVersion, &$before, &$changed): WebhookEndpoint {
            $endpoint = WebhookEndpoint::query()->withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->lockForUpdate()
                ->find($seen->id);

            if ($endpoint === null || ($seenVersion !== null && (int) $endpoint->row_version !== $seenVersion)) {
                throw EditLockLostException::changed(__('webhook endpoint'));
            }

            $before = $endpoint->status;
            $this->fill($endpoint, $data);
            $changed = array_values(array_diff(array_keys($endpoint->getDirty()), self::BOOKKEEPING));

            if ($changed === []) {
                return $endpoint;
            }

            $takesOver = $endpoint->isDirty('url')
                || ($endpoint->isDirty('status') && $endpoint->isActive())
                || ($endpoint->isDirty('events') && ! WebhookEvents::covers($endpoint->getOriginal('events') ?? [], $endpoint->events));

            if ($takesOver) {
                $this->gate->ensure(SensitiveFeature::Api, $company, $apiKey === null ? $actor : null);
            }

            $endpoint->updated_by_user_id = $actor?->id;
            $endpoint->updated_by_api_key_id = $apiKey?->id;
            $endpoint->save();

            if ($before === WebhookEndpointStatus::Active && ! $endpoint->isActive()) {
                $this->deliveries->cancelPending($endpoint, Locales::storedReason(fn (): string => __('The endpoint was paused before this could be sent.')));
            }

            if ($takesOver) {
                $this->handOver($endpoint, $actor, $apiKey);
            }

            return $endpoint;
        });

        if ($changed !== []) {
            WebhookEndpointLog::record(SecurityEvent::WebhookEndpointUpdated, $endpoint, $actor, $apiKey, [
                'changed' => $changed,
                ...($endpoint->status !== $before ? ['status_from' => $before->value, 'status_to' => $endpoint->status->value] : []),
            ]);
        }

        return $endpoint;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fill(WebhookEndpoint $endpoint, array $data): void
    {
        if (array_key_exists('url', $data)) {
            $endpoint->url = $data['url'];
        }

        if (array_key_exists('description', $data)) {
            $endpoint->description = self::description($data['description']);
        }

        if (array_key_exists('events', $data)) {
            $endpoint->events = WebhookEvents::normalise($data['events']);
        }

        $status = WebhookEndpointStatus::tryFrom((string) ($data['status'] ?? ''));

        // A person sets Active or Paused; only a run of failures sets Disabled.
        if ($status !== null && $status !== WebhookEndpointStatus::Disabled && $status !== $endpoint->status) {
            $endpoint->status = $status;
            $endpoint->disabled_at = null;
            $endpoint->paused_reason = null;
        }

        // Back on, parked, or somewhere else: whichever it is, the run of
        // failures is over, and so is any hold on it.
        if ($endpoint->isDirty(['status', 'url'])) {
            $endpoint->forgetFailures();
        }
    }

    /**
     * Make the endpoint answer to whoever has just pointed it somewhere, added
     * events to it or turned it on, and drop what was queued while it answered to
     * someone else: the events were picked by what that person may read, and
     * they may have chosen to whom they went.
     *
     * Both columns are written whatever the model thinks has changed. Who an
     * endpoint answers to is what keeps it from being sent more than they may
     * read, so it must never be left over from a copy that was out of date.
     */
    private function handOver(WebhookEndpoint $endpoint, ?User $actor, ?CompanyApiKey $apiKey): void
    {
        $owner = ['created_by_user_id' => $actor?->id, 'created_by_api_key_id' => $apiKey?->id];
        $changesHands = $endpoint->created_by_user_id !== $owner['created_by_user_id']
            || $endpoint->created_by_api_key_id !== $owner['created_by_api_key_id'];

        WebhookEndpoint::query()->withoutGlobalScopes()->whereKey($endpoint->id)->toBase()->update($owner);
        $endpoint->forceFill($owner)->syncOriginalAttributes(array_keys($owner));

        if ($changesHands) {
            $this->deliveries->cancelPending($endpoint, Locales::storedReason(fn (): string => __('The endpoint passed to someone else before this could be sent.')));
        }
    }

    private function checkEvents(mixed $events): void
    {
        $unknown = array_values(array_filter(
            is_array($events) ? $events : [$events],
            fn (mixed $event): bool => ! WebhookEvents::isSubscribable($event),
        ));

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'events' => [__(':event is not an event. Use *, a resource with .* (invoices.*), or one event (invoices.updated).', [
                    'event' => is_scalar($unknown[0]) ? (string) $unknown[0] : '?',
                ])],
            ]);
        }
    }

    private static function description(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 255);
    }
}
