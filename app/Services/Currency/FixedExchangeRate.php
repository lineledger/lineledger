<?php

namespace App\Services\Currency;

use App\Enums\ChequeStatus;
use App\Enums\DepositStatus;
use App\Enums\ReceiptStatus;
use App\Models\Bill;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\SalesReceipt;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\ReceiptPoster;
use App\Support\Accounting\DocumentExchangeRate;
use App\Support\Accounting\PaymentExchangeRate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Whether a posted document's exchange rate can still change, and if not, why.
 *
 * Some entries convert part of their amount at another document's saved rate
 * instead of their own. A customer payment clears each invoice it pays at that
 * invoice's rate, and a bill payment clears each bill the same way, as a
 * refund does the credit memo it pays back. A deposit clears Undeposited Funds
 * by the receipts it holds. Changing the rate on the invoice, bill, credit memo
 * or receipt would leave those entries clearing the old home amount, and the
 * difference would sit in receivables, payables or Undeposited Funds with
 * nothing to explain it. So the rate stays fixed while anything posted depends
 * on it.
 *
 * The forms show the rate read-only with this reason, and the Actions refuse a
 * new rate with it ({@see DocumentExchangeRate}, {@see PaymentExchangeRate}).
 */
final class FixedExchangeRate
{
    public function __construct(
        private ReceiptPoster $receipts,
        private BillPaymentPoster $billPayments,
    ) {}

    /**
     * Why $document's saved rate can't change, or null when it can. A draft,
     * or a document of any other type, can always change its rate.
     */
    public function reason(?Model $document): ?string
    {
        if ($document === null || ! $document->exists || $document->getAttribute('journal_entry_id') === null) {
            return null;
        }

        return match (true) {
            $document instanceof Invoice => $this->receipts->liveAppliedCents($document) > 0
                ? __('Payments are applied to this invoice at its exchange rate, so the rate can\'t change. Remove the invoice from those payments first.')
                : null,
            $document instanceof Bill => ($this->billPayments->liveAppliedCentsByBill([(int) $document->getKey()])[(int) $document->getKey()] ?? 0) > 0
                ? __('Payments are applied to this bill at its exchange rate, so the rate can\'t change. Remove the bill from those payments first.')
                : null,
            $document instanceof CreditMemo => $this->isRefunded($document)
                ? __('This credit memo has been refunded at its exchange rate, so the rate can\'t change. Remove its refunds first.')
                : null,
            $document instanceof SalesReceipt => $this->inDeposit('sales_receipt_id', (int) $document->getKey())
                ? __('This sales receipt is in a deposit, so its exchange rate can\'t change. Take it off the deposit first.')
                : null,
            $document instanceof CustomerReceipt => $this->inDeposit('customer_receipt_id', (int) $document->getKey())
                ? __('This payment is in a deposit, so its exchange rate can\'t change. Take it off the deposit first.')
                : null,
            default => null,
        };
    }

    /**
     * Whether a posted refund has paid some of the credit memo back. A draft
     * refund cheque takes the rate the credit memo has when it posts.
     */
    private function isRefunded(CreditMemo $memo): bool
    {
        return $memo->refundCheques()->where('status', ChequeStatus::Posted->value)->exists()
            || $memo->refundReceipts()->where('status', ReceiptStatus::Posted->value)->exists();
    }

    /**
     * Whether a deposit that isn't void holds the receipt. Receipt ids belong
     * to one organization, so the deposit found is that organization's.
     */
    private function inDeposit(string $column, int $id): bool
    {
        return DB::table('deposit_lines as l')
            ->join('deposits as d', 'd.id', '=', 'l.deposit_id')
            ->where('l.'.$column, $id)
            ->whereNull('d.deleted_at')
            ->where('d.status', '!=', DepositStatus::Void->value)
            ->exists();
    }
}
