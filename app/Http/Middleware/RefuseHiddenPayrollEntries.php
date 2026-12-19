<?php

namespace App\Http\Middleware;

use App\Models\JournalEntry;
use App\Support\Access\ApiViewer;
use App\Support\Access\PayrollDetail;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses (403) an /api/v1 request that names a payroll journal entry its key
 * can't see into (PayrollDetail), as the web app's entry page does: to read
 * it, and to change, post, void or delete it, before anything about the entry
 * reaches a validation, conflict or blocker message.
 *
 * On the whole v1 group, so a route added later that binds a journal entry is
 * covered without asking. Runs after route-model binding (it is not in the
 * middleware priority list, so it keeps its place after SubstituteBindings)
 * and after EnsureApiPermission has bound what the key may see.
 */
class RefuseHiddenPayrollEntries
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        foreach ($request->route()?->parameters() ?? [] as $parameter) {
            abort_if(
                $parameter instanceof JournalEntry && PayrollDetail::hidesEntry($parameter, ApiViewer::permissions()),
                Response::HTTP_FORBIDDEN,
                __('This is a payroll entry, and the person who created this API key can\'t open pay runs in the organization.'),
            );
        }

        return $next($request);
    }
}
