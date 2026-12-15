<?php

namespace App\Support\Invitations;

use App\Models\CompanyInvitation;
use App\Models\User;
use App\Support\SiteSettings;
use App\Support\Sso\SsoSettings;
use Illuminate\Support\Str;

/**
 * Where someone who follows an invitation link without being signed in goes.
 * The Accept invitation page needs an account, so the visitor is sent to
 * create one when nobody has the invited address yet and sign-ups are open,
 * and to log in otherwise. Either form is told the invitation (`?invitation=`)
 * so it can say who sent it and fill in the address; Laravel still remembers
 * the link, so signing in returns to it.
 */
final class InvitationEntry
{
    public static function guestUrl(mixed $code): string
    {
        $invitation = CompanyInvitation::findPendingByCode($code);

        if ($invitation === null) {
            return route('login');
        }

        $hasAccount = User::query()
            ->whereRaw('LOWER(email) = ?', [Str::lower($invitation->email)])
            ->exists();

        return route(
            ! $hasAccount && SiteSettings::registrationsEnabled() && ! SsoSettings::only() ? 'register' : 'login',
            ['invitation' => $invitation->code],
        );
    }

    /**
     * The pending invitation the sign-up or log-in form was sent with, if any.
     */
    public static function fromQuery(): ?CompanyInvitation
    {
        return CompanyInvitation::findPendingByCode(request()->query('invitation'));
    }
}
