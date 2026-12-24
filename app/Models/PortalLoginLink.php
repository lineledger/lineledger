<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Enums\PortalAudience;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A one-time, hashed magic-link token granting a contact access to one of
 * the portals. The plaintext token is emailed to them and never stored; only
 * its SHA-256 hash is persisted so a leaked database row cannot be replayed.
 */
#[Fillable([
    'company_id', 'contact_id', 'token_hash', 'expires_at', 'used_at', 'intended_path', 'audience',
])]
class PortalLoginLink extends Model
{
    use BelongsToCompany;

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * Whether this link can still be exchanged for a session: never used and not
     * yet expired.
     */
    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }

    /**
     * Whether this link signs in to the given portal. One issued before the
     * portal was recorded signs in to the customer portal only.
     */
    public function isFor(PortalAudience $audience): bool
    {
        return ($this->audience ?? PortalAudience::Customer) === $audience;
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audience' => PortalAudience::class,
            'expires_at' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
        ];
    }
}
