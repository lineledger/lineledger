<?php

namespace App\Services\Deletion\Handlers;

use App\Enums\DeletableDocumentType;

/**
 * Deleting a vendor credit. Without the credit the vendor's AP goes up, so a
 * bill "Close settled balance" closed against it opens again.
 */
final class VendorCreditDeletionHandler extends DocumentDeletionHandler
{
    public function type(): DeletableDocumentType
    {
        return DeletableDocumentType::VendorCredit;
    }

    protected function lines(): array
    {
        return ['vendor_credit_lines', 'vendor_credit_id'];
    }
}
