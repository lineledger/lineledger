<?php

namespace App\Models;

use App\Enums\CompanyRole;
use Database\Factories\CompanyInvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property CompanyRole $role
 * @property list<string>|null $sections section values, for the Custom role only
 */
#[Fillable(['company_id', 'email', 'role', 'sections', 'invited_by', 'expires_at', 'accepted_at'])]
class CompanyInvitation extends Model
{
    /** @use HasFactory<CompanyInvitationFactory> */
    use HasFactory;

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (CompanyInvitation $invitation) {
            if (empty($invitation->code)) {
                $invitation->code = Str::random(64);
            }
        });
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function isAccepted(): bool
    {
        return $this->accepted_at !== null;
    }

    public function isPending(): bool
    {
        return $this->accepted_at === null && ! $this->isExpired();
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Invitations that can still be accepted: not accepted, not expired, and for
     * an organization that still exists (deleting an organization keeps its
     * invitation rows, see DeleteCompany).
     *
     * @param  Builder<CompanyInvitation>  $query
     * @return Builder<CompanyInvitation>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query
            ->whereNull('accepted_at')
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->whereHas('company');
    }

    /**
     * Invitations sent to this address, whatever its case.
     *
     * @param  Builder<CompanyInvitation>  $query
     * @return Builder<CompanyInvitation>
     */
    public function scopeForEmail(Builder $query, string $email): Builder
    {
        return $query->whereRaw('LOWER(email) = ?', [Str::lower($email)]);
    }

    /**
     * Who invited whom, for the screens an invited person sees: ":inviterName
     * invited you to join :companyName". No closing period: it is a heading,
     * and an organization's name often ends in one ("Demo Company Inc.").
     */
    public function headline(): string
    {
        $companyName = (string) $this->company?->name;

        return $this->inviter !== null
            ? __(':inviterName invited you to join :companyName', ['inviterName' => $this->inviter->name, 'companyName' => $companyName])
            : __("You've been invited to join :companyName", ['companyName' => $companyName]);
    }

    /**
     * The pending invitation a link or query string names, if there is one.
     */
    public static function findPendingByCode(mixed $code): ?self
    {
        if ($code instanceof self) {
            $code = $code->code;
        }

        if (! is_string($code) || $code === '') {
            return null;
        }

        return self::query()->pending()->where('code', $code)->with(['company', 'inviter'])->first();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => CompanyRole::class,
            'sections' => 'array',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'code';
    }
}
