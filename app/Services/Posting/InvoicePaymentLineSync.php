<?php

namespace App\Services\Posting;

use App\Actions\Sales\SaveReceipt;
use App\Enums\DocumentLineType;
use App\Enums\PermissionAction;
use App\Enums\ReceiptStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Item;
use App\Support\Access\PaymentLineAccess;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Keeps the customer payments behind an invoice's Payment lines in step with the
 * invoice. QuickBooks Desktop's Payment item records money taken at the time of
 * sale; here each Payment item on a posted invoice becomes one customer payment
 * (CustomerReceipt) applied to that invoice, so the money reaches Make Deposits,
 * the customer's statement and payment history like any other payment, and the
 * invoice's paid amount and status follow from it.
 *
 * The invoice owns these payments (paid_on_invoice_id): they are created, changed
 * and voided only from here, as the invoice posts, is edited and is voided, and the
 * deletion engine deletes them with the invoice. A payment already on a deposit
 * can't change or go until it is taken off the deposit. Who may add, change or
 * remove a Payment line is settled as the invoice is saved ({@see PaymentLineAccess}).
 *
 * Runs inside the poster's transaction; it calls SaveReceipt and ReceiptPoster,
 * which open nested transactions of their own.
 */
class InvoicePaymentLineSync
{
    /** Depth of sync()/void() calls in progress: the one way to change these payments. */
    private static int $running = 0;

    public function __construct(
        protected SaveReceipt $saveReceipt,
        protected ReceiptPoster $receipts,
        protected CustomerRefundGuard $refundGuard,
    ) {}

    /**
     * Create, update or void the invoice's payments to match its Payment lines.
     */
    public function sync(Invoice $invoice): void
    {
        self::$running++;

        try {
            $this->syncPayments($invoice);
        } finally {
            self::$running--;
        }
    }

    /**
     * Whether a change to an invoice's own payment is coming from here (the
     * receipt Action and poster refuse it otherwise).
     */
    public static function running(): bool
    {
        return self::$running > 0;
    }

    protected function syncPayments(Invoice $invoice): void
    {
        $invoice->loadMissing('lines', 'contact');

        $wanted = $this->paymentsByItem($invoice);
        $existing = $this->livePayments($invoice);

        $this->ensureWithinTotal($invoice, $wanted);

        foreach ($existing as $itemId => $receipt) {
            if (! $wanted->has($itemId)) {
                $this->ensureNotDeposited($receipt);
                $this->receipts->void($receipt, CarbonImmutable::parse($invoice->invoice_date));
            }
        }

        foreach ($wanted as $itemId => $payment) {
            $data = $this->receiptData($invoice, $payment);
            $receipt = $existing->get($itemId);

            if ($receipt === null) {
                $receipt = $this->saveReceipt->handle($data);
                $receipt->forceFill(['paid_on_invoice_id' => $invoice->id, 'payment_item_id' => $itemId])->save();
                $this->receipts->post($receipt);

                continue;
            }

            // The item may name another method by now; someone who can't change
            // payments doesn't bring that in by saving the invoice.
            if (! PaymentLineAccess::allows(PermissionAction::Modify)) {
                $data['payment_method_id'] = $receipt->payment_method_id;
            }

            if ($this->unchanged($receipt, $data)) {
                continue;
            }

            $this->ensureNotDeposited($receipt);
            $receipt = $this->saveReceipt->handle($data + ['receipt_no' => $receipt->receipt_no], $receipt);
            $this->receipts->repost($receipt);
        }

        $invoice->refresh();
    }

    /**
     * Void the invoice's payments, first, when the invoice itself is voided.
     */
    public function void(Invoice $invoice, ?CarbonImmutable $voidDate = null): void
    {
        self::$running++;

        try {
            foreach ($this->livePayments($invoice) as $receipt) {
                $this->ensureNotDeposited($receipt);
                $this->receipts->void($receipt, $voidDate);
            }
        } finally {
            self::$running--;
        }
    }

    /**
     * Refuse a change to a payment an invoice's Payment line recorded, unless
     * it comes through the invoice.
     */
    public static function ensureChangedThroughInvoice(CustomerReceipt $receipt): void
    {
        if ($receipt->paid_on_invoice_id === null || self::running()) {
            return;
        }

        $invoiceNo = Invoice::withoutGlobalScopes()->whereKey($receipt->paid_on_invoice_id)->value('invoice_no');

        throw new PostingValidationException(__(
            'This payment was received on invoice :no. Change or remove it there.',
            ['no' => (string) $invoiceNo],
        ));
    }

