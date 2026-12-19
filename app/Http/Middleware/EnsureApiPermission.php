<?php

namespace App\Http\Middleware;

use App\Contracts\CompanyAccess;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Services\Access\PermissionResolver;
use App\Support\Access\ApiRoutePermissionMap;
use App\Support\Access\ApiViewer;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Caps an API key at what the person who created it may do in the company,
 * in the same activity terms as the web app (ApiRoutePermissionMap): a key
 * minted by someone who can't delete invoices can't delete them over the API
 * either, whatever scopes the key carries, and a key stops working the moment
 * its creator loses the permission.
 *
 * Runs after `auth.api_key` and `api.ability` (the key's own scopes) and
 * before route-model binding. Keys made with no creator (before creators were
 * recorded, or from the console) keep their scopes as the only limit, except
 * that in a read-only organization every key, like every member, can only
 * read. A key whose creator has since deleted their account can do nothing
 * except ask GET /me, which needs nothing and tells it so.
 */
class EnsureApiPermission
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        app()->forgetInstance(ApiViewer::BINDING);

        $requirements = ApiRoutePermissionMap::for($request->route()?->getName());

        $key = app()->bound('current_api_key') ? app('current_api_key') : null;
        $company = app()->bound('current_company') ? app('current_company') : null;

        if ($requirements === null || ! $key instanceof CompanyApiKey || ! $company instanceof Company) {
            return $next($request);
        }

        $permissions = app(PermissionResolver::class)->forApiKey($key, $company);

        if ($permissions === null) {
            return $next($request);
        }

        // What the key may see, for responses that carry figures its creator
        // might not be allowed (an account's balance): ApiViewer reads it.
        app()->instance(ApiViewer::BINDING, $permissions);

        foreach ($requirements as $anyOf) {
            if (! $permissions->allowsAny($anyOf)) {
                return app(CompanyAccess::class)->isReadOnly($company)
                    ? ProblemResponse::make(ProblemType::OrganizationReadOnly, 'This organization is read-only: its API keys can only read.', request: $request)
                    : ProblemResponse::make(ProblemType::InsufficientPermission, 'The person who created this API key may not do this in the organization: '
                        .implode(' or ', array_map('strval', $anyOf)).'.', request: $request);
            }
        }

        return $next($request);
    }
}
