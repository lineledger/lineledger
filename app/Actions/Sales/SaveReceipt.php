<?php

namespace App\Actions\Sales;

use App\Enums\ReceiptStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Services\Currency\FixedExchangeRate;
use App\Services\Posting\DepositedReceipts;
use App\Services\Posting\DocumentContactGuard;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\InvoicePaymentLineSync;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\ReceiptRowLocks;
use App\Support\Accounting\PaymentExchangeRate;
use Carbon\CarbonImmutable;

/**
 * Builds or updates a customer receipt header and its invoice applications.
 * Shared by the Livewire form and the API. Does NOT post — the caller decides
 * whether to hand the result to ReceiptPoster.
 *
 * On an update the returned receipt remembers which invoices (and contact) it
 * applied to BEFORE the rewrite — see CustomerReceipt::previousApplicationInvoiceIds()
 * — so ReceiptPoster::repost() can recompute the invoices this receipt no
 * longer pays. Without that, moving a receipt from one invoice to another left
 * the old invoice's paid amount and status stale.
 *
 * A refund receipt can't be edited here (remove it and record it again), and a
 * payment that has been refunded can't change customer or drop its unapplied
 * credit below what was refunded from it.
 *
 * Every application is checked before anything is written
 * (ReceiptPoster::ensureApplicationsPayable()): it must be to a posted invoice
 * of this organization and this customer, in the receipt's currency, for no more
 * than the invoice still owes. What the receipt doesn't apply stays on account
 * as customer credit.
 *
 * A receipt in a foreign currency may carry fx_rate, the rate the bank used
 * (home units per 1 foreign unit, above zero, at most 8 decimals). It is saved
 * on this receipt only, with the home value it gives, and never touches the
 * organization's exchange rates. Sent again on an edit it replaces the saved
 * rate; left out, the saved rate stays, or the poster locks the rate on file
 * for the receipt date the first time the receipt posts. A rate sent for a
 * home-currency receipt is refused ({@see PaymentExchangeRate}).
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   contact_id:            int
 *   receipt_no:            ?string  (null → auto-generated)
 *   receipt_date:          string
 *   deposit_to_account_id: int
 *   payment_method_id:     ?int
 *   reference:             ?string
 *   amount_cents:          int
 *   fx_rate:               ?string  (foreign-currency receipts only; null → keep or look up)
 *   memo:                  ?string
 *   applications: array<int, array{invoice_id: int, amount_cents: int}>
 */
final class SaveReceipt
{
    public function __construct(
        protected DocumentNumberGenerator $numbers,
        protected ReceiptPoster $poster,
        protected FixedExchangeRate $fixedRates,
        protected DepositedReceipts $depositedReceipts,
        protected ReceiptRowLocks $locks,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws PostingValidationException
     */
    public function handle(array $data, ?CustomerReceipt $receipt = null): CustomerReceipt
    {
        $existing = $receipt && $receipt->exists ? $receipt : null;

        // An edit begins by locking the payment's row, as a refund of it and a
        // deposit taking it do, so an edit and a new refund can't both spend the
        // same unapplied credit, and no deposit takes it halfway through. What
        // $existing holds from there on is what the locked row holds.
        return $this->locks->transaction($existing, function () use ($data, $existing): CustomerReceipt {
            $company = app('current_company');

            $header = [
                'contact_id' => $data['contact_id'],
                'receipt_date' => CarbonImmutable::parse($data['receipt_date'])->toDateString(),
                'deposit_to_account_id' => $data['deposit_to_account_id'],
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'reference' => $data['reference'] ?? null,
                'amount_cents' => (int) $data['amount_cents'],
                'memo' => $data['memo'] ?? null,
            ];

            // The number is user-editable, so a correction has to reach an existing
            // receipt too — not just the create below. filled() keeps a partial update
            // that omits the key from blanking the current number.
            if (filled($data['receipt_no'] ?? null)) {
                $header['receipt_no'] = $data['receipt_no'];
            }

            $previousInvoiceIds = [];
            $previousContactId = null;
            $amountBefore = (int) $existing?->amount_cents;
            $accountBefore = (int) $existing?->deposit_to_account_id;

            if ($existing) {
                InvoicePaymentLineSync::ensureChangedThroughInvoice($existing);

                if ($existing->status === ReceiptStatus::Void) {
                    throw new PostingValidationException(__('The document is already voided, so it can\'t be voided, posted or edited again.'));
                }

                if ($existing->isRefund()) {
                    throw new PostingValidationException(__('A refund can\'t be edited. Remove it and record it again.'));
                }

                if ((int) $data['contact_id'] !== (int) $existing->contact_id && $existing->hasLiveRefunds()) {
                    throw new PostingValidationException(__('This payment has been refunded, so it can\'t move to another customer. Remove its refunds first.'));
                }

                app(DocumentContactGuard::class)->ensureCanMove($existing, (int) $data['contact_id']);
            }

            // A receipt keeps the currency it was created in. A rate sent with it
            // is this receipt's own; one already saved stays unless replaced.
            $currencyCode = $existing
                ? $existing->currency_code
                : $this->resolveCurrencyCode($company, $data);

            // Before anything is written: each application must be to a posted
            // invoice of this organization and this customer, in this receipt's
            // currency and within what it still owes — whatever the form, the
            // API or any other caller sent.
            $this->poster->ensureApplicationsPayable((int) $company->id, (int) $data['contact_id'], $currencyCode, $data['applications'] ?? [], $existing);

            $header += PaymentExchangeRate::columns(
                ! $company->isHomeCurrency($currencyCode),
                $data['fx_rate'] ?? null,
                $existing?->getAttribute('fx_rate'),
                $header['amount_cents'],
                $this->fixedRates->reason($existing),
            );

            if ($existing) {
                $receipt = $existing;
                $previousInvoiceIds = $receipt->applications()->pluck('invoice_id')->map(fn ($id) => (int) $id)->all();
                $previousContactId = (int) $receipt->contact_id;
                $receipt->update($header);
            } else {
                $receipt = CustomerReceipt::create($header + [
                    'receipt_no' => $data['receipt_no']
                        ?? $this->numbers->next($company, CustomerReceipt::class, 'receipt_no', 'REC'),
                    'status' => ReceiptStatus::Draft,
                    'currency_code' => $currencyCode,
                ]);
            }

            $receipt->applications()->delete();
            // Lines are rewritten without touching the header: move its version.
            if (! $receipt->wasRecentlyCreated) {
                $receipt->bumpRowVersion();
            }

            foreach ($data['applications'] ?? [] as $application) {
                $receipt->applications()->create([
                    'invoice_id' => $application['invoice_id'],
                    'amount_cents' => (int) $application['amount_cents'],
                ]);
            }

            $saved = $receipt->fresh(['applications']);

            // A deposit that holds the payment has banked its amount out of the
            // account it was received into: neither can change under it.
            if ($existing) {
                $this->depositedReceipts->ensureUnchangedWhileHeld($saved, $amountBefore, $accountBefore);
            }

            $this->poster->ensureAmountCoversRefunds($saved);

            return $saved->rememberPreviousApplications($previousInvoiceIds, $previousContactId);
        }, rerun: true);
    }

    /**
     * The receipt's currency: an explicit override, else the contact's currency.
     * Null for the home currency.
     *
     * @param  array<string, mixed>  $data
     */
    protected function resolveCurrencyCode(Company $company, array $data): ?string
    {
        $code = $data['currency_code'] ?? Contact::find($data['contact_id'])?->currency_code;

        if ($code === null || $company->isHomeCurrency($code)) {
            return null;
        }

        return mb_strtoupper($code);
    }
}
