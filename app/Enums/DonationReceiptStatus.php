<?php

namespace App\Enums;

use App\Support\Translation\StatusCopy;

/**
 * Lifecycle of an official donation receipt. Issuance is the CRA-significant
 * event (it locks the serial number); a void retains the serial for the record.
 */
enum DonationReceiptStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Issued => __('Issued'),
            self::Void => StatusCopy::void(),
        };
    }
}
