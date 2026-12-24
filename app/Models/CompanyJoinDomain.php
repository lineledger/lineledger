<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An email domain whose people may ask to join an organization. Read for people
 * who belong to no organization yet, so like {@see CompanyInvitation} it has no
 * company scope: name the company in every query.
 *
 * @property int $company_id
 * @property string $domain normalized (App\Support\Mail\EmailDomain), without the @
 */
#[Fillable(['company_id', 'domain'])]
class CompanyJoinDomain extends Model
{
    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
