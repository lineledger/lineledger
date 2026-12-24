<?php

namespace App\Enums;

/**
 * The sales forms a line can sit on, for deciding which item types each accepts.
 */
enum SalesDocumentKind: string
{
    case Invoice = 'invoice';
    case Estimate = 'estimate';
    case SalesOrder = 'sales_order';
    case SalesReceipt = 'sales_receipt';
    case CreditMemo = 'credit_memo';
    case RecurringDocument = 'recurring_document';
    case InvoiceTemplate = 'invoice_template';

    /**
     * Whether the document posts sales tax, and so can record it the way the
     * system that made the sale charged it: a tax amount stated per line, and
     * prices that already include tax. Estimates, sales orders, recurring
     * documents and templates post nothing and always work tax out.
     */
    public function recordsTaxAsCharged(): bool
    {
        return in_array($this, [self::Invoice, self::SalesReceipt, self::CreditMemo], true);
    }
}
