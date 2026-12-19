<?php

namespace App\Models;

use App\Actions\Connect\ApproveConnectRequest;
use App\Actions\Connect\ExchangeConnectCode;
use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A connection a member approved on the connect screen, waiting for the app to
 * swap its one-time code for an API key ({@see ApproveConnectRequest},
 * {@see ExchangeConnectCode}). Only the code's SHA-256 is kept. Everything the
 * key will carry was fixed when the member approved: nothing here comes from
 * the exchange request.
 *
 * @property int $id
 * @property int $company_id
 * @property int $user_id
 * @property string $code_hash
 * @property string $code_challenge
 * @property string $redirect_uri
 * @property string $app_name
 * @property array<int, string> $abilities
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property int|null $company_api_key_id
 */
class ApiConnectCode extends Model
{
    use BelongsToCompany;

    /** How long an approved code can be swapped for its key. */
    public const int TTL_MINUTES = 10;

    protected $guarded = ['id'];

    /**
     * @var list<string>
     */
    protected $hidden = ['code_hash', 'code_challenge'];

    public static function hashFor(#[\SensitiveParameter] string $code): string
    {
        return hash('sha256', $code);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'abilities' => 'array',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }
}
