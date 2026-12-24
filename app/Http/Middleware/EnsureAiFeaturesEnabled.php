<?php

namespace App\Http\Middleware;

use App\Models\Company;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses an MCP request for an organization that has turned AI features off
 * (Company::aiFeaturesEnabled(), the switch on the organization settings
 * page). An assistant connected over MCP is AI reading or writing the books,
 * so the switch covers both servers and both ways of connecting.
 *
 * Runs after the middleware that binds `current_company` (`auth.api_key`, or
 * `auth:api` + `mcp.company`), so it must be listed after them on the route.
 * The API key or OAuth connection itself is left alone: turning the switch
 * back on restores access. `/api/v1` shares `auth.api_key` but is not an AI
 * feature and does not use this.
 */
class EnsureAiFeaturesEnabled
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $company = app()->bound('current_company') ? app('current_company') : null;

        abort_unless(
            $company instanceof Company && $company->aiFeaturesEnabled(),
            403,
            __('AI features are turned off for this organization, so AI assistants cannot connect to it. An owner can turn them back on in the organization settings.'),
        );

        return $next($request);
    }
}
