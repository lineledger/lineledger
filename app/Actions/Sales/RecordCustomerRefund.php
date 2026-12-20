<?php

namespace App\Actions\Sales;

use App\Actions\Banking\SaveCheque;
use App\Enums\AccountSubtype;
use App\Enums\CreditMemoStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Enums\RefundMethod;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\PaymentMethod;
use App\Services\Currency\MissingExchangeRateException;
use App\Services\Posting\ControlAccountResolver;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\ReceiptRowLocks;
use App\Support\Accounting\PaymentExchangeRate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Pays customer credit back to the customer: the credit a credit memo grants,
 * or a payment's unapplied (overpaid) remainder — e.g. a family that paid by
 * card and then again by cheque, refunded the card payment. Shared by the
 * credit memo, invoice and payment pages and the API.
 *
 *   By cheque — a DRAFT cheque: one line on Accounts Receivable for the
 *     customer (DR AR, CR Bank), payee and mailing address from the customer.
 *     The user reviews, prints and posts it from the cheque form.
 *   By card — a NEGATIVE customer receipt, posted here (DR AR, CR Undeposited
 *     Funds or Bank). Deposited with the other card receipts it nets into the
 *     batch, or makes a refund-only deposit of its own.
 *
 * Either way the refund is linked back to its source (credit_memo_id or
 * refunded_receipt_id), which caps it at the credit left, and to the invoice
 * it was issued from (from_invoice_id), which lists it.
 *
 * A credit memo in a foreign currency is refunded in that currency: the amount
 * is in it, the refund takes the credit off that currency's own receivable at
 * the credit memo's rate, and the money converts at the refund's own rate, with
 * the difference booked as a realized exchange gain or loss, as for a customer
 * payment in that currency. Where the money can come from follows from that:
 *
 *   a bank account in that currency   by cheque or by card
 *   a home-currency bank account      by card only (a cheque is in its bank's
 *                                     currency, so it can't state the credit's)
 *   Undeposited Funds, or a third     refused: a deposit takes home-currency
 *   currency's account                receipts only
 *
 * Refunding a foreign-currency payment isn't supported.
 *
 * The source row is locked for the whole write so two refunds of the same
 * credit serialize. Input problems throw a ValidationException keyed by the
 * API field names; posting problems (closed period, …) throw from the poster.
 * Callers own edit locks — never call EditLockManager from inside here.
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   method:                RefundMethod|string  ('cheque' | 'card')
 *   amount_cents:          int     (positive, in the currency of the credit)
 *   refund_date:           string
 *   fx_rate:               ?string (foreign-currency credit memo only: the rate the
 *                                   bank used, home units per 1 foreign unit; null →
 *                                   the rate on file, locked when the refund posts)
 *   bank_account_id:       ?int    (cheque)
 *   cheque_no:             ?string (cheque; null → the next number on that account)
 *   deposit_to_account_id: ?int    (card: Undeposited Funds or a bank)
 *   payment_method_id:     ?int    (card)
 *   reference:             ?string (card)
 *   receipt_no:            ?string (card; null → auto-generated)
 *   memo:                  ?string (null → "Refund of …")
 */
