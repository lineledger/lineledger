<?php

namespace App\Actions\Webhooks;

use App\Enums\SecurityEvent;
use App\Enums\SensitiveFeature;
use App\Enums\WebhookEndpointStatus;
use App\Exceptions\Http\OutboundUrlRefused;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookDeliveries;
use App\Support\Http\OutboundUrlGuard;
use App\Support\Security\SensitiveFeatureGate;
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
 * at another address or turning it back on, which come to the same thing.
 * The secret is made here and returned once; it is stored encrypted and never
 * shown again.
 *
 * Whoever makes an endpoint, points it at an address or turns it on answers
 * for it from then on (created_by_*): it is sent only what they may read, and
 * it is paused if they lose their access. Every change also records who made
 * it (updated_by_*).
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
        'consecutive_failures', 'failing_since', 'disabled_at', 'paused_reason',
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
     * @return array{endpoint: WebhookEndpoint, secret: string|null} the secret only when the endpoint was just created
     */
    public function handle(Company $company, array $data, ?WebhookEndpoint $endpoint = null, ?User $actor = null, ?CompanyApiKey $apiKey = null): array
    {
        $creating = $endpoint === null || ! $endpoint->exists;

        if (array_key_exists('url', $data) || $creating) {
            $data['url'] = $this->checkAddress((string) ($data['url'] ?? ''));
        }

        if (array_key_exists('events', $data)) {
            $this->checkEvents($data['events']);
        }

        return $creating
            ? $this->create($company, $data, $actor, $apiKey)
            : ['endpoint' => $this->update($endpoint, $data, $actor, $apiKey), 'secret' => null];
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
     */
    private function update(WebhookEndpoint $endpoint, array $data, ?User $actor, ?CompanyApiKey $apiKey): WebhookEndpoint
    {
        $before = $endpoint->status;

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
        if ($status !== null && $status !== WebhookEndpointStatus::Disabled && $status !== $before) {
            $endpoint->status = $status;
            $endpoint->disabled_at = null;
            $endpoint->paused_reason = null;

            // Back on, or parked: either way the run of failures is over.
            $endpoint->consecutive_failures = 0;
            $endpoint->failing_since = null;
        }

        $changed = array_values(array_diff(array_keys($endpoint->getDirty()), self::BOOKKEEPING));

        if ($changed === []) {
            return $endpoint;
        }

        // A new address, or switching it on, is as good as making a new
        // endpoint: the same two-factor rule, and whoever does it answers for
        // the endpoint from here on.
        if ($endpoint->isDirty('url') || ($endpoint->isDirty('status') && $endpoint->isActive())) {
            $company = Company::query()->findOrFail($endpoint->company_id);

            $this->gate->ensure(SensitiveFeature::Api, $company, $apiKey === null ? $actor : null);

            $endpoint->created_by_user_id = $actor?->id;
            $endpoint->created_by_api_key_id = $apiKey?->id;
        }

        $endpoint->updated_by_user_id = $actor?->id;
        $endpoint->updated_by_api_key_id = $apiKey?->id;

        DB::transaction(function () use ($endpoint, $before): void {
            $endpoint->save();

            if ($before === WebhookEndpointStatus::Active && ! $endpoint->isActive()) {
                $this->deliveries->cancelPending($endpoint, __('The endpoint was paused before this could be sent.'));
            }
        });

        WebhookEndpointLog::record(SecurityEvent::WebhookEndpointUpdated, $endpoint, $actor, $apiKey, [
            'changed' => $changed,
            ...($endpoint->status !== $before ? ['status_from' => $before->value, 'status_to' => $endpoint->status->value] : []),
        ]);

        return $endpoint;
    }

    /**
     * Check the address and return it in the form it is stored and called.
     */
    private function checkAddress(string $url): string
    {
        try {
            return $this->guard->resolve($url)->url;
        } catch (OutboundUrlRefused $refused) {
            throw ValidationException::withMessages(['url' => [$refused->getMessage()]]);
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
