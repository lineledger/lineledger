<?php

namespace App\Actions\Sales;

use App\Enums\InvoiceStatus;
use App\Enums\SalesDocumentKind;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\PaymentTerm;
use App\Services\Currency\FixedExchangeRate;
use App\Services\Inventory\LinesBeforeEdit;
use App\Services\Posting\DocumentContactGuard;
use App\Services\Posting\DocumentCurrencyGuard;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\ReceiptPoster;
use App\Services\Tax\TaxAgencyGuard;
use App\Support\Access\PaymentLineAccess;
use App\Support\Accounting\DocumentExchangeRate;
use App\Support\Accounting\KeptLineAmounts;
use App\Support\Accounting\OrderLineLinks;
use App\Support\Sales\DocumentDiscount;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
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
 *   currency_code:    ?string  (the currency the amounts are in, when it is known: refused
 *                              unless it is the customer's own, see DocumentCurrencyGuard)
 *   fx_rate:          ?string  (foreign invoice only: its own exchange rate, home units
 *                              per 1 foreign unit; null → keep the saved rate, or lock
 *                              the rate on file when it first posts)
 *   prices_include_tax: ?bool  (the lines' prices are gross and the tax is taken out of
 *                              them; absent or null → false on a new invoice, unchanged
 *                              on an existing one)
 *   document_discount_pct:   ?string (a discount on the whole invoice; wins over the amount)
 *   document_discount_cents: ?int    (the same as a fixed amount)
 *   document_discount_reduces_tax: ?bool (true moves an invoice saved before 1.6.0, whose tax was
 *                              worked out before its discount, to tax after the discount; it moves
 *                              by itself when its discount changes. A new invoice always has its
 *                              tax worked out after the discount: {@see DocumentDiscount})
 *   lines: array<int, array{
 *     item_id: ?int, sales_order_line_id: ?int, account_id: int, description: ?string,
 *     service_date: ?string, quantity: string|int|float, unit_price_cents: int,
 *     line_discount_cents: ?int, line_discount_pct: ?string, tax_code_id: ?int,
 *     tax_override_cents: ?int, secondary_tax_code_id: ?int,
 *     secondary_tax_override_cents: ?int, class_id: ?int, location_id: ?int
 *   }>
 *
 * sales_order_line_id is the order line this line invoices. On an update it can be
 * left out: the line keeps the link of the one it replaces ({@see OrderLineLinks}).
 *
 * line_discount_pct wins over line_discount_cents; the amount alone is a fixed
 * amount off the line. tax_override_cents / secondary_tax_override_cents, when
 * non-null, is the tax for that tax code as stated ({@see SalesLineBuilder}).
 */
final class SaveInvoice
{
    /**
     * Header fields an update may leave out of $data, and they then stay as saved: the
     * API has no field for some of them. Null clears one.
     */
    private const array KEPT_WHEN_LEFT_OUT = [
        'sales_rep_id', 'ship_date', 'ship_via', 'fob', 'tracking_no', 'customer_po',
        'contract_contact', 'terms_id', 'form_style_id', 'memo', 'customer_message',
    ];

    public function __construct(
        protected SalesLineBuilder $lineBuilder,
        protected DocumentNumberGenerator $numbers,
        protected ReceiptPoster $receipts,
        protected FixedExchangeRate $fixedRates,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  Model|KeptLineAmounts|null  $madeFrom  the estimate a new invoice is made from, or what it takes of a sales order: it comes to what that quoted
     */
    public function handle(array $data, ?Invoice $invoice = null, Model|KeptLineAmounts|null $madeFrom = null): Invoice
    {
        return DB::transaction(function () use ($data, $invoice, $madeFrom): Invoice {
            $company = app('current_company');
            $invoiceDate = CarbonImmutable::parse($data['invoice_date']);
            $existing = $invoice && $invoice->exists ? $invoice : null;

            if ($existing) {
                $data += $existing->only(self::KEPT_WHEN_LEFT_OUT) + $this->keptDiscount($data, $existing);
            }

            $dueDate = $this->resolveDueDate($data, $invoiceDate, $existing);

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
            app(DocumentContactGuard::class)->ensureCanMove($existing, (int) $data['contact_id']);
            app(DocumentCurrencyGuard::class)->ensureOwnCurrency($company, $existing, (int) $data['contact_id'], $data['currency_code'] ?? null);
            $currencyCode = $existing
                ? $existing->getAttribute('currency_code')
                : $this->resolveCurrencyCode($company, $data);

            $header += DocumentExchangeRate::columns(
                ! $company->isHomeCurrency($currencyCode),
                $data['fx_rate'] ?? null,
                $existing?->getAttribute('fx_rate'),
                fixedReason: $this->fixedRates->reason($existing),
            );

            // Read before the header and the lines they depend on are rewritten.
            $kept = KeptLineAmounts::of($existing ?? $madeFrom);
            $discount = DocumentDiscount::forInvoice(
                $existing,
                $data['document_discount_pct'] ?? null,
                (int) ($data['document_discount_cents'] ?? 0),
                (bool) ($data['document_discount_reduces_tax'] ?? false),
            );

            $pricesIncludeTax = $this->lineBuilder->pricesIncludeTax($data, $existing);
            $header['prices_include_tax'] = $pricesIncludeTax;
            $header['document_discount_reduces_tax'] = $discount->reducesTax;

            $savedLines = $existing?->lines()->get() ?? [];
            $paymentsMove = $existing !== null && PaymentLineAccess::headerChanges($existing, $header);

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

            $lines = OrderLineLinks::forInvoice($invoice, $data['lines']);
            $rows = PaymentLineAccess::ensureMayApply(
                $savedLines,
                $this->lineBuilder->build($lines, SalesDocumentKind::Invoice, true, ['sales_order_line_id'], $pricesIncludeTax, $kept, $discount),
                $paymentsMove,
            );

            $invoice->rememberTaxCodesBeingReplaced();
            app(LinesBeforeEdit::class)->note($invoice);
            $invoice->lines()->delete();
            // Lines are rewritten without touching the header: move its version.
            if (! $invoice->wasRecentlyCreated) {
                $invoice->bumpRowVersion();
            }

            foreach ($rows as $row) {
                $invoice->lines()->create($row);
            }

            $invoice->refresh();

            // A discount on the whole invoice comes off the total and posts to Sales
            // Discounts; the lines' tax was worked out after it, above.
            $invoice->forceFill([
                'document_discount_pct' => $discount->percent,
                'document_discount_cents' => $discount->cents(
                    (int) $invoice->lines->sum('line_subtotal_cents'),
                    (int) $invoice->lines->sum('line_tax_cents') + (int) $invoice->lines->sum('secondary_tax_cents'),
                    (int) $invoice->lines->sum('line_total_cents'),
                    $pricesIncludeTax,
                ),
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
     * The invoice's currency is its customer's, null for the home currency so
     * single-currency invoices stay null. A currency named with it has been held
     * to that ({@see DocumentCurrencyGuard}).
     *
     * @param  array<string, mixed>  $data
     */
    protected function resolveCurrencyCode(Company $company, array $data): ?string
    {
        $code = Contact::find($data['contact_id'])?->currency_code;

        if ($code === null || $company->isHomeCurrency($code)) {
            return null;
        }

        return mb_strtoupper($code);
    }

    /**
     * The discount on the whole invoice, when an update says nothing about it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function keptDiscount(array $data, Invoice $existing): array
    {
        if (array_key_exists('document_discount_pct', $data) || array_key_exists('document_discount_cents', $data)) {
            return [];
        }

        return $existing->document_discount_pct !== null
            ? ['document_discount_pct' => $existing->document_discount_pct]
            : ['document_discount_cents' => array_sum($existing->documentDiscountShares())];
    }

    /**
     * The due date given, else the terms' from the invoice date. An update that gives
     * none keeps the saved one while the date and terms it follows stay the same.
     *
     * @param  array<string, mixed>  $data
     */
    protected function resolveDueDate(array $data, CarbonImmutable $invoiceDate, ?Invoice $existing = null): CarbonImmutable
    {
        if (! empty($data['due_date'])) {
            return CarbonImmutable::parse($data['due_date']);
        }

        if (
            $existing?->due_date !== null
            && ! array_key_exists('due_date', $data)
            && $existing->invoice_date?->toDateString() === $invoiceDate->toDateString()
            && (int) $existing->terms_id === (int) ($data['terms_id'] ?? 0)
        ) {
            return CarbonImmutable::parse($existing->due_date);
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
