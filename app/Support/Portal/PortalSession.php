<?php

namespace App\Support\Portal;

use App\Enums\PortalAudience;
use App\Models\Contact;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * A contact's sign-in to one of the portals. Alongside the guard's own login it
 * records which portal the contact signed in to and the email address they had,
 * so a customer sign-in doesn't open the employee portal and a session ends
 * once the address it was opened with is no longer the contact's.
 */
final class PortalSession
{
    public const KEY = 'portal_sign_in';

    public static function signIn(Contact $contact, PortalAudience $audience): void
    {
        Auth::guard('customer')->login($contact);

        session()->regenerate();
        session()->put(self::KEY, self::record($contact, $audience));
    }

    /**
     * Whether this browser's sign-in opens the given portal for the contact the
     * guard resolved. One from before the portal was recorded counts as a
     * customer's, and is recorded as such the first time it is used.
     */
    public static function opens(Contact $contact, PortalAudience $audience): bool
    {
        $record = session()->get(self::KEY);

        if ($record === null) {
            if ($audience !== PortalAudience::Customer) {
                return false;
            }

            session()->put(self::KEY, self::record($contact, PortalAudience::Customer));

            return true;
        }

        return is_array($record)
            && ($record['contact_id'] ?? null) === $contact->getKey()
            && ($record['email'] ?? null) === self::addressHash($contact)
            && PortalAudience::tryFrom((string) ($record['audience'] ?? ''))?->opens($audience) === true;
    }

    /**
     * The contact signed in to the given portal, or null when nobody is.
     */
    public static function contact(PortalAudience $audience): ?Contact
    {
        $contact = Auth::guard('customer')->user();

        return $contact instanceof Contact
            && $contact->belongsToPortal($audience)
            && self::opens($contact, $audience) ? $contact : null;
    }

    /**
     * @return array{audience: string, contact_id: int, email: string}
     */
    public static function record(Contact $contact, PortalAudience $audience): array
    {
        return [
            'audience' => $audience->value,
            'contact_id' => $contact->getKey(),
            'email' => self::addressHash($contact),
        ];
    }

    private static function addressHash(Contact $contact): string
    {
        return hash('sha256', Str::lower(trim((string) $contact->email)));
    }
}
