<?php

namespace App\Http\Controllers\Portal;

use App\Enums\PortalAudience;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\PortalLoginLink;
use App\Support\Portal\PortalSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EmployeePortalSessionController extends Controller
{
    /**
     * Exchange a one-time magic-link token for an authenticated employee-portal
     * session. The current company is already bound by the portal.company
     * middleware, so the link (and its contact) are looked up within this company
     * only.
     */
    public function consume(Request $request, Company $company, string $token): RedirectResponse
    {
        $link = PortalLoginLink::query()
            ->where('company_id', $company->id)
            ->where('token_hash', PortalLoginLink::hashToken($token))
            ->first();

        // Only a link issued for this portal signs in to it. A customer link goes
        // to whatever address staff type, so it is refused here even when the
        // contact is an employee too.
        if ($link === null || ! $link->isUsable() || ! $link->isFor(PortalAudience::Employee)
            || ! $link->contact?->is_employee || ! $link->contact->is_active) {
            return redirect()
                ->route('employee-portal.login', ['company' => $company->slug])
                ->withErrors(['email' => __('That sign-in link is invalid or has expired. Please request a new one.')]);
        }

        $link->forceFill(['used_at' => now()])->save();

        PortalSession::signIn($link->contact, PortalAudience::Employee);

        // Deep-link only to a server-generated my-pay path (never user input).
        if ($link->intended_path !== null && str_starts_with($link->intended_path, '/my-pay/'.$company->slug.'/')) {
            return redirect()->to($link->intended_path);
        }

        return redirect()->route('employee-portal.dashboard', ['company' => $company->slug]);
    }

    public function destroy(Request $request, Company $company): RedirectResponse
    {
        Auth::guard('customer')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('employee-portal.login', ['company' => $company->slug]);
    }
}