    /**
     * The invoice's posted payments that came from its Payment lines, keyed by
     * Payment item.
     *
     * @return Collection<int, CustomerReceipt>
     */
    public function livePayments(Invoice $invoice): Collection
    {
        return CustomerReceipt::withoutGlobalScopes()
            ->where('company_id', $invoice->company_id)
            ->where('paid_on_invoice_id', $invoice->id)
            ->where('status', ReceiptStatus::Posted->value)
            ->get()
            ->keyBy(fn (CustomerReceipt $receipt): int => (int) $receipt->payment_item_id);
    }

    /**
     * The Payment lines, summed per item and keyed by item id, with the deposit
     * account the line was saved with.
     *
     * @return Collection<int, array{item_id: int, amount_cents: positive-int, account_id: int, description: ?string}>
     */
    protected function paymentsByItem(Invoice $invoice): Collection
    {
        return $invoice->lines
            ->filter(fn (InvoiceLine $line): bool => $line->line_type === DocumentLineType::Payment && $line->item_id !== null)
            ->groupBy('item_id')
            ->map(fn (Collection $lines, int|string $itemId): array => [
                'item_id' => (int) $itemId,
                'amount_cents' => (int) $lines->sum(fn (InvoiceLine $line): int => abs((int) $line->unit_price_cents)),
                'account_id' => (int) $lines->first()->account_id,
                'description' => $lines->first()->description,
            ])
            ->filter(fn (array $payment): bool => $payment['amount_cents'] > 0)
            ->toBase()
            ->keyBy(fn (array $payment): int => $payment['item_id']);
    }

    /**
     * @param  array{item_id: int, amount_cents: int, account_id: int, description: ?string}  $payment
     * @return array<string, mixed>
     */
    protected function receiptData(Invoice $invoice, array $payment): array
    {
        $item = Item::withoutGlobalScopes()->where('company_id', $invoice->company_id)->find($payment['item_id']);

        return [
            'contact_id' => $invoice->contact_id,
            'receipt_date' => CarbonImmutable::parse($invoice->invoice_date)->toDateString(),
            'deposit_to_account_id' => $payment['account_id'],
            'payment_method_id' => $item?->payment_method_id,
            'reference' => $invoice->invoice_no,
            'amount_cents' => $payment['amount_cents'],
            // The invoice's own currency and rate, so the payment clears it exactly.
            'currency_code' => $invoice->currency_code ?? $invoice->company->currency_code,
            'fx_rate' => $invoice->currency_code !== null ? $invoice->fx_rate : null,
            'memo' => __('Payment received on invoice :no', ['no' => $invoice->invoice_no]),
            'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => $payment['amount_cents']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function unchanged(CustomerReceipt $receipt, array $data): bool
    {
        return (int) $receipt->amount_cents === (int) $data['amount_cents']
            && (int) $receipt->deposit_to_account_id === (int) $data['deposit_to_account_id']
            && (int) $receipt->payment_method_id === (int) $data['payment_method_id']
            && (int) $receipt->contact_id === (int) $data['contact_id']
            && $receipt->receipt_date?->toDateString() === $data['receipt_date']
            && (string) $receipt->reference === (string) $data['reference'];
    }

    /**
     * The Payment lines can't come to more than the invoice still owes once its
     * other payments and credits are counted.
     *
     * @param  Collection<int, array{item_id: int, amount_cents: positive-int, account_id: int, description: ?string}>  $wanted
     */
    protected function ensureWithinTotal(Invoice $invoice, Collection $wanted): void
    {
        $paymentLines = (int) $wanted->sum('amount_cents');

        if ($paymentLines === 0) {
            return;
        }

        $otherApplied = $this->receipts->liveAppliedCents($invoice);

        foreach ($this->livePayments($invoice) as $receipt) {
            $otherApplied -= $this->receipts->liveAppliedCentsByInvoice([(int) $invoice->id], (int) $receipt->id)[$invoice->id] ?? 0;
        }

        $owed = (int) $invoice->total_cents - $otherApplied - (int) $invoice->reconciled_cents;

        if ($paymentLines > $owed) {
            throw new PostingValidationException(__(
                'The payments on this invoice come to :paid, more than the :owed it owes.',
                ['paid' => Money::fromCents($paymentLines)->toDecimalString(), 'owed' => Money::fromCents(max(0, $owed))->toDecimalString()],
            ));
        }
    }

    protected function ensureNotDeposited(CustomerReceipt $receipt): void
    {
        $deposit = $this->refundGuard->depositHolding($receipt);

        if ($deposit !== null) {
            throw new PostingValidationException(__(
                'The payment received on this invoice is on deposit :no. Take it off the deposit first, then change or remove it here.',
                ['no' => $deposit->deposit_no],
            ));
        }
    }
}
