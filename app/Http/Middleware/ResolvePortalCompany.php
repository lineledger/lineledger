<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Models\Contact;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds the current company for the customer payment portal from the {company}
 * slug in the URL. Unlike EnsureCompanyMembership this performs NO membership
 * check — the portal is for external customers, not staff. Binding happens here,
 * before the customer guard resolves a Contact from the session, so the Contact's
 * global CompanyScope confines the lookup to this company (a session carrying a
 * contact id from another tenant resolves to null).
 *
 * The pages are public, so a portal nobody can sign in to (an organization with
 * no customer, or no employee, who has an address on file) answers as one that
 * doesn't exist: otherwise any organization's name is a guess away. The page an
 * estimate email links to needs no sign-in and answers 404 for a token that
 * isn't one, so it opens either way: the address may have been typed by hand.
 */
class ResolvePortalCompany
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $company = $this->company($request);

        abort_if($company === null, 404);

        app()->instance('current_company', $company);

        abort_unless($this->isOpen($request, $company), 404);

        URL::defaults(['company' => $company->slug]);

        return $next($request);
    }

    protected function isOpen(Request $request, Company $company): bool
    {
        if ($request->routeIs('portal.estimates.*')) {
            return true;
        }

        $contacts = Contact::query()->where('company_id', $company->id);

        // Somebody could sign in, or is already.
        return ($request->routeIs('employee-portal.*') ? $contacts->employeePortalEligible() : $contacts->portalEligible())->exists()
            || Auth::guard('customer')->check();
    }

    protected function company(Request $request): ?Company
    {
        $company = $request->route('company');

        if ($company instanceof Company) {
            return $company;
        }

        if (is_string($company)) {
            return Company::where('slug', $company)->first();
        }

        return null;
    }
}
