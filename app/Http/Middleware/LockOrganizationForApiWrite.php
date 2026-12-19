<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Support\Api\OrganizationWriteLock;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every API request that writes does so one at a time per organization: the
 * transactions it opens begin with the organization's lock for them ({@see
 * OrganizationWriteLock}). Holds no lock itself and opens no transaction, so
 * what must stay outside one (the edit lock, claiming an Idempotency-Key) does.
 * Reads pass straight through.
 */
class LockOrganizationForApiWrite
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $company = app()->bound('current_company') ? app('current_company') : null;

        if ($request->isMethodSafe() || ! $company instanceof Company) {
            return $next($request);
        }

        return OrganizationWriteLock::during((int) $company->id, $request, fn (): Response => $next($request));
    }
}
