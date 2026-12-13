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
}
