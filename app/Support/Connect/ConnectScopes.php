<?php

namespace App\Support\Connect;

use App\Enums\Activity;
use App\Enums\ApiAbility;
use App\Enums\ApiResource;
use App\Enums\PermissionAction;
use App\Support\Access\ApiRoutePermissionMap;
use App\Support\Access\PermissionSet;

/**
 * The scopes a connect link asks for, in the words the API keys page uses,
 * for the consent screen: what each one covers, and where the approver's own
 * role allows less. A key never does more than the person who created it may
 * (EnsureApiPermission), so the screen says so before they approve rather than
 * leaving the app to find out from a 403.
 */
final class ConnectScopes
{
    /** The reports a `reports:read` key can run draw on these activities. */
    private const array REPORT_ACTIVITIES = [
        Activity::ReportsFinancial, Activity::ReportsSales, Activity::ReportsPurchases, Activity::TaxReturns,
    ];

    /**
     * One row per requested scope.
     *
     * `limits` names the resources the role doesn't fully allow, each with
     * `reads` (whether the role can at least read it); it is empty when
     * $permissions is null or the role covers the scope.
     *
     * @param  list<string>  $scopes
     * @return list<array{scope: string, name: string, write: bool, covers: list<string>, limits: list<array{name: string, reads: bool}>}>
     */
    public static function describe(array $scopes, ?PermissionSet $permissions = null): array
    {
        $rows = [];

        foreach ($scopes as $scope) {
            [$name, $action] = array_pad(explode(':', $scope, 2), 2, '');
            $write = $action === 'write';
            $resource = ApiResource::tryFrom($name);
            $resources = $resource !== null ? [$resource] : self::resourcesIn($name);

            $limits = [];

            foreach ($permissions === null ? [] : $resources as $covered) {
                $reads = self::allows($permissions, $covered, false);
                // A write scope on a read-only resource (reports) only reads it.
                $enough = $write && ! $covered->isReadOnly() ? self::allows($permissions, $covered, true) : $reads;

                if (! $enough) {
                    $limits[] = ['name' => $covered->label(), 'reads' => $reads];
                }
            }

            $rows[] = [
                'scope' => $scope,
                'name' => $resource !== null ? $resource->label() : ucfirst($name),
                'write' => $write,
                'covers' => $resource !== null ? [] : array_map(fn (ApiResource $r): string => $r->label(), $resources),
                'limits' => $limits,
            ];
        }

        return $rows;
    }

    /**
     * @return list<ApiResource>
     */
    private static function resourcesIn(string $domain): array
    {
        if (! in_array($domain, array_map(fn (ApiAbility $a): string => $a->domain(), ApiAbility::cases()), true)) {
            return [];
        }

        return array_values(array_filter(ApiResource::cases(), fn (ApiResource $r): bool => $r->domain() === $domain));
    }

    /**
     * Whether the role lets a key read the resource, or (for $write) change
     * it in any way: create, modify or delete.
     */
    private static function allows(PermissionSet $permissions, ApiResource $resource, bool $write): bool
    {
        $activities = $resource === ApiResource::Reports
            ? self::REPORT_ACTIVITIES
            : [ApiRoutePermissionMap::RESOURCES[$resource->value] ?? ApiRoutePermissionMap::READ_ONLY_LISTS[$resource->value]];

        $actions = $write
            ? [PermissionAction::Create, PermissionAction::Modify, PermissionAction::Delete]
            : [PermissionAction::View];

        foreach ($activities as $activity) {
            foreach ($actions as $action) {
                if ($activity->supports($action) && $permissions->allows($activity, $action)) {
                    return true;
                }
            }
        }

        return false;
    }
}
