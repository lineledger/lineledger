<?php

namespace App\Support\Search;

/**
 * What a search looks at on each kind of document — one definition shared by
 * global search and each document's list page, so the two find the same
 * records for the same words.
 *
 * Text: the number, references, memo, the contact's name, the bank or payment
 * account, line descriptions. Amounts: the total (and its home-currency
 * figure) and each line's amount. Date: the document date.
 */
final class DocumentSearchFields
{
    private const array ACCOUNT = ['name', 'code'];

    private const array CONTACT = ['display_name', 'company_name'];

    public static function invoices(): SearchFields
    {
        return new SearchFields(
            numbers: ['invoice_no'],
            text: ['memo', 'tracking_no'],
            relations: ['contact' => self::CONTACT, 'lines' => ['description']],
            amounts: ['total_cents', 'home_total_cents'],
            relationAmounts: ['lines' => ['line_total_cents']],
            date: 'invoice_date',
        );
    }

    public static function creditMemos(): SearchFields
    {
        return new SearchFields(
            numbers: ['credit_memo_no'],
            text: ['memo'],
            relations: ['contact' => self::CONTACT, 'lines' => ['description']],
            amounts: ['total_cents', 'home_total_cents'],
            relationAmounts: ['lines' => ['line_total_cents']],
            date: 'credit_memo_date',
        );
    }

    /** Vendor bills and employee reimbursements alike. */
    public static function bills(): SearchFields
    {
        return new SearchFields(
            numbers: ['bill_no', 'vendor_reference'],
            text: ['memo'],
            relations: ['contact' => self::CONTACT, 'lines' => ['description']],
            amounts: ['total_cents', 'home_total_cents'],
            relationAmounts: ['lines' => ['line_total_cents']],
            date: 'bill_date',
        );
    }

    public static function billPayments(): SearchFields
    {
        return new SearchFields(
            numbers: ['payment_no', 'reference'],
            text: ['memo'],
            relations: ['contact' => self::CONTACT, 'paidFromAccount' => self::ACCOUNT],
            amounts: ['amount_cents', 'home_amount_cents'],
            date: 'payment_date',
        );
    }

    public static function receipts(): SearchFields
    {
        return new SearchFields(
            numbers: ['receipt_no', 'reference'],
            text: ['memo'],
            relations: ['contact' => self::CONTACT, 'depositToAccount' => self::ACCOUNT],
            amounts: ['amount_cents', 'home_amount_cents'],
            date: 'receipt_date',
        );
    }

    public static function cheques(): SearchFields
    {
        return new SearchFields(
            numbers: ['cheque_no'],
            text: ['payee_name', 'memo'],
            relations: ['payee' => self::CONTACT, 'bankAccount' => self::ACCOUNT, 'lines' => ['description']],
            amounts: ['amount_cents', 'home_amount_cents'],
            relationAmounts: ['lines' => ['amount_cents']],
            date: 'cheque_date',
        );
    }

    public static function payrollCheques(): SearchFields
    {
        return new SearchFields(
            numbers: ['cheque_no'],
            text: ['payee_name'],
            relations: ['payee' => self::CONTACT, 'bankAccount' => self::ACCOUNT],
            amounts: ['amount_cents'],
            date: 'cheque_date',
        );
    }

    public static function deposits(): SearchFields
    {
        return new SearchFields(
            numbers: ['deposit_no'],
            text: ['memo'],
            relations: ['bankAccount' => self::ACCOUNT, 'lines' => ['description']],
            amounts: ['amount_cents', 'home_amount_cents'],
            relationAmounts: ['lines' => ['amount_cents']],
            date: 'deposit_date',
        );
    }

    public static function expenses(): SearchFields
    {
        return new SearchFields(
            numbers: ['reference'],
            text: ['payee_name', 'memo'],
            relations: ['payee' => self::CONTACT, 'paymentAccount' => self::ACCOUNT, 'lines' => ['description']],
            amounts: ['amount_cents', 'home_amount_cents'],
            relationAmounts: ['lines' => ['amount_cents']],
            date: 'expense_date',
        );
    }

    public static function salesReceipts(): SearchFields
    {
        return new SearchFields(
            numbers: ['sales_receipt_no', 'reference'],
            text: ['memo'],
            relations: ['contact' => self::CONTACT, 'depositToAccount' => self::ACCOUNT, 'lines' => ['description']],
            amounts: ['total_cents', 'home_total_cents'],
            relationAmounts: ['lines' => ['line_total_cents']],
            date: 'receipt_date',
        );
    }

    public static function estimates(): SearchFields
    {
        return new SearchFields(
            numbers: ['estimate_no'],
            text: ['memo'],
            relations: ['contact' => self::CONTACT, 'lines' => ['description']],
            amounts: ['total_cents'],
            relationAmounts: ['lines' => ['line_total_cents']],
            date: 'estimate_date',
        );
    }

    public static function salesOrders(): SearchFields
    {
        return new SearchFields(
            numbers: ['order_no', 'tracking_no'],
            text: ['memo'],
            relations: ['contact' => self::CONTACT, 'lines' => ['description']],
            amounts: ['total_cents'],
            relationAmounts: ['lines' => ['line_total_cents']],
            date: 'order_date',
        );
    }

    public static function purchaseOrders(): SearchFields
    {
        return new SearchFields(
            numbers: ['po_no'],
            text: ['memo'],
            relations: ['contact' => self::CONTACT, 'lines' => ['description']],
            amounts: ['total_cents'],
            relationAmounts: ['lines' => ['line_total_cents']],
            date: 'po_date',
        );
    }

    public static function vendorCredits(): SearchFields
    {
        return new SearchFields(
            numbers: ['vendor_credit_no'],
            text: ['memo'],
            relations: ['contact' => self::CONTACT, 'lines' => ['description']],
            amounts: ['total_cents', 'home_total_cents'],
            relationAmounts: ['lines' => ['line_total_cents']],
            date: 'vendor_credit_date',
        );
    }

    public static function transfers(): SearchFields
    {
        return new SearchFields(
            numbers: ['transfer_no'],
            text: ['memo'],
            relations: ['fromAccount' => self::ACCOUNT, 'toAccount' => self::ACCOUNT],
            amounts: ['from_amount_cents', 'to_amount_cents', 'home_amount_cents'],
            date: 'transfer_date',
        );
    }

    /**
     * Every journal entry's fields. Callers narrow the detail (not the entry
     * number) with {@see SearchFields::withDetailScope()} where a viewer may
     * not read an entry's memo.
     */
    public static function journalEntries(): SearchFields
    {
        return new SearchFields(
            numbers: ['entry_no'],
            text: ['memo'],
            relations: ['lines' => ['memo']],
            relationAmounts: ['lines' => ['debit_cents', 'credit_cents']],
            date: 'entry_date',
        );
    }

    public static function taxReturns(): SearchFields
    {
        return new SearchFields(
            numbers: ['tax_return_no', 'filing_reference'],
            relations: ['taxAgency' => ['name']],
            amounts: ['net_cents', 'collected_cents', 'paid_cents'],
            date: 'period_end',
        );
    }
}
