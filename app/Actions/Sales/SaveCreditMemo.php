<?php

namespace App\Actions\Sales;

use App\Enums\CreditMemoStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\TaxCode;
use App\Services\Currency\FixedExchangeRate;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\TaxCalculator;
use App\Services\Tax\TaxAgencyGuard;
use App\Support\Accounting\DocumentExchangeRate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Builds or updates a credit memo header and its line items, recalculating
 * totals. Shared by the Livewire form and the API. Does NOT post — the caller
 * decides whether to hand the result to CreditMemoPoster.
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   contact_id:       int
 *   sales_rep_id:     ?int     (employee credited with the sale)
 *   credit_memo_no:   ?string  (null → auto-generated)
 *   credit_memo_date: string
 *   memo:             ?string
 *   customer_message: ?string
 *   fx_rate:          ?string  (foreign credit memo only: its own exchange rate, home
 *                              units per 1 foreign unit; null → keep the saved rate, or
 *                              lock the rate on file when it first posts)
 *   lines: array<int, array{
 *     item_id: ?int, account_id: int, description: ?string, service_date: ?string,
 *     quantity: string|int|float, unit_price_cents: int,
 *     line_discount_cents: ?int, line_discount_pct: ?string, tax_code_id: ?int,
 *     class_id: ?int, location_id: ?int
 *   }>
 */
final class SaveCreditMemo
{
    public function __construct(
        protected DocumentNumberGenerator $numbers,
        protected TaxCalculator $taxCalculator,
        protected CreditMemoPoster $poster,
        protected FixedExchangeRate $fixedRates,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?CreditMemo $memo = null): CreditMemo
    {
        return DB::transaction(function () use ($data, $memo): CreditMemo {
            $company = app('current_company');

            $header = [
                'contact_id' => $data['contact_id'],
                'sales_rep_id' => $data['sales_rep_id'] ?? null,
                'credit_memo_date' => CarbonImmutable::parse($data['credit_memo_date'])->toDateString(),
                'memo' => $data['memo'] ?? null,
                'customer_message' => $data['customer_message'] ?? null,
            ];

            // The number is user-editable, so a correction has to reach an existing
            // credit memo too — not just the create below. filled() keeps a partial update
            // that omits the key from blanking the current number.
            if (filled($data['credit_memo_no'] ?? null)) {
                $header['credit_memo_no'] = $data['credit_memo_no'];
            }

            // A credit memo keeps the currency it was created in. A rate sent
            // with it is this memo's own; one already saved stays unless replaced.
            $existing = $memo && $memo->exists ? $memo : null;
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
                $memo = $existing;
                $memo->update($header);
            } else {
                $memo = CreditMemo::create($header + [
                    'credit_memo_no' => $data['credit_memo_no']
                        ?? $this->numbers->next($company, CreditMemo::class, 'credit_memo_no', 'CM'),
                    'status' => CreditMemoStatus::Draft,
                    // Fixed at creation. Without a rate of its own, the rate on
                    // file is locked when it first posts.
                    'currency_code' => $currencyCode,
                ]);
            }

            $memo->lines()->delete();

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

                $memo->lines()->create([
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
                ]);
            }

            $memo->refresh();
            $memo->recalculateTotals();

            // Rejected inside this transaction, so an edit that would take a
            // refunded credit memo below its refunds writes nothing at all. Nor
            // does one whose tax has no agency, which could not be reposted.
            if ($memo->journal_entry_id !== null) {
                $this->poster->ensureTotalCoversRefunds($memo);
                TaxAgencyGuard::ensureSaleTaxCanPost($memo->lines);
            }

            return $memo;
        });
    }

    /**
     * The memo's currency: an explicit override, else the contact's currency.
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
