<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

class SetCompanyUrlDefaults
{
    /**
     * Seed URL defaults from the user's most-recently-used company so that
     * named routes resolving outside a /{company}/... URL still work.
     * Within a /{company}/... URL the EnsureCompanyMembership middleware
     * overrides this with the route-bound company.
     *
     * Someone whose most-recently-used company is gone (deleted, or none was
     * ever set) gets another of theirs. Pages outside a company, such as the
     * documentation and a person's own settings, show the sidebar too, and
     * every link in it needs one.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');

        if ($currentCompany = $user?->currentCompany) {
            URL::defaults(['company' => $currentCompany->slug]);
        } elseif ($fallback = $user?->fallbackCompany()) {
            $user->switchCompany($fallback);
        }

        return $next($request);
    }
}
