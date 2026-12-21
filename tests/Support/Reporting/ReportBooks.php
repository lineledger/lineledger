<?php

namespace Tests\Support\Reporting;

use App\Actions\Purchasing\SaveVendorCredit;
use App\Actions\Sales\SaveCreditMemo;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\VendorCredit;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\VendorCreditPoster;

/**
 * Posted documents for report tests, through the real posters. Needs a bound
 * company. Dates are 'Y-m-d' strings, amounts integer cents.
 */
final class ReportBooks
{
    private static int $number = 0;

    public static function account(AccountSubtype $subtype): Account
    {
        return Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>|null  $lines  line attributes over the plain one-line default
     */
    public static function invoice(Contact $customer, string $date, string $due, int $cents, array $attributes = [], ?array $lines = null): Invoice
    {
        $invoice = Invoice::create([
            'contact_id' => $customer->id,
            'invoice_no' => self::number('INV'),
            'invoice_date' => $date,
            'due_date' => $due,
            ...$attributes,
        ]);

        foreach ($lines ?? [[]] as $order => $line) {
            $invoice->lines()->create(self::line(self::account(AccountSubtype::Income), $cents, $order, $line));
        }

        app(InvoicePoster::class)->post($invoice);

        return $invoice->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>|null  $lines
     */
    public static function bill(Contact $vendor, string $date, string $due, int $cents, array $attributes = [], ?array $lines = null): Bill
    {
        $bill = Bill::create([
            'contact_id' => $vendor->id,
            'bill_type' => 'vendor',
            'bill_no' => self::number('BILL'),
            'bill_date' => $date,
            'due_date' => $due,
            ...$attributes,
        ]);

        foreach ($lines ?? [[]] as $order => $line) {
            $bill->lines()->create(self::line(self::account(AccountSubtype::Expense), $cents, $order, $line));
        }

        app(BillPoster::class)->post($bill);

        return $bill->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function receive(Invoice $invoice, string $date, int $cents, array $attributes = []): CustomerReceipt
    {
        $receipt = CustomerReceipt::create([
            'contact_id' => $invoice->contact_id,
            'receipt_no' => self::number('RCPT'),
            'receipt_date' => $date,
            'amount_cents' => $cents,
            'deposit_to_account_id' => self::account(AccountSubtype::UndepositedFunds)->id,
            ...$attributes,
        ]);
        $receipt->applications()->create(['invoice_id' => $invoice->id, 'amount_cents' => $cents]);
        app(ReceiptPoster::class)->post($receipt->fresh('applications'));

        return $receipt->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function pay(Bill $bill, string $date, int $cents, array $attributes = []): BillPayment
    {
        $payment = BillPayment::create([
            'contact_id' => $bill->contact_id,
            'payment_no' => self::number('PAY'),
            'payment_date' => $date,
            'amount_cents' => $cents,
            'paid_from_account_id' => self::account(AccountSubtype::Bank)->id,
            ...$attributes,
        ]);
        $payment->applications()->create(['bill_id' => $bill->id, 'amount_cents' => $cents]);
        app(BillPaymentPoster::class)->post($payment->fresh('applications'));

        return $payment->fresh();
    }

    public static function creditMemo(Contact $customer, string $date, int $cents): CreditMemo
    {
        $memo = app(SaveCreditMemo::class)->handle([
            'contact_id' => $customer->id,
            'credit_memo_date' => $date,
            'lines' => [['account_id' => self::account(AccountSubtype::Income)->id, 'quantity' => 1, 'unit_price_cents' => $cents]],
        ]);
        app(CreditMemoPoster::class)->post($memo);

        return $memo->fresh();
    }

    public static function vendorCredit(Contact $vendor, string $date, int $cents): VendorCredit
    {
        $credit = app(SaveVendorCredit::class)->handle([
            'contact_id' => $vendor->id,
            'vendor_credit_date' => $date,
            'lines' => [['account_id' => self::account(AccountSubtype::Expense)->id, 'quantity' => 1, 'unit_price_cents' => $cents]],
        ]);
        app(VendorCreditPoster::class)->post($credit);

        return $credit->fresh();
    }

    /**
     * A two-line journal entry; $contact goes on the AR or AP side.
     */
    public static function journal(string $date, Account $debit, Account $credit, int $cents, ?Contact $contact = null): JournalEntry
    {
        $entry = JournalEntry::create(['entry_no' => self::number('JE'), 'entry_date' => $date, 'memo' => 'Test entry']);

        foreach ([[$debit, $cents, 0], [$credit, 0, $cents]] as $order => [$account, $debitCents, $creditCents]) {
            $isControl = in_array($account->subtype, [AccountSubtype::AccountsReceivable, AccountSubtype::AccountsPayable], true);

            $entry->lines()->create([
                'account_id' => $account->id,
                'debit_cents' => $debitCents,
                'credit_cents' => $creditCents,
                'contact_id' => $isControl ? $contact?->id : null,
                'line_order' => $order,
            ]);
        }

        app(JournalPoster::class)->post($entry);

        return $entry->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function line(Account $account, int $cents, int $order, array $attributes): array
    {
        $subtotal = (int) ($attributes['line_subtotal_cents'] ?? $cents);

        return [
            'account_id' => $account->id,
            'description' => 'Work',
            'quantity' => '1',
            'unit_price_cents' => $subtotal,
            'line_subtotal_cents' => $subtotal,
            'line_tax_cents' => 0,
            'line_total_cents' => $subtotal + (int) ($attributes['line_tax_cents'] ?? 0),
            'line_order' => $order,
            ...$attributes,
        ];
    }

    private static function number(string $prefix): string
    {
        return $prefix.'-T'.(++self::$number);
    }
}
