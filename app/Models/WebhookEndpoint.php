<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\HasRowVersion;
use App\Concerns\RecordsApiTombstones;
use App\Enums\WebhookEndpointStatus;
use App\Services\Webhooks\WebhookEventRecorder;
use App\Support\Webhooks\WebhookEvents;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

/**
 * An address an organization asked to be called when its records change, with
 * the secret that signs each call and the events it subscribed to.
 *
 * It is an API resource (`/api/v1/webhook-endpoints`), so it carries a
 * row_version and leaves a deletion tombstone like the others, but it never
 * produces webhook events about itself ({@see WebhookEvents::SILENT}).
 *
 * created_by_* is who set it up: the member, and the API key when one did, who
 * made it or has since pointed it at another address, added events to it or
 * turned it back on. They answer for it: it is sent only events they may read,
 * and it is paused when they lose their access or the key is revoked.
 * updated_by_* is who last changed anything about it.
 *
 * Over the API a key reaches only the endpoints it registered itself
 * ({@see self::scopeRegisteredBy()}); Settings → Webhooks shows them all.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $created_by_user_id
 * @property int|null $created_by_api_key_id
 * @property int|null $updated_by_user_id
 * @property int|null $updated_by_api_key_id
 * @property string $url
 * @property string|null $description
 * @property string $secret
 * @property list<string> $events
 * @property WebhookEndpointStatus $status
 * @property string|null $paused_reason
 * @property int $consecutive_failures
 * @property CarbonInterface|null $failing_since
 * @property int $unanswered_attempts
 * @property CarbonInterface|null $held_until
 * @property CarbonInterface|null $last_success_at
 * @property CarbonInterface|null $last_failure_at
 * @property string|null $last_failure_reason
 * @property CarbonInterface|null $disabled_at
 */
#[Fillable(['company_id', 'url', 'description', 'events'])]
class WebhookEndpoint extends Model
{
    use BelongsToCompany, HasRowVersion, RecordsApiTombstones;

    public const string SECRET_PREFIX = 'whsec_';

    /**
     * @var list<string>
     */
    protected $hidden = ['secret'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'active',
        'consecutive_failures' => 0,
        'unanswered_attempts' => 0,
    ];

    protected static function booted(): void
    {
        // Whether an organization has an active endpoint is remembered for the
        // rest of the request (WebhookEventRecorder); any change here resets it.
        static::saved(fn (self $endpoint) => WebhookEventRecorder::forget((int) $endpoint->company_id));
        static::deleted(fn (self $endpoint) => WebhookEventRecorder::forget((int) $endpoint->company_id));
    }

    /**
     * A new signing secret. Shown to the person once; stored encrypted.
     */
    public static function newSecret(): string
    {
        return self::SECRET_PREFIX.Str::random(40);
    }

    /**
     * Delivery results are bookkeeping, not a change to the endpoint: they
     * don't move its version. A change of status does.
     *
     * @return list<string>
     */
    public function rowVersionIgnores(): array
    {
        return [
            'consecutive_failures', 'failing_since', 'last_success_at', 'last_failure_at', 'last_failure_reason',
            'unanswered_attempts', 'held_until',
        ];
    }

    /**
     * The endpoints an API key may reach: the ones it registered. An endpoint
     * names where another app listens and holds the secret that app trusts, so
     * one app's key neither sees nor changes another's.
     *
     * @param  Builder<self>  $query
     */
    public function scopeRegisteredBy(Builder $query, CompanyApiKey $key): void
    {
        $query->where($this->qualifyColumn('created_by_api_key_id'), $key->id);
    }

    /**
     * {webhookEndpoint} in an API route finds only the calling key's own, so
     * any other is a 404 before a middleware or controller has seen it.
     *
     * @param  Model|Builder<self>|Relation<self, Model, mixed>  $query
     * @param  mixed  $value
     * @param  string|null  $field
     * @return Builder<self>|Relation<self, Model, mixed>
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $query = parent::resolveRouteBindingQuery($query, $value, $field);
        $key = app()->bound('current_api_key') ? app('current_api_key') : null;

        return $key instanceof CompanyApiKey ? $query->where($this->qualifyColumn('created_by_api_key_id'), $key->id) : $query;
    }

    /**
     * Nothing is sent to it for now: the last attempts got no answer at all.
     */
    public function isHeld(): bool
    {
        return $this->held_until !== null && $this->held_until->isFuture();
    }

    /**
     * Back to a clean slate, as a new address, a pause or turning it on is:
     * the run of failures, and any hold on it, is over.
     */
    public function forgetFailures(): void
    {
        $this->consecutive_failures = 0;
        $this->failing_since = null;
        $this->unanswered_attempts = 0;
        $this->held_until = null;
    }

    public function isActive(): bool
    {
        return $this->status === WebhookEndpointStatus::Active;
    }

    public function subscribesTo(string $type): bool
    {
        return WebhookEvents::matches($this->events ?? [], $type);
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'events' => 'array',
            'status' => WebhookEndpointStatus::class,
            'consecutive_failures' => 'integer',
            'failing_since' => 'datetime',
            'unanswered_attempts' => 'integer',
            'held_until' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }
}
