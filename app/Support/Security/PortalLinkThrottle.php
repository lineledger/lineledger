<?php

namespace App\Support\Security;

use App\Models\Contact;
use Illuminate\Support\Facades\RateLimiter;

/**
 * How many sign-in links a visitor can have emailed. The sign-in forms are
 * public, so a limit that counts the visitor's address only slows one machine:
 * this one counts the person being written to and their organization, wherever
 * the requests come from. Over it, nothing is sent and the form says what it
 * always says. Links an organization sends itself (with an invoice, a
 * statement or a reminder) are not counted.
 */
final class PortalLinkThrottle
{
    public const PER_CONTACT_PER_HOUR = 3;

    public const PER_COMPANY_PER_HOUR = 60;

    public static function attempt(Contact $contact): bool
    {
        $limits = [
            'portal-link:contact:'.$contact->getKey() => self::PER_CONTACT_PER_HOUR,
            'portal-link:company:'.$contact->company_id => self::PER_COMPANY_PER_HOUR,
        ];

        foreach ($limits as $key => $limit) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                return false;
            }
        }

        foreach (array_keys($limits) as $key) {
            RateLimiter::increment($key, 3600);
        }

        return true;
    }
}
