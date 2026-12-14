<?php

namespace App\Enums;

/**
 * Where the sales documents (invoices, estimates, sales orders, credit memos,
 * receipts, statements) print the organization's registration numbers: in the
 * footer, as they always have, or under the document title at the top of the
 * page. Settings → Invoices; read by pdf/partials/sales-registration-numbers.
 */
enum RegistrationNumberPosition: string
{
    case Footer = 'footer';
    case UnderTitle = 'under_title';

    public function label(): string
    {
        return match ($this) {
            self::Footer => __('At the bottom of the page'),
            self::UnderTitle => __('Under the document title'),
        };
    }
}
