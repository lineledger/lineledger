<?php

namespace App\Models;

use App\Services\Sso\SsoSessions;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One login through the identity provider, for as long as it lasts. Its row
 * going is what ends it: see {@see SsoSessions}.
 *
 * @property int $user_id
 * @property string $reference_hash
 * @property string $issuer
 * @property string $identity_hash
 * @property string|null $sid_hash
 * @property string $id_token
 * @property CarbonInterface $last_seen_at
 */
#[Fillable(['reference_hash', 'user_id', 'issuer', 'identity_hash', 'sid_hash', 'id_token', 'last_seen_at'])]
#[Hidden(['id_token'])]
class SsoSession extends Model
{
    /**
     * The provider's session ID means something only together with its issuer.
     */
    public static function sidHashFor(string $issuer, string $sid): string
    {
        return hash('sha256', json_encode([$issuer, $sid], JSON_THROW_ON_ERROR));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'id_token' => 'encrypted',
            'last_seen_at' => 'datetime',
        ];
    }
}
