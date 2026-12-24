<?php

namespace App\Actions\Portal;

use App\Enums\PortalAudience;
use App\Models\Company;
use App\Models\Contact;
use App\Models\PortalLoginLink;
use App\Support\Http\CanonicalUrl;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Creates a one-time, hashed magic-link token for one of the portals (the
 * customer one unless told otherwise) and returns the URL the contact clicks. Shared by passwordless login and by sending a
 * specific document (e.g. an invoice), where an optional intended path deep-links
 * the customer past the dashboard after sign-in.
 */
final class IssuePortalLoginToken
{
    /**
     * Minutes a freshly issued link remains valid.
     */
    public const TTL_MINUTES = 15;

    public function handle(
        Company $company,
        Contact $contact,
        ?string $intendedPath = null,
        PortalAudience $audience = PortalAudience::Customer,
    ): string {
        $token = Str::random(48);

        PortalLoginLink::create([
            'company_id' => $company->id,
            'contact_id' => $contact->id,
            'token_hash' => PortalLoginLink::hashToken($token),
            'expires_at' => CarbonImmutable::now()->addMinutes(self::TTL_MINUTES),
            'intended_path' => $intendedPath,
            'audience' => $audience,
        ]);

        // The link signs in to the portal it was issued for and no other: each
        // sign-in endpoint refuses the other's. Built on APP_URL,
        // not the request's host: the link is emailed and carries the token.
        return CanonicalUrl::route($audience->consumeRoute(), [
            'company' => $company->slug,
            'token' => $token,
        ]);
    }
}