final class RecordCustomerRefund
{
    public function __construct(
        private DocumentNumberGenerator $numbers,
        private ReceiptPoster $receiptPoster,
        private ControlAccountResolver $controlAccounts,
        private SaveCheque $saveCheque,
        private ReceiptRowLocks $locks,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(CreditMemo|CustomerReceipt $source, array $data, ?Invoice $fromInvoice = null): Cheque|CustomerReceipt
    {
        $method = $data['method'] instanceof RefundMethod
            ? $data['method']
            : RefundMethod::tryFrom((string) ($data['method'] ?? ''));

        if ($method === null) {
            throw ValidationException::withMessages(['method' => __('Choose to refund by cheque or by credit card.')]);
        }

        $amountCents = (int) ($data['amount_cents'] ?? 0);

        if ($amountCents <= 0) {
            throw ValidationException::withMessages(['amount_cents' => __('Refund amount must be greater than zero.')]);
        }

        $refundDate = $this->refundDate($data['refund_date'] ?? null);

        // Begins by locking the credit memo or payment refunded, as its void and
        // an edit of it do, and before that the sales receipt a credit memo
        // refunds: posting the refund writes to that receipt too.
        return $this->locks->transaction($source, function () use ($source, $data, $fromInvoice, $method, $amountCents, $refundDate): Cheque|CustomerReceipt {
            $this->assertRefundable($source, $refundDate, $fromInvoice);

            $remaining = $source->remainingRefundableCents();

            if ($amountCents > $remaining) {
                throw ValidationException::withMessages(['amount_cents' => __('Refund cannot exceed the remaining :amount.', [
                    'amount' => Money::fromCents($remaining)->toDecimalString(),
                ])]);
            }

            $memo = filled($data['memo'] ?? null) ? (string) $data['memo'] : $this->defaultMemo($source);

            return $method === RefundMethod::Cheque
                ? $this->byCheque($source, $data, $fromInvoice, $amountCents, $refundDate, $memo)
                : $this->byCard($source, $data, $fromInvoice, $amountCents, $refundDate, $memo);
        });
    }

    private function byCheque(CreditMemo|CustomerReceipt $source, array $data, ?Invoice $fromInvoice, int $amountCents, string $refundDate, string $memo): Cheque
    {
        $company = $this->company();

        $bank = Account::query()
            ->where('subtype', AccountSubtype::Bank->value)
            ->find($data['bank_account_id'] ?? null);

        if (! $bank) {
            throw ValidationException::withMessages(['bank_account_id' => __('Select a bank account.')]);
        }

        $currency = $this->foreignCurrencyOf($source);

        // A cheque is in its bank account's currency, which has to be the
        // credit's: another one would state the amount in the wrong currency.
        if ($currency !== null && ! $this->isIn($bank, $currency)) {
            assert($source instanceof CreditMemo);

            throw ValidationException::withMessages(['bank_account_id' => __('Credit memo :no is in :currency, so a cheque that refunds it has to be drawn on a bank account in :currency. To pay it from a bank account in :home, refund it by card instead, at the rate your bank used.', [
                'no' => $source->credit_memo_no,
                'currency' => $currency,
                'home' => $company->currency_code,
            ])]);
        }

        if ($currency === null && $bank->isForeignCurrency()) {
            throw ValidationException::withMessages(['bank_account_id' => __('Refund from a bank account in :currency.', ['currency' => $company->currency_code])]);
        }

        $ar = $this->controlAccounts->resolve($company, AccountSubtype::AccountsReceivable, $currency);

        $cheque = $this->saveCheque->handle([
            'bank_account_id' => $bank->id,
            'cheque_no' => filled($data['cheque_no'] ?? null)
                ? (string) $data['cheque_no']
                : $this->numbers->nextChequeNumber($company, $bank->id),
            'cheque_date' => $refundDate,
            'payee_contact_id' => $source->contact_id,
            'memo' => $memo,
            'fx_rate' => $data['fx_rate'] ?? null,
            'lines' => [[
                'account_id' => $ar->id,
                // The AR line belongs to the source's customer — the payee may be
                // someone else by the time the operator reviews the draft.
                'contact_id' => $source->contact_id,
                'description' => $memo,
                'amount_cents' => $amountCents,
            ]],
        ]);

        $cheque->forceFill([
            $source->refundLinkColumn() => $source->id,
            'from_invoice_id' => $fromInvoice?->id,
        ])->save();

        return $cheque->fresh();
    }

    private function byCard(CreditMemo|CustomerReceipt $source, array $data, ?Invoice $fromInvoice, int $amountCents, string $refundDate, string $memo): CustomerReceipt
    {
        $depositTo = Account::query()
            ->whereIn('subtype', [AccountSubtype::UndepositedFunds->value, AccountSubtype::Bank->value])
            ->find($data['deposit_to_account_id'] ?? null);

        $currency = $this->foreignCurrencyOf($source);

        if (! $depositTo || ($currency === null && $depositTo->isForeignCurrency())) {
            throw ValidationException::withMessages(['deposit_to_account_id' => __('Select an account to refund from.')]);
        }

        if ($currency !== null) {
            assert($source instanceof CreditMemo);
            $this->assertPaysOut($depositTo, $source, $currency);
        }

        $paymentMethodId = filled($data['payment_method_id'] ?? null)
            ? PaymentMethod::query()->whereKey((int) $data['payment_method_id'])->value('id')
            : null;

        $receipt = CustomerReceipt::create([
            'contact_id' => $source->contact_id,
            $source->refundLinkColumn() => $source->id,
            'from_invoice_id' => $fromInvoice?->id,
            'receipt_no' => filled($data['receipt_no'] ?? null)
                ? (string) $data['receipt_no']
                : $this->numbers->next($this->company(), CustomerReceipt::class, 'receipt_no', 'REC'),
            'receipt_date' => $refundDate,
            'deposit_to_account_id' => $depositTo->id,
            'payment_method_id' => $paymentMethodId,
            'reference' => filled($data['reference'] ?? null) ? (string) $data['reference'] : null,
            'amount_cents' => -$amountCents,
            'currency_code' => $currency,
            ...PaymentExchangeRate::columns($currency !== null, $data['fx_rate'] ?? null, null, -$amountCents),
            'memo' => $memo,
            'status' => ReceiptStatus::Draft,
        ]);

        try {
            $this->receiptPoster->post($receipt);
        } catch (MissingExchangeRateException|HttpClientException $e) {
            // None on file, or none on file and the rate provider can't be reached.
            if ($e instanceof HttpClientException) {
                report($e);
            }

            throw ValidationException::withMessages(['fx_rate' => __('No :currency exchange rate is on file for this date. Enter the rate your bank used.', ['currency' => $currency])]);
        }

        return $receipt->fresh(['applications']);
    }

    /**
     * The currency of a foreign-currency credit memo, upper-cased; null for a
     * credit in the home currency, which is the only kind a payment can have
     * here ({@see assertRefundablePayment()}).
     */
    private function foreignCurrencyOf(CreditMemo|CustomerReceipt $source): ?string
    {
        return $source->isForeignCurrency() ? mb_strtoupper((string) $source->currency_code) : null;
    }

    private function isIn(Account $account, string $currency): bool
    {
        return mb_strtoupper((string) $account->currency_code) === $currency;
    }

    /**
     * Refuse an account a foreign-currency credit memo can't be refunded from
     * by card. A payment into Undeposited Funds is cleared by the deposit that
     * takes it to the bank, and a deposit refuses a foreign-currency one, so a
     * refund left there would stay for good.
     */
    private function assertPaysOut(Account $account, CreditMemo $memo, string $currency): void
    {
        $details = [
            'no' => $memo->credit_memo_no,
            'currency' => $currency,
            'home' => $this->company()->currency_code,
        ];

        if (Account::query()->whereKey($account->id)->where('subtype', AccountSubtype::UndepositedFunds->value)->exists()) {
            throw ValidationException::withMessages(['deposit_to_account_id' => __('Credit memo :no is in :currency, and a deposit from Undeposited Funds only takes receipts in :home, so a refund from there could never be deposited. Choose the bank account the money leaves.', $details)]);
        }

        if ($account->isForeignCurrency() && ! $this->isIn($account, $currency)) {
            throw ValidationException::withMessages(['deposit_to_account_id' => __('Credit memo :no is in :currency. Refund it from a bank account in :currency or in :home.', $details)]);
        }
    }

    private function assertRefundable(CreditMemo|CustomerReceipt $source, string $refundDate, ?Invoice $fromInvoice): void
    {
        if ($source instanceof CreditMemo) {
            if ($source->status !== CreditMemoStatus::Posted) {
                throw ValidationException::withMessages(['credit_memo_id' => __('Only a posted credit memo can be refunded.')]);
            }
        } else {
            $this->assertRefundablePayment($source, $refundDate);
        }

        if ($fromInvoice === null) {
            return;
        }

        if ((int) $fromInvoice->contact_id !== (int) $source->contact_id) {
            throw ValidationException::withMessages(['refunded_receipt_id' => __('That payment belongs to a different customer than this invoice.')]);
        }

        if (! in_array($fromInvoice->status, [InvoiceStatus::Posted, InvoiceStatus::Partial, InvoiceStatus::Paid], true)) {
            throw ValidationException::withMessages(['from_invoice_id' => __('Only a posted invoice can issue a refund.')]);
        }
    }

    private function assertRefundablePayment(CustomerReceipt $payment, string $refundDate): void
    {
        $error = match (true) {
            $payment->status !== ReceiptStatus::Posted => __('Only a posted payment can be refunded.'),
            $payment->isRefund() || (int) $payment->amount_cents <= 0 => __('A refund can\'t itself be refunded.'),
            $payment->isForeignCurrency() => __('Refunding a foreign-currency payment isn\'t supported yet.'),
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(['refunded_receipt_id' => $error]);
        }

        $paidOn = $payment->receipt_date->toDateString();

        if ($refundDate < $paidOn) {
            throw ValidationException::withMessages(['refund_date' => __('A refund can\'t be dated before the payment it refunds (:date).', ['date' => $paidOn])]);
        }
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

    private function defaultMemo(CreditMemo|CustomerReceipt $source): string
    {
        return $source instanceof CreditMemo
            ? __('Refund of credit memo :no', ['no' => $source->credit_memo_no])
            : __('Refund of overpayment on :no', ['no' => $source->receipt_no]);
    }

    private function company(): Company
    {
        return app('current_company');
    }
}
