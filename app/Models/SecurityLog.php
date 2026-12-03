<?php

namespace App\Models;

use App\Enums\SecurityEvent;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property SecurityEvent $event
 * @property array<string, mixed>|null $metadata Decoded JSON detail for the event.
 */
#[Fillable([
    'recorded_at',
    'user_id',
    'attempted_email',
    'company_id',
    'event',
    'ip_address',
    'user_agent',
    'metadata',
])]
class SecurityLog extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('SecurityLog rows are immutable.');
        });

        static::deleting(function (): void {
            throw new \LogicException('SecurityLog rows are immutable.');
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Metadata an organization's own log doesn't show: the platform operator's
     * identity and reasons, and another organization's slug.
     */
    private const PRIVATE_METADATA = ['actor', 'reason', 'from_company_slug', 'ip'];

    /**
     * The rows an organization's audit log may show: filed under it, and not
     * the platform operator's.
     *
     * @param  Builder<SecurityLog>  $query
     */
    public function scopeForOrganization(Builder $query, Company $company): void
    {
        $query->where('company_id', $company->id)
            ->whereNotIn('event', array_values(array_map(
                fn (SecurityEvent $event): string => $event->value,
                array_filter(SecurityEvent::cases(), fn (SecurityEvent $event): bool => $event->isPlatform()),
            )));
    }

    /**
     * Whether a row filed under the company is really about it. Rows can't be
     * changed, and older ones were filed under whichever organization the
     * person opened last: one about another organization names it in its
     * metadata, and an account event of someone in several belongs to none.
     */
    public function concerns(Company $company): bool
    {
        $named = $this->metadata['company_id'] ?? null;

        if ($named !== null && (int) $named !== (int) $company->id) {
            return false;
        }

        return ! $this->event->isAccount()
            || $this->user === null
            || Membership::query()->where('user_id', $this->user_id)->where('company_id', '!=', $company->id)->doesntExist();
    }

    /**
     * @return array<string, mixed>
     */
    public function organizationMetadata(): array
    {
        return array_diff_key($this->metadata ?? [], array_flip(self::PRIVATE_METADATA));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
            'metadata' => 'array',
            'event' => SecurityEvent::class,
        ];
    }
}
