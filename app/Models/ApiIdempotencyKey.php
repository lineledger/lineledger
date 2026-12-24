<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Http\Middleware\HandleIdempotencyKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An Idempotency-Key an API key sent on a POST, and what came of it
 * ({@see HandleIdempotencyKey}). `status` is
 * `in_progress` from the claim until the response is stored (`completed`).
 * `committed_at` is stamped inside the write's own transaction, so a claim
 * left in progress without it means the write rolled back.
 *
 * @property int $id
 * @property int $company_api_key_id
 * @property string $key
 * @property string $fingerprint
 * @property string $status
 * @property int|null $response_status
 * @property array<string, string>|null $response_headers
 * @property string|null $response_body
 * @property Carbon|null $committed_at
 * @property Carbon $expires_at
 * @property Carbon $created_at
 */
class ApiIdempotencyKey extends Model
{
    use BelongsToCompany;

    public const string IN_PROGRESS = 'in_progress';

    public const string COMPLETED = 'completed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'response_headers' => 'array',
            'committed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }
}
