<?php

namespace App\Http\Middleware;

use App\Models\CompanyApiKey;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces a `{domain}:{action}` ability on the authenticated API key. Used as a
 * route-parameter middleware, e.g. `->middleware('api.ability:sales:write')`.
 * Runs after `auth.api_key`, which binds `current_api_key`.
 */
class EnsureApiAbility
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $key = app()->bound('current_api_key') ? app('current_api_key') : null;

        if (! $key instanceof CompanyApiKey || ! self::permits($key, $ability)) {
            return ProblemResponse::make(
                ProblemType::InsufficientScope,
                'This API key is not permitted to perform the "'.implode('" or "', explode('|', $ability)).'" action.',
                request: $request,
            );
        }

        return $next($request);
    }

    /**
     * Whether the key's scopes meet the ability a route names. `a|b` accepts
     * either: a report takes reports:read or the ability of the MCP tool that
     * answers the same question. ApiKeyAccess asks the same question for
     * GET /me, so the two can't disagree.
     */
    public static function permits(CompanyApiKey $key, string $ability): bool
    {
        return array_any(explode('|', $ability), fn (string $one): bool => $key->hasAbility($one));
    }
}
