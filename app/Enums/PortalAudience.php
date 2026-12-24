<?php

namespace App\Enums;

/**
 * Which external portal a sign-in link or session is for. Both portals share
 * the `customer` guard, so the guard alone doesn't say.
 */
enum PortalAudience: string
{
    case Customer = 'customer';
    case Employee = 'employee';

    /**
     * Whether a sign-in to this portal also opens the other's pages. An
     * employee signed in with a link only they are sent, or their own password,
     * so someone who is a customer too may open their invoices. A customer link
     * goes to whatever address staff type and to everyone copied on the email,
     * so it never opens the employee portal.
     */
    public function opens(self $audience): bool
    {
        return $this === $audience || $this === self::Employee;
    }

    public function loginRoute(): string
    {
        return match ($this) {
            self::Customer => 'portal.login',
            self::Employee => 'employee-portal.login',
        };
    }

    public function consumeRoute(): string
    {
        return $this->loginRoute().'.consume';
    }
}
