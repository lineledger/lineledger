<?php

namespace App\Actions\Sales;

use App\Enums\SalesReceiptStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\SalesReceipt;
use App\Models\TaxCode;
use App\Services\Currency\FixedExchangeRate;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\TaxCalculator;
use App\Services\Tax\TaxAgencyGuard;
use App\Support\Accounting\DocumentExchangeRate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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
 *   lines: array<int, array{
 *     item_id: ?int, account_id: int, description: ?string, service_date: ?string,
 *     quantity: string|int|float, unit_price_cents: int, line_discount_cents: ?int,
 *     line_discount_pct: ?string, tax_code_id: ?int, class_id: ?int, location_id: ?int,
 *     fund_id: ?int
 *   }>
 */
final class SaveSalesReceipt
{
    public function __construct(
        protected DocumentNumberGenerator $numbers,
        protected TaxCalculator $taxCalculator,
        protected FixedExchangeRate $fixedRates,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?SalesReceipt $receipt = null): SalesReceipt
    {
        return DB::transaction(function () use ($data, $receipt): SalesReceipt {
            $company = app('current_company');
            $receiptDate = CarbonImmutable::parse($data['receipt_date']);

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
            $existing = $receipt && $receipt->exists ? $receipt : null;
            $currencyCode = $existing
                ? $existing->getAttribute('currency_code')
                : $this->resolveCurrencyCode($company, $data);

            $header += DocumentExchangeRate::columns(
                ! $company->isHomeCurrency($currencyCode),
                $data['fx_rate'] ?? null,
                $existing?->getAttribute('fx_rate'),
                fixedReason: $this->fixedRates->reason($existing),
            );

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

            $receipt->lines()->delete();

            foreach (array_values($data['lines']) as $index => $line) {
                $taxCode = isset($line['tax_code_id'])
                    ? TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->find($line['tax_code_id'])
                    : null;

                $secondaryTaxCode = isset($line['secondary_tax_code_id'])
                    ? TaxCode::withoutGlobalScopes()->where('company_id', $company->id)->find($line['secondary_tax_code_id'])
                    : null;

                $totals = $this->taxCalculator->line(
                    (string) $line['quantity'],
                    (int) $line['unit_price_cents'],
                    $taxCode,
                    (int) ($line['line_discount_cents'] ?? 0),
                    $line['line_discount_pct'] ?? null,
                    0,
                    null,
                    $secondaryTaxCode,
                );

                $receipt->lines()->create([
                    'description' => $line['description'] ?? null,
                    'service_date' => ! empty($line['service_date'])
                        ? CarbonImmutable::parse($line['service_date'])->toDateString()
                        : null,
                    'quantity' => $line['quantity'],
                    'unit_price_cents' => (int) $line['unit_price_cents'],
                    'line_discount_cents' => $totals['discount_cents'],
                    'line_discount_pct' => $line['line_discount_pct'] ?? null,
                    'account_id' => $line['account_id'],
                    'item_id' => $line['item_id'] ?? null,
                    'tax_code_id' => $taxCode?->id,
                    'secondary_tax_code_id' => $secondaryTaxCode?->id,
                    'line_subtotal_cents' => $totals['subtotal_cents'],
                    'line_tax_cents' => $totals['tax_cents'],
                    'secondary_tax_cents' => $totals['secondary_tax_cents'],
                    'line_total_cents' => $totals['total_cents'],
                    'line_order' => $index,
                    'class_id' => $line['class_id'] ?? null,
                    'location_id' => $line['location_id'] ?? null,
                    'fund_id' => $line['fund_id'] ?? null,
                ]);
            }

            $receipt->refresh();
            $receipt->recalculateTotals();

            // Rejected inside this transaction: a posted receipt whose tax has no
            // agency could not be reposted, so nothing is written.
            if ($receipt->journal_entry_id !== null) {
                TaxAgencyGuard::ensureSaleTaxCanPost($receipt->lines);
            }

            return $receipt;
        });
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
