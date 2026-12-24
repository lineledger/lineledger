<?php

namespace App\Support\Security;

use App\Support\Desktop\Desktop;

/**
 * Whether this installation makes accounts confirm their email address
 * (`auth.require_email_verification`, REQUIRE_EMAIL_VERIFICATION).
 *
 * Required (the default, and the hosted service): the `verified` middleware
 * holds an unconfirmed account on "verify your email", registration sends the
 * link, and changing an address means confirming the new one.
 *
 * Optional (the self-hosting templates): all of that is skipped, so a server
 * with no working mail yet doesn't strand anyone. The desktop edition, which has
 * no mail server, never requires it. `email_verified_at` keeps
 * its meaning either way: an address is proven only once its owner follows a
 * link sent to it (a verification link, or a password reset while
 * verification is optional) or a site admin vouches for it. User::
 * hasVerifiedEmail() reports exactly that and never pretends. Code that trusts
 * an address must check it, not this switch:
 *
 *  - Company::nonMemberEmails() counts only members' proven addresses as the
 *    organization's own;
 *  - UserRemapBuilder matches a restored backup's users only to accounts with
 *    a proven address;
 *  - a password reset on an account whose address was never proven revokes
 *    every other way into it (ReclaimAccountOnPasswordReset).
 */
final class EmailVerification
{
    public static function required(): bool
    {
        return ! Desktop::enabled() && (bool) config('auth.require_email_verification', true);
    }
}
