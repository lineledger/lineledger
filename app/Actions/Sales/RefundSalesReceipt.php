<?php

namespace App\Actions\Sales;

use App\Enums\DocumentLineType;
use App\Enums\RefundMethod;
use App\Enums\SalesDocumentKind;
use App\Enums\SalesReceiptStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\SalesReceipt;
use App\Models\SalesReceiptLine;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\ReceiptRowLocks;
use App\Services\Posting\SalesReceiptRefunds;
use App\Support\Accounting\KeptLineAmounts;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Refunds a posted sales receipt, whole or in part, in one transaction. Shared
 * by the sales receipt page and the API.
 *
 * A sales receipt has no receivable to credit, so its refund is the two
 * documents the app already posts for money given back:
 *
 *   1. a posted credit memo for what is refunded, linked to the receipt
 *      (DR Income, DR Tax Payable, CR Accounts Receivable), and
 *   2. a card refund of that credit memo for its full total
 *      ({@see RecordCustomerRefund}: a negative customer receipt, DR Accounts
 *      Receivable, CR the account the money leaves).
 *
 * Together they take the refunded income and tax back out, pay the money out
 * of the chosen account, and leave the customer's receivable where it was.
 * Stock does not move, as for every credit memo: goods that come back are
 * recorded with a stock adjustment.
 *
 * With no `lines` the whole receipt is refunded: the credit memo takes the
 * receipt's own lines (prices_include_tax, discounts, tax codes, stated taxes,
 * classes, locations and funds), so it comes to the receipt's total to the
 * cent. That is allowed only while nothing has been refunded yet. With `lines`
 * (the shape a sales receipt's lines take, priced as the receipt's are) those
 * lines are credited exactly as sent, and may not come to more than the sale
 * has left after its earlier refunds.
 *
 * The receipt's row is locked for the whole write, so two refunds of one sale
 * serialize and the second sees the first. Input problems throw a
 * ValidationException keyed by the API field names; a receipt that can't be
 * refunded at all, and posting problems (a closed period, …), throw a
 * client-safe exception from here or the posters. Callers own edit locks:
 * never call EditLockManager from inside here.
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   refund_date:           string
 *   lines:                 array   (absent → the whole receipt; else as SaveSalesReceipt takes them, never null or empty)
 *   contact_id:            ?int    (required when the receipt has no customer; otherwise must be the receipt's)
 *   deposit_to_account_id: ?int    (Undeposited Funds or a bank; null → the account the sale was received into)
 *   payment_method_id:     ?int    (null → the receipt's)
 *   reference:             ?string (the refund's own reference, such as a processor's refund id)
 *   memo:                  ?string (null → "Refund of sales receipt …", on both documents)
 *   credit_memo_no:        ?string (null → auto-generated)
 *   receipt_no:            ?string (the refund receipt's number; null → auto-generated)
 */
final class RefundSalesReceipt
{
    public function __construct(
        private SalesLineBuilder $lineBuilder,
        private SaveCreditMemo $saveCreditMemo,
        private CreditMemoPoster $creditMemoPoster,
        private RecordCustomerRefund $recordRefund,
        private ReceiptRowLocks $locks,
        private SalesReceiptRefunds $refunds,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{credit_memo: CreditMemo, receipt: CustomerReceipt} the posted credit memo and the posted refund that pays it back
     */
    public function handle(SalesReceipt $receipt, array $data): array
    {
        $refundDate = $this->refundDate($data['refund_date'] ?? null);

        // Begins by locking the receipt's row, as a void, an edit and a deposit of
        // it do: a second refund of this sale waits here and then counts the first.
        return $this->locks->transaction($receipt, function () use ($receipt, $data, $refundDate): array {
            $receipt->loadMissing('lines', 'company', 'contact');

            $this->assertRefundable($receipt, $refundDate);

            $contactId = $this->customerFor($receipt, $data);
            $account = $this->accountToRefundFrom($receipt, $data);

            // Only lines left out altogether mean the whole sale. A null or an
            // empty list is more likely a caller whose lines went missing, and
            // must not give everything back.
            $whole = ! array_key_exists('lines', $data);
            $lines = $data['lines'] ?? null;
            $remaining = max(0, (int) $receipt->total_cents - $receipt->refundedCents());

            if ($whole && $remaining !== (int) $receipt->total_cents) {
                throw ValidationException::withMessages(['lines' => $remaining === 0
                    ? __('This sales receipt has already been refunded in full.')
                    : __(
                        ':amount of this sales receipt has already been refunded, so it can\'t be refunded whole. Send the lines to refund, up to the :remaining that is left.',
                        [
                            'amount' => Money::fromCents($receipt->refundedCents())->toDecimalString(),
                            'remaining' => Money::fromCents($remaining)->toDecimalString(),
                        ],
                    )]);
            }

            if (! $whole && (! is_array($lines) || $lines === [])) {
                throw ValidationException::withMessages(['lines' => __('Send at least one line to refund, or leave the lines out to refund the whole sales receipt.')]);
            }

            $memoText = filled($data['memo'] ?? null)
                ? (string) $data['memo']
                : __('Refund of sales receipt :no', ['no' => $receipt->sales_receipt_no]);

            $creditMemo = $this->saveCreditMemo->handle([
                'contact_id' => $contactId,
                'credit_memo_no' => filled($data['credit_memo_no'] ?? null) ? (string) $data['credit_memo_no'] : null,
                'credit_memo_date' => $refundDate,
                'memo' => $memoText,
                // The sale's currency, whatever the customer's own is.
                'currency_code' => $receipt->currency_code ?? $receipt->company->currency_code,
                'prices_include_tax' => (bool) $receipt->prices_include_tax,
                'lines' => $whole ? $this->wholeReceiptLines($receipt) : array_values($lines),
            ], madeFrom: $receipt);

            $total = (int) $creditMemo->total_cents;

            if ($total <= 0) {
                throw ValidationException::withMessages(['lines' => __('The lines to refund must come to more than zero.')]);
            }

            if ($total > $remaining) {
                throw ValidationException::withMessages(['lines' => __(
                    'These lines come to :total, but only :remaining of sales receipt :no is left to refund.',
                    [
                        'total' => Money::fromCents($total)->toDecimalString(),
                        'remaining' => Money::fromCents($remaining)->toDecimalString(),
                        'no' => $receipt->sales_receipt_no,
                    ],
                )]);
            }

            $creditMemo->forceFill(['sales_receipt_id' => $receipt->id])->save();

            // What is left was worked out above, before anything was written, from
            // a plain read. This settles it with a locking one, which also sees a
            // refund committed since a caller's own transaction began.
            $this->refunds->ensureWithinReceipt($creditMemo);

            $this->creditMemoPoster->post($creditMemo);

            $refund = $this->recordRefund->handle($creditMemo, [
                'method' => RefundMethod::Card,
                'amount_cents' => $total,
                'refund_date' => $refundDate,
                'deposit_to_account_id' => $account->id,
                'payment_method_id' => $data['payment_method_id'] ?? $receipt->payment_method_id,
                'reference' => $data['reference'] ?? null,
                'receipt_no' => $data['receipt_no'] ?? null,
                'memo' => $memoText,
            ]);

            assert($refund instanceof CustomerReceipt);

            return [
                'credit_memo' => $creditMemo->fresh(['lines']) ?? $creditMemo,
                'receipt' => $refund,
            ];
        });
    }

    /**
     * Only a posted, home-currency sale that took in money can be refunded, and
     * not before it was made.
     */
    private function assertRefundable(SalesReceipt $receipt, string $refundDate): void
    {
        if ($receipt->status !== SalesReceiptStatus::Posted) {
            throw new PostingValidationException(__('Only a posted sales receipt can be refunded.'));
        }

        // Nothing was paid, so there is nothing to pay back, and a refund moves
        // no stock. Goods that come back are put on the shelf by a void.
        if ((int) $receipt->total_cents === 0) {
            throw new PostingValidationException(__('This sales receipt came to 0.00, so there is no money to refund. If the goods came back, void the sales receipt, which returns them to stock, or record a stock adjustment.'));
        }

        // The card refund pays back in the home currency only, as it does for
        // a payment: a foreign sale's credit sits in that currency's own
        // receivable account, which a home-currency refund would never clear.
        if ($receipt->isForeignCurrency()) {
            throw new PostingValidationException(__('Refunding a foreign-currency sales receipt isn\'t supported yet.'));
        }

        $soldOn = CarbonImmutable::parse($receipt->receipt_date)->toDateString();

        if ($refundDate < $soldOn) {
            throw ValidationException::withMessages(['refund_date' => __('A refund can\'t be dated before the sale it refunds (:date).', ['date' => $soldOn])]);
        }
    }

    /**
     * The customer the credit memo and the refund are for. A credit memo
     * posts to Accounts Receivable, so it needs one: the receipt's own, or,
     * for a sale with no customer on file, the one named for the refund.
     *
     * @param  array<string, mixed>  $data
     */
    private function customerFor(SalesReceipt $receipt, array $data): int
    {
        $given = filled($data['contact_id'] ?? null) ? (int) $data['contact_id'] : null;

        if ($receipt->contact_id !== null) {
            if ($given !== null && $given !== (int) $receipt->contact_id) {
                // Not which customer that is: a key that may refund a sale may
                // have no right to read customers.
                throw ValidationException::withMessages(['contact_id' => __('The refund goes to the customer on the sales receipt. Leave the customer out, or send that one.')]);
            }

            return (int) $receipt->contact_id;
        }

        if ($given === null) {
            throw ValidationException::withMessages(['contact_id' => __('This sales receipt has no customer, and its refund is recorded as a credit memo, which needs one. Choose the customer the money goes back to.')]);
        }

        if (! Contact::query()->whereKey($given)->where('is_customer', true)->exists()) {
            throw ValidationException::withMessages(['contact_id' => __('Choose a customer for the refund.')]);
        }

        return $given;
    }

    /**
     * The account the money leaves: the one named, or else the one the sale
     * was received into, so a sale that went to Undeposited Funds and its
     * refund net out in the next deposit. A home-currency bank account or
     * Undeposited Funds, as the card refund requires.
     *
     * @param  array<string, mixed>  $data
     */
    private function accountToRefundFrom(SalesReceipt $receipt, array $data): Account
    {
        $named = filled($data['deposit_to_account_id'] ?? null);

        $account = Account::query()
            ->paymentDepositAccounts()
            ->find($named ? $data['deposit_to_account_id'] : $receipt->deposit_to_account_id);

        if ($account !== null && ! $account->isForeignCurrency()) {
            return $account;
        }

        throw ValidationException::withMessages(['deposit_to_account_id' => $named
            ? __('Select an account to refund from.')
            : __('This sales receipt wasn\'t received into a bank account or Undeposited Funds that a refund can be paid from. Choose the account the refund is paid from.')]);
    }

    /**
     * The receipt's own lines, to credit back whole. Copied as they are they
     * come to the receipt's amounts to the cent, unless a tax code on one has
     * had its rate changed since the sale: then the tax is stated as the sale
     * charged it, so the refund still gives back exactly what was paid. A
     * receipt that even so can't be reproduced line for line is refused.
     *
     * @return list<array<string, mixed>>
     */
    private function wholeReceiptLines(SalesReceipt $receipt): array
    {
        // A sales receipt takes no Payment line, and a copy leaves one out.
        $source = $receipt->lines
            ->reject(fn (SalesReceiptLine $line): bool => $line->line_type === DocumentLineType::Payment)
            ->values();

        $copy = $this->lineBuilder->copyLines($source, ['fund_id']);

        if ($this->comesToTheSame($copy, $source, $receipt)) {
            return $copy;
        }

        $asCharged = [];

        foreach ($copy as $index => $line) {
            if ($line['tax_code_id'] !== null) {
                $line['tax_override_cents'] = (int) $source[$index]->line_tax_cents;
            }

            if ($line['secondary_tax_code_id'] !== null) {
                $line['secondary_tax_override_cents'] = (int) $source[$index]->secondary_tax_cents;
            }

            $asCharged[] = $line;
        }

        if ($this->comesToTheSame($asCharged, $source, $receipt)) {
            return $asCharged;
        }

        throw ValidationException::withMessages(['lines' => __('This sales receipt can no longer be refunded whole: an item or tax code on it has changed since the sale, so its lines can\'t be copied as they were. Send the lines to refund instead, through the API.')]);
    }

    /**
     * Whether the lines, worked out as a credit memo's, give each of the
     * receipt's lines its own net, taxes and total. Nothing is written.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  Collection<int, SalesReceiptLine>  $source
     */
    private function comesToTheSame(array $lines, Collection $source, SalesReceipt $receipt): bool
    {
        try {
            $rows = $this->lineBuilder->build($lines, SalesDocumentKind::CreditMemo, pricesIncludeTax: (bool) $receipt->prices_include_tax, kept: KeptLineAmounts::of($receipt));
        } catch (ValidationException) {
            return false;
        }

        foreach ($rows as $index => $row) {
            foreach (['line_subtotal_cents', 'line_tax_cents', 'secondary_tax_cents', 'line_total_cents'] as $amount) {
                if ((int) $row[$amount] !== (int) $source[$index]->getAttribute($amount)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function refundDate(mixed $value): string
    {
        if (! filled($value)) {
            throw ValidationException::withMessages(['refund_date' => __('Enter the refund date.')]);
        }

        try {
            return CarbonImmutable::parse((string) $value)->toDateString();
        } catch (Throwable) {
            throw ValidationException::withMessages(['refund_date' => __('Enter a valid refund date.')]);
        }
    }
}
