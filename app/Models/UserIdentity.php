<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who a LineLedger account is at the installation's identity provider. Found
 * only by {@see self::hashFor()}, never by email address or the raw subject.
 *
 * @property int $user_id
 * @property string $issuer
 * @property string $client_id
 * @property string $subject
 * @property string $identity_hash
 * @property CarbonInterface|null $last_login_at
 */
#[Fillable(['user_id', 'issuer', 'client_id', 'subject', 'identity_hash', 'last_login_at'])]
class UserIdentity extends Model
{
    /**
     * The client belongs in the key because a provider may give each
     * application its own subject for the same person (Microsoft Entra does).
     */
    public static function hashFor(string $issuer, string $clientId, string $subject): string
    {
        return hash('sha256', json_encode([$issuer, $clientId, $subject], JSON_THROW_ON_ERROR));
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
            'last_login_at' => 'datetime',
        ];
    }
}
