<?php

namespace App\Support\Access;

use App\Enums\PermissionAction;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Services\Access\PermissionResolver;

/**
 * The API resources someone may read in an organization, by name
 * (`invoices`, `customers`, …). One rule for everything that reports on
 * records without serving them: the deletions feed, which webhook events an
 * endpoint is sent, and who sees which rows of a webhook delivery log. None
 * of them may tell a reader about a record the API itself would refuse them.
 */
final class ApiReadableResources
{
    /**
     * What an API key may read: its own scopes, capped by what the person who
     * created it may view (EnsureApiPermission's rule).
     *
     * @return list<string>
     */
    public static function forKey(CompanyApiKey $key, Company $company): array
    {
        $permissions = app(PermissionResolver::class)->forApiKey($key, $company);

        $readable = [];

        foreach (ApiRoutePermissionMap::RESOURCES as $resource => $activity) {
            if ($key->hasAbility("{$resource}:read") && ($permissions === null || $permissions->allows($activity, PermissionAction::View))) {
                $readable[] = $resource;
            }
        }

        return $readable;
    }

    /**
     * What a member may read in the web app: View on the resource's activity.
     * Nothing for someone who isn't a member.
     *
     * @return list<string>
     */
    public static function forUser(User $user, Company $company): array
    {
        $permissions = $user->permissions($company);

        $readable = [];

        foreach (ApiRoutePermissionMap::RESOURCES as $resource => $activity) {
            if ($permissions->allows($activity, PermissionAction::View)) {
                $readable[] = $resource;
            }
        }

        return $readable;
    }
}
