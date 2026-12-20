<?php

namespace App\Exceptions\Posting;

use App\Models\TaxCode;

/**
 * A document was about to post tax on a tax code that has no tax agency, and so
 * no payable account to post it to. Its message names the code and says where
 * to give it one.
 */
class TaxCodeWithoutAgencyException extends PostingValidationException
{
    /**
     * Tax charged on a sale is owed to an agency, whichever code it is on.
     */
    public static function onSale(TaxCode $code): self
    {
        return new self(__('Tax code :code has no tax agency, so the tax on this document has nowhere to post. Choose its agency in Settings → Lists → Tax codes, then try again.', ['code' => $code->code]));
    }

    /**
     * Recoverable tax on a purchase is claimed back from an agency. Tax that
     * can't be claimed back is part of the cost, and needs none.
     */
    public static function onPurchase(TaxCode $code): self
    {
        return new self(__('Tax code :code is recoverable but has no tax agency, so there is nowhere to post the tax you claim back. In Settings → Lists → Tax codes, choose its agency, or turn off Recoverable if you can\'t claim this tax back, then try again.', ['code' => $code->code]));
    }
}
