<?php

namespace App\Actions\Sales;

use App\Enums\SalesDocumentKind;
use App\Enums\SalesReceiptStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Company;
use App\Models\Contact;
use App\Models\SalesReceipt;
use App\Services\Currency\FixedExchangeRate;
use App\Services\Inventory\LinesBeforeEdit;
use App\Services\Posting\DepositedReceipts;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\ReceiptRowLocks;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\SalesReceiptRefunds;
use App\Services\Tax\TaxAgencyGuard;
use App\Support\Accounting\AccountForeignCurrency;
use App\Support\Accounting\DocumentExchangeRate;
use App\Support\Accounting\KeptLineAmounts;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Builds or updates a sales-receipt header and its line items, recalculating
 * totals. Shared by the Livewire form and the API. Does NOT post — the caller
 * decides whether to hand the result to {@see SalesReceiptPoster}.
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   contact_id:            ?int   (optional — a walk-in cash sale needs no customer)
 *   sales_receipt_no:      ?string (null → auto-generated SR-000001)
 *   receipt_date:          string
 *   deposit_to_account_id: int     (Undeposited Funds or a bank account)
 *   payment_method_id:     ?int
 *   reference:             ?string (cheque #, auth code, …)
 *   memo:                 ?string
 *   currency_code:        ?string
 *   fx_rate:              ?string (foreign receipt only: its own exchange rate, home
 *                                 units per 1 foreign unit; null → keep the saved rate,
 *                                 or lock the rate on file when it first posts)
 *   prices_include_tax:   ?bool   (the lines' prices are gross and the tax is taken out
 *                                 of them; absent or null → false on a new receipt,
 *                                 unchanged on an existing one)
 *   lines: array<int, array{
 *     item_id: ?int, account_id: int, description: ?string, service_date: ?string,
 *     quantity: string|int|float, unit_price_cents: int, line_discount_cents: ?int,
 *     line_discount_pct: ?string, tax_code_id: ?int, tax_override_cents: ?int,
 *     secondary_tax_code_id: ?int, secondary_tax_override_cents: ?int,
 *     class_id: ?int, location_id: ?int, fund_id: ?int
 *   }>
 *
 * line_discount_pct wins over line_discount_cents; the amount alone is a fixed
 * amount off the line. tax_override_cents / secondary_tax_override_cents, when
 * non-null, is the tax for that tax code as stated ({@see SalesLineBuilder}).
 */
final class SaveSalesReceipt
{
    /**
     * Header fields an update may leave out of $data, and they then stay as saved. Null
     * clears one.
     */
    private const array KEPT_WHEN_LEFT_OUT = ['contact_id', 'payment_method_id', 'reference', 'memo'];

    public function __construct(
        protected SalesLineBuilder $lineBuilder,
        protected DocumentNumberGenerator $numbers,
        protected FixedExchangeRate $fixedRates,
        protected DepositedReceipts $depositedReceipts,
        protected SalesReceiptRefunds $salesReceiptRefunds,
        protected ReceiptRowLocks $locks,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?SalesReceipt $receipt = null): SalesReceipt
    {
        $existing = $receipt && $receipt->exists ? $receipt : null;

        // An edit begins by locking the receipt's row, as a deposit does before
        // it takes the receipt, so one can't take it halfway through. What
        // $existing holds from there on is what the locked row holds.
        return $this->locks->transaction($existing, function () use ($data, $existing): SalesReceipt {
            if ($existing?->status === SalesReceiptStatus::Void) {
                throw new PostingValidationException(__('The document is already voided, so it can\'t be voided, posted or edited again.'));
            }

            $company = app('current_company');
            $receiptDate = CarbonImmutable::parse($data['receipt_date']);

            if ($existing) {
                $data += $existing->only(self::KEPT_WHEN_LEFT_OUT);
            }

            $header = [
                'contact_id' => $data['contact_id'] ?? null,
                'receipt_date' => $receiptDate->toDateString(),
                'deposit_to_account_id' => $data['deposit_to_account_id'],
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'reference' => $data['reference'] ?? null,
                'memo' => $data['memo'] ?? null,
            ];

            // The number is user-editable, so a correction has to reach an existing
            // sales receipt too — not just the create below. filled() keeps a partial update
            // that omits the key from blanking the current number.
            if (filled($data['sales_receipt_no'] ?? null)) {
                $header['sales_receipt_no'] = $data['sales_receipt_no'];
            }

            // A sales receipt keeps the currency it was created in. A rate sent
            // with it is this receipt's own; one already saved stays unless
            // replaced, and can't be while a deposit holds the receipt.
            $currencyCode = $existing
                ? $existing->getAttribute('currency_code')
                : $this->resolveCurrencyCode($company, $data);

            $this->ensureAccountTakesCurrency($company, $data['deposit_to_account_id'], $currencyCode);

            // What a deposit holding this receipt has banked: its total, out of
            // the account it was received into.
            $totalBefore = (int) $existing?->total_cents;
            $accountBefore = (int) $existing?->deposit_to_account_id;
            $customerBefore = (int) $existing?->contact_id;

            $header += DocumentExchangeRate::columns(
                ! $company->isHomeCurrency($currencyCode),
                $data['fx_rate'] ?? null,
                $existing?->getAttribute('fx_rate'),
                fixedReason: $this->fixedRates->reason($existing),
            );

            // Read before the header and the lines they depend on are rewritten.
            $kept = KeptLineAmounts::of($existing);
            $pricesIncludeTax = $this->lineBuilder->pricesIncludeTax($data, $existing);
            $header['prices_include_tax'] = $pricesIncludeTax;

            if ($existing) {
                $receipt = $existing;
                $receipt->update($header);
            } else {
                $receipt = SalesReceipt::create($header + [
                    'sales_receipt_no' => $data['sales_receipt_no']
                        ?? $this->numbers->next($company, SalesReceipt::class, 'sales_receipt_no', 'SR'),
                    'status' => SalesReceiptStatus::Draft,
                    // Fixed at creation. Without a rate of its own, the rate on
                    // file is locked when it first posts.
                    'currency_code' => $currencyCode,
                ]);
            }

            $receipt->rememberTaxCodesBeingReplaced();
            app(LinesBeforeEdit::class)->note($receipt);
            $receipt->lines()->delete();
            // Lines are rewritten without touching the header: move its version.
            if (! $receipt->wasRecentlyCreated) {
                $receipt->bumpRowVersion();
            }

            foreach ($this->lineBuilder->build($data['lines'], SalesDocumentKind::SalesReceipt, false, ['fund_id'], $pricesIncludeTax, $kept) as $row) {
                $receipt->lines()->create($row);
            }

            $receipt->refresh();
            $receipt->recalculateTotals();

            // Refused inside this transaction, so an edit that would leave a
            // deposit banking another amount than the receipt's writes nothing.
            if ($existing) {
                $this->depositedReceipts->ensureUnchangedWhileHeld($receipt, $totalBefore, $accountBefore);

                // Nor may it shrink below what has been refunded from it: the
                // refunds would pay back more than the sale took in. Nor move
                // past the day it was refunded, nor to another customer.
                $this->salesReceiptRefunds->ensureTotalCoversRefunds($receipt);
                $this->salesReceiptRefunds->ensureNotDatedAfterRefunds($receipt);

                if ((int) $receipt->contact_id !== $customerBefore) {
                    $this->salesReceiptRefunds->ensureCustomerKeepsRefunds($receipt);
                }

                // Nor may a posted one be left with tax that has no agency: it
                // could not be reposted.
                if ($receipt->journal_entry_id !== null) {
                    TaxAgencyGuard::ensureSaleTaxCanPost($receipt->lines);
                }
            }

            return $receipt;
        }, rerun: true);
    }

    /**
     * A bank account in a foreign currency only takes a sale in that currency.
     * Every line on such an account has to carry its currency, rate and foreign
     * amount, or revaluation books its home balance away as an unrealized loss,
     * and the receipt's entry can only supply those in the receipt's own
     * currency. (A foreign sale into a home-currency account is fine: it lands
     * at its home value.)
     *
     * @throws ValidationException
     */
    protected function ensureAccountTakesCurrency(Company $company, mixed $accountId, ?string $currencyCode): void
    {
        $accountCurrency = AccountForeignCurrency::of($company, $accountId);
        $receiptCurrency = mb_strtoupper((string) ($currencyCode ?? $company->currency_code));

        if ($accountCurrency === null || $accountCurrency === $receiptCurrency) {
            return;
        }

        throw ValidationException::withMessages([
            'deposit_to_account_id' => __('That account is in :currency, so it can only take a sale in :currency. This sales receipt is in :receipt: choose an account in :receipt, or one in the home currency.', [
                'currency' => $accountCurrency,
                'receipt' => $receiptCurrency,
            ]),
        ]);
    }

    /**
     * The document's currency: an explicit override, else the contact's currency.
     * Returns null for the home currency so single-currency receipts stay null.
     *
     * @param  array<string, mixed>  $data
     */
    protected function resolveCurrencyCode(Company $company, array $data): ?string
    {
        $code = $data['currency_code']
            ?? (isset($data['contact_id']) ? Contact::find($data['contact_id'])?->currency_code : null);

        if ($code === null || $company->isHomeCurrency($code)) {
            return null;
        }

        return mb_strtoupper($code);
    }
}
