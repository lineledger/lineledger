<?php

namespace App\Enums;

enum TaxReturnPaymentDirection: string
{
    case Outgoing = 'outgoing'; // company pays the tax agency
    case Incoming = 'incoming'; // company receives a refund from the tax agency

    public function label(): string
    {
        return $this === self::Outgoing ? __('Payment to agency') : __('Refund from agency');
    }
}
