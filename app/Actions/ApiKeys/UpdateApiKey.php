<?php

namespace App\Actions\ApiKeys;

use App\Actions\Connect\ApproveConnectRequest;
use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes a key's label and scopes in place. The token stays the same, so
 * whoever holds it keeps working with it, under the new scopes.
 *
 * A key acts with the permissions of the person who created it, not of the
 * person editing it. So anyone who may manage API keys can rename one or take
 * scopes away, but letting one do more than it can now is for that person, or
 * an owner of the organization. Clearing the scopes is the widest change of
 * all: a key without any has full access. A key with no recorded creator is
 * nobody's, which leaves the owner.
 *
 * A key an app got through the connect link is never widened, whoever asks.
 * Its scopes are what a person agreed to on the consent screen, with the app's
 * address in front of them and after confirming who they were
 * ({@see ApproveConnectRequest}), and the app's server is the only one that
 * has the key. An app that needs more sends them through the link again.
 *
 * The caller has already checked that $actor may manage API keys here.
 */
final class UpdateApiKey
{
    public function __construct(private readonly SecurityLogRecorder $recorder) {}

    /**
     * @param  array<int, string>  $abilities  empty = full access
     * @return CompanyApiKey|null null when the organization has no such key, or it is revoked or expired
     *
     * @throws ValidationException when the scopes would widen a key $actor may only narrow
     */
    public function handle(Company $company, int $keyId, User $actor, string $label, array $abilities): ?CompanyApiKey
    {
        return DB::transaction(function () use ($company, $keyId, $actor, $label, $abilities): ?CompanyApiKey {
            // Held from the comparison to the save, so scopes someone else is
            // taking away at this moment can't be put back by a stale form.
            $key = CompanyApiKey::query()->withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereKey($keyId)
                ->lockForUpdate()
                ->first();

            if ($key === null || ! $key->isActive()) {
                return null;
            }

            if ($key->isWidenedBy($abilities) && ($reason = self::narrowOnlyReason($key, $company, $actor)) !== null) {
                throw ValidationException::withMessages(['abilities' => $reason]);
            }

            $previousAbilities = $key->abilities;

            $key->forceFill([
                'label' => $label,
                'abilities' => $abilities === [] ? null : array_values(array_unique($abilities)),
            ])->save();

            $this->recorder->record(SecurityEvent::ApiKeyUpdated, $actor, metadata: [
                'company_id' => $company->id,
                'api_key_id' => $key->id,
                'label' => $key->label,
                'previous_abilities' => $previousAbilities,
                'abilities' => $key->abilities,
            ], company: $company);

            return $key;
        });
    }

    /**
     * Why $actor can take scopes away from the key but not add any, or null
     * when they can do both.
     */
    public static function narrowOnlyReason(CompanyApiKey $key, Company $company, User $actor): ?string
    {
        if ($key->connected_app_host !== null) {
            return __('An app got this key through a connect link, so nobody can add to its scopes here, only take some away. If the app needs more, connect it again from the app and approve what it asks for.');
        }

        if ($key->created_by_user_id === $actor->id || $actor->permissions($company)->isOwner()) {
            return null;
        }

        return __('You can take scopes away from this key but not add any. Only the person who created it, or an owner of the organization, can let it do more.');
    }
}
