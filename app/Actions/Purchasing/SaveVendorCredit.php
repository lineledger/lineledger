<?php

namespace App\Actions\Purchasing;

use App\Actions\Sales\SalesLineBuilder;
use App\Enums\VendorCreditStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\TaxCode;
use App\Models\VendorCredit;
use App\Services\Currency\FixedExchangeRate;
use App\Services\Posting\DocumentContactGuard;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\TaxCalculator;
use App\Services\Tax\TaxAgencyGuard;
use App\Support\Accounting\DocumentExchangeRate;
use App\Support\Accounting\KeptLineAmounts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Builds or updates a vendor credit header and its line items, recalculating
 * totals. Shared by the Livewire form and the API. Does NOT post — the caller
 * decides whether to hand the result to VendorCreditPoster.
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   contact_id:         int
 *   vendor_credit_no:   ?string  (null → auto-generated)
 *   vendor_credit_date: string
 *   memo:               ?string
 *   vendor_message:     ?string
 *   fx_rate:            ?string  (foreign credit only: its own exchange rate, home units
 *                                per 1 foreign unit; null → keep the saved rate, or lock
 *                                the rate on file when it first posts)
 *   lines: array<int, array{
 *     item_id: ?int, account_id: int, description: ?string, service_date: ?string,
 *     quantity: string|int|float, unit_price_cents: int,
 *     line_discount_cents: ?int, line_discount_pct: ?string, tax_code_id: ?int,
 *     class_id: ?int, location_id: ?int
 *   }>
 */
final class SaveVendorCredit
{
    public function __construct(
        protected DocumentNumberGenerator $numbers,
        protected TaxCalculator $taxCalculator,
        protected FixedExchangeRate $fixedRates,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  ?Model  $madeFrom  the document a new one is made from, whose line amounts it keeps ({@see KeptLineAmounts})
     */
    public function handle(array $data, ?VendorCredit $credit = null, ?Model $madeFrom = null): VendorCredit
    {
        return DB::transaction(function () use ($data, $credit, $madeFrom): VendorCredit {
            $company = app('current_company');

            $header = [
                'contact_id' => $data['contact_id'],
                'vendor_credit_date' => CarbonImmutable::parse($data['vendor_credit_date'])->toDateString(),
                'memo' => $data['memo'] ?? null,
                'vendor_message' => $data['vendor_message'] ?? null,
            ];

            // The number is user-editable, so a correction has to reach an existing
            // vendor credit too — not just the create below. filled() keeps a partial update
            // that omits the key from blanking the current number.
            if (filled($data['vendor_credit_no'] ?? null)) {
                $header['vendor_credit_no'] = $data['vendor_credit_no'];
            }

            // A vendor credit keeps the currency it was created in. A rate sent
            // with it is this credit's own; one already saved stays unless
            // replaced.
            $existing = $credit && $credit->exists ? $credit : null;
            app(DocumentContactGuard::class)->ensureCanMove($existing, (int) $data['contact_id']);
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
                $credit = $existing;
                $credit->update($header);
            } else {
                $credit = VendorCredit::create($header + [
                    'vendor_credit_no' => $data['vendor_credit_no']
                        ?? $this->numbers->next($company, VendorCredit::class, 'vendor_credit_no', 'VC'),
                    'status' => VendorCreditStatus::Draft,
                    // Without a rate of its own, the rate on file is locked
                    // when it first posts.
                    'currency_code' => $currencyCode,
                ]);
            }

            // Subtotal, Discount and Payment items belong to sales forms only.
            app(SalesLineBuilder::class)->lineTypes($data['lines'] ?? [], null);

            $credit->rememberTaxCodesBeingReplaced();
            $kept = KeptLineAmounts::of($existing ?? $madeFrom);
            $credit->lines()->delete();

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
                    kept: $kept,
                );

                $credit->lines()->create([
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

            $credit->refresh();
            $credit->recalculateTotals();

            // Rejected inside this transaction: a posted credit whose recoverable
            // tax has no agency could not be reposted, so nothing is written.
            if ($credit->journal_entry_id !== null) {
                TaxAgencyGuard::ensurePurchaseTaxCanPost($credit->lines);
            }

            return $credit;
        });
    }

    /**
     * The credit's currency: an explicit override, else the vendor's currency.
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
