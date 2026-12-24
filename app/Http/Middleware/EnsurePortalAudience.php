<?php

namespace App\Http\Middleware;

use App\Enums\JurisdictionCapability;
use App\Enums\PortalAudience;
use App\Models\Company;
use App\Models\Contact;
use App\Support\Portal\PortalSession;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Audience gate for the two external portals, both of which authenticate a
 * Contact on the shared `customer` guard. It runs *after* auth:customer and
 * asserts the signed-in contact actually belongs to the requested audience:
 *
 *   portal.audience:customer  → $contact->is_customer
 *   portal.audience:employee  → $contact->is_employee  (+ company supports payroll)
 *
 * It then checks the sign-in itself ({@see PortalSession}): the employee portal
 * needs one made there, and a sign-in lasts only while the contact keeps the
 * email address it was made with. Otherwise the visitor is asked to sign in.
 */
class EnsurePortalAudience
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $audience = 'customer'): Response
    {
        $contact = Auth::guard('customer')->user();

        abort_if(! $contact instanceof Contact, 403);

        // Active-status is gated at link issuance (the eligibility scopes), matching
        // the customer portal — the per-request gate here is purely the audience.
        $portal = PortalAudience::tryFrom($audience);

        abort_unless($portal !== null && $contact->belongsToPortal($portal), 403);

        // The employee portal exposes payroll artifacts, so it exists only for a
        // company whose jurisdiction supports payroll (a US company has none).
        if ($portal === PortalAudience::Employee) {
            $company = app('current_company');

            abort_unless(
                $company instanceof Company && $company->supports(JurisdictionCapability::Payroll),
                404,
            );
        }

        if (! PortalSession::opens($contact, $portal)) {
            throw new AuthenticationException(
                guards: ['customer'],
                redirectTo: route($portal->loginRoute(), ['company' => app('current_company')->slug]),
            );
        }

        return $next($request);
    }
}
