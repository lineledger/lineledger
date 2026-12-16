<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Enums\EstimateResponse;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One email of an estimate to a customer: who sent it, where to, and what the
 * customer answered through its link.
 *
 * The link's token is emailed and never stored; only its SHA-256 hash is. It
 * opens this one estimate and signs nobody in, so unlike a portal sign-in link
 * ({@see PortalLoginLink}) it works more than once and for as long as the
 * estimate is open ({@see linkExpired()}).
 *
 * @property EstimateResponse|null $response
 * @property CarbonImmutable|null $responded_at
 */
#[Fillable([
    'company_id', 'estimate_id', 'user_id', 'sent_to', 'cc', 'bcc', 'subject', 'token_hash',
    'response', 'responded_at', 'responder_name', 'response_note', 'response_total_cents',
])]
#[Hidden(['token_hash'])]
class EstimateEmail extends Model
{
    use BelongsToCompany;

    /** How long a link works when the estimate has no expiry date. */
    public const LINK_DAYS = 90;

    /**
     * @return BelongsTo<Estimate, $this>
     */
    public function estimate(): BelongsTo
    {
        return $this->belongsTo(Estimate::class);
    }

    /**
     * Who sent it.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The email a link was sent in, for this organization only: the explicit
     * company_id holds even where CompanyScope isn't bound.
     */
    public static function findByToken(Company $company, string $token): ?self
    {
        return self::query()
            ->where('company_id', $company->id)
            ->where('token_hash', self::hashToken($token))
            ->first();
    }

    /**
     * Whether the link has stopped opening the estimate: after the estimate's
     * expiry date as it stands now (so extending the date extends the link),
     * or LINK_DAYS after sending when it has none.
     */
    public function linkExpired(): bool
    {
        $estimate = $this->estimate;

        return $estimate?->expires_on !== null
            ? $estimate->isPastExpiryDate()
            : $this->created_at->copy()->addDays(self::LINK_DAYS)->isPast();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'response' => EstimateResponse::class,
            'responded_at' => 'immutable_datetime',
            'response_total_cents' => 'integer',
        ];
    }
}
