<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone asking to join an organization. It grants nothing: they become a
 * member only when it is approved, which also deletes it. Asked by people who
 * belong to no organization yet, so like {@see CompanyInvitation} it has no
 * company scope: name the company in every query.
 *
 * @property int $company_id
 * @property int $user_id
 * @property CarbonInterface|null $declined_at
 * @property int|null $declined_by_user_id
 */
#[Fillable(['company_id', 'user_id', 'declined_at', 'declined_by_user_id'])]
class CompanyJoinRequest extends Model
{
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
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isDeclined(): bool
    {
        return $this->declined_at !== null;
    }

    /**
     * Requests still waiting for an answer.
     *
     * @param  Builder<CompanyJoinRequest>  $query
     * @return Builder<CompanyJoinRequest>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('declined_at');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['declined_at' => 'datetime'];
    }
}
