<?php

namespace App\Actions\Sales;

use App\Enums\InvoiceStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\PaymentTerm;
use App\Models\TaxCode;
use App\Services\Currency\FixedExchangeRate;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\TaxCalculator;
use App\Services\Tax\TaxAgencyGuard;
use App\Support\Accounting\DocumentExchangeRate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Builds or updates an invoice header and its line items, recalculating totals.
 * Shared by the Livewire form and the API. Does NOT post — the caller decides
 * whether to hand the result to InvoicePoster.
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   contact_id:       int
 *   sales_rep_id:     ?int     (employee credited with the sale)
 *   sales_order_id:   ?int     (set once at creation when fulfilling a sales order)
 *   invoice_no:       ?string  (null → auto-generated)
 *   invoice_date:     string
 *   due_date:         ?string  (null → derived from terms, else invoice_date)
 *   ship_date:        ?string
 *   ship_via:         ?string
 *   fob:              ?string
 *   tracking_no:      ?string
 *   customer_po:      ?string
 *   contract_contact: ?string  (who at the customer the contract was signed with)
 *   terms_id:         ?int
 *   form_style_id:    ?int     (sales-form template used when rendering the PDF)
 *   memo:             ?string
 *   customer_message: ?string
 *   fx_rate:          ?string  (foreign invoice only: its own exchange rate, home units
 *                              per 1 foreign unit; null → keep the saved rate, or lock
 *                              the rate on file when it first posts)
 *   lines: array<int, array{
 *     item_id: ?int, sales_order_line_id: ?int, account_id: int, description: ?string,
 *     service_date: ?string, quantity: string|int|float, unit_price_cents: int,
 *     line_discount_cents: ?int, line_discount_pct: ?string, tax_code_id: ?int,
 *     class_id: ?int, location_id: ?int
 *   }>
 */
final class SaveInvoice
{
    public function __construct(
        protected DocumentNumberGenerator $numbers,
        protected TaxCalculator $taxCalculator,
        protected ReceiptPoster $receipts,
        protected FixedExchangeRate $fixedRates,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Invoice $invoice = null): Invoice
    {
        return DB::transaction(function () use ($data, $invoice): Invoice {
            $company = app('current_company');
            $invoiceDate = CarbonImmutable::parse($data['invoice_date']);
            $dueDate = $this->resolveDueDate($data, $invoiceDate);

            $header = [
                'contact_id' => $data['contact_id'],
                'sales_rep_id' => $data['sales_rep_id'] ?? null,
                'invoice_date' => $invoiceDate->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'ship_date' => ! empty($data['ship_date'])
                    ? CarbonImmutable::parse($data['ship_date'])->toDateString()
                    : null,
                'ship_via' => $data['ship_via'] ?? null,
                'fob' => $data['fob'] ?? null,
                'tracking_no' => $data['tracking_no'] ?? null,
                'customer_po' => $data['customer_po'] ?? null,
                'contract_contact' => $data['contract_contact'] ?? null,
                'terms_id' => $data['terms_id'] ?? null,
                'form_style_id' => $data['form_style_id'] ?? null,
                'memo' => $data['memo'] ?? null,
                'customer_message' => $data['customer_message'] ?? null,
            ];

            // The number is user-editable, so a correction has to reach an existing
            // invoice too — not just the create below. filled() keeps a partial update
            // that omits the key from blanking the current number.
            if (filled($data['invoice_no'] ?? null)) {
                $header['invoice_no'] = $data['invoice_no'];
            }

            // An invoice keeps the currency it was created in. A rate sent with
            // it is this invoice's own; one already saved stays unless replaced,
            // and can't be while payments clear the invoice at it.
            $existing = $invoice && $invoice->exists ? $invoice : null;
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
                $invoice = $existing;
                $invoice->update($header);
            } else {
                $invoice = Invoice::create($header + [
                    'invoice_no' => $data['invoice_no']
                        ?? $this->numbers->nextInvoiceNumber($company),
                    // Set only at creation so a later edit can't wipe the link.
                    'sales_order_id' => $data['sales_order_id'] ?? null,
                    'status' => InvoiceStatus::Draft,
                    // A document transacts in the contact's currency (null = home),
                    // fixed at creation. Without a rate of its own, the rate on
                    // file is locked when it first posts.
                    'currency_code' => $currencyCode,
                ]);
            }

            $invoice->lines()->delete();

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
                    (int) ($line['line_markup_cents'] ?? 0),
                    $line['line_markup_pct'] ?? null,
                    $secondaryTaxCode,
                );

                $invoice->lines()->create([
                    'description' => $line['description'] ?? null,
                    'service_date' => ! empty($line['service_date'])
                        ? CarbonImmutable::parse($line['service_date'])->toDateString()
                        : null,
                    'quantity' => $line['quantity'],
                    'unit_price_cents' => (int) $line['unit_price_cents'],
                    'line_discount_cents' => $totals['discount_cents'],
                    'line_discount_pct' => $line['line_discount_pct'] ?? null,
                    'line_markup_cents' => $totals['markup_cents'],
                    'line_markup_pct' => $line['line_markup_pct'] ?? null,
                    'account_id' => $line['account_id'],
                    'item_id' => $line['item_id'] ?? null,
                    'sales_order_line_id' => $line['sales_order_line_id'] ?? null,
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

            $invoice->refresh();

            // Document-level discount: a percent of the pre-discount subtotal, or a
            // fixed amount. Clamped to the subtotal so it can never invert the total.
            $subtotal = (int) $invoice->lines->sum('line_subtotal_cents');
            $docPct = $data['document_discount_pct'] ?? null;
            $docDiscount = $docPct !== null && $docPct !== ''
                ? (int) round($subtotal * (float) $docPct / 100)
                : (int) ($data['document_discount_cents'] ?? 0);
            $docDiscount = max(0, min($docDiscount, $subtotal));

            $invoice->forceFill([
                'document_discount_pct' => $docPct !== null && $docPct !== '' ? $docPct : null,
                'document_discount_cents' => $docDiscount,
            ])->save();

            $invoice->recalculateTotals();

            // Rejected inside this transaction, so an edit to a paid invoice that
            // would drop it below its receipts writes nothing at all. Nor does one
            // whose tax has no agency, which could not be reposted.
            if ($invoice->journal_entry_id !== null) {
                $this->receipts->ensureTotalCoversApplications($invoice);
                TaxAgencyGuard::ensureSaleTaxCanPost($invoice->lines);
            }

            return $invoice;
        });
    }

    /**
     * The document's currency: an explicit override, else the contact's currency.
     * Returns null for the home currency so single-currency invoices stay null.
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

    /**
     * @param  array<string, mixed>  $data
     */
    protected function resolveDueDate(array $data, CarbonImmutable $invoiceDate): CarbonImmutable
    {
        if (! empty($data['due_date'])) {
            return CarbonImmutable::parse($data['due_date']);
        }

        if (! empty($data['terms_id'])) {
            $term = PaymentTerm::find($data['terms_id']);
            if ($term) {
                return $term->dueDateFrom($invoiceDate);
            }
        }

        return $invoiceDate;
    }
}
