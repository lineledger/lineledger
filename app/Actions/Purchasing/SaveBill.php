<?php

namespace App\Actions\Purchasing;

use App\Actions\Sales\SalesLineBuilder;
use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\PaymentTerm;
use App\Models\TaxCode;
use App\Services\Currency\FixedExchangeRate;
use App\Services\Inventory\LinesBeforeEdit;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\DocumentContactGuard;
use App\Services\Posting\DocumentCurrencyGuard;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\TaxCalculator;
use App\Services\Tax\TaxAgencyGuard;
use App\Support\Accounting\DocumentExchangeRate;
use App\Support\Accounting\KeptLineAmounts;
use App\Support\Accounting\OrderLineLinks;
use App\Support\Tax\BusinessUseShare;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Builds or updates a bill header and its line items, recalculating totals.
 * Shared by the Livewire forms (vendor bill + employee reimbursement) and the
 * API. Does NOT post — the caller decides whether to hand the result to
 * BillPoster.
 *
 * Expected $data shape (cents-based, framework-agnostic):
 *   contact_id:       int
 *   bill_type:        ?string  'vendor'|'reimbursement' (default vendor)
 *   bill_no:          ?string  (null → auto-generated, BILL/REIM prefix by type)
 *   vendor_reference: ?string
 *   bill_date:        string
 *   due_date:         ?string  (null → derived from terms, else bill_date)
 *   terms_id:         ?int
 *   memo:             ?string
 *   currency_code:    ?string  (the currency the amounts are in, when it is known: refused
 *                              unless it is the vendor's own, see DocumentCurrencyGuard)
 *   fx_rate:          ?string  (foreign bill only: its own exchange rate, home units
 *                              per 1 foreign unit; null → keep the saved rate, or lock
 *                              the rate on file when it first posts)
 *   lines: array<int, array{
 *     item_id: ?int, purchase_order_line_id: ?int, account_id: int, description: ?string,
 *     quantity: string|int|float, unit_price_cents: int,
 *     line_discount_cents: ?int, line_discount_pct: ?string, tax_code_id: ?int,
 *     tax_override_cents: ?int, business_use_percent: string|int|float|null,
 *     class_id: ?int, location_id: ?int
 *   }>
 *
 * purchase_order_line_id is the order line this line bills. On an update it can be
 * left out: the line keeps the link of the one it replaces ({@see OrderLineLinks}).
 *
 * tax_override_cents, when non-null, is the exact tax the user typed and wins
 * over the tax code's computed amount.
 *
 * business_use_percent, when set below 100 (Expense accounts, no inventory
 * item), makes quantity × price − discount and the taxes receipt figures: the
 * line keeps the receipt's subtotal in full_amount_cents and stores only the
 * business share of the subtotal and of each tax (see {@see BusinessUseShare}).
 */
final class SaveBill
{
    /**
     * Header fields an update may leave out of $data, and they then stay as saved. Null
     * clears one.
     */
    private const array KEPT_WHEN_LEFT_OUT = ['vendor_reference', 'terms_id', 'memo'];

    public function __construct(
        protected DocumentNumberGenerator $numbers,
        protected TaxCalculator $taxCalculator,
        protected FixedExchangeRate $fixedRates,
        protected BillPaymentPoster $payments,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  Model|KeptLineAmounts|null  $madeFrom  the document a new one is made from, whose line amounts it keeps, or what it takes of a purchase order
     */
    public function handle(array $data, ?Bill $bill = null, Model|KeptLineAmounts|null $madeFrom = null): Bill
    {
        return DB::transaction(function () use ($data, $bill, $madeFrom): Bill {
            $company = app('current_company');
            $billType = isset($data['bill_type'])
                ? BillType::from($data['bill_type'])
                : ($bill?->bill_type ?? BillType::Vendor);

            $billDate = CarbonImmutable::parse($data['bill_date']);
            $existing = $bill && $bill->exists ? $bill : null;

            if ($existing) {
                $data += $existing->only(self::KEPT_WHEN_LEFT_OUT);
            }

            $dueDate = $this->resolveDueDate($data, $billDate, $existing);

            $header = [
                'contact_id' => $data['contact_id'],
                'vendor_reference' => $data['vendor_reference'] ?? null,
                'bill_date' => $billDate->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'terms_id' => $data['terms_id'] ?? null,
                'memo' => $data['memo'] ?? null,
            ];

            // The number is user-editable, so a correction has to reach an existing
            // bill too — not just the create below. filled() keeps a partial update
            // that omits the key from blanking the current number.
            if (filled($data['bill_no'] ?? null)) {
                $header['bill_no'] = $data['bill_no'];
            }

            // A bill keeps the currency it was created in. A rate sent with it
            // is this bill's own; one already saved stays unless replaced, and
            // can't be while payments clear the bill at it.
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

            if ($existing) {
                $bill = $existing;
                $bill->update($header);
            } else {
                $prefix = $billType === BillType::Reimbursement ? 'REIM' : 'BILL';

                $bill = Bill::create($header + [
                    'bill_type' => $billType,
                    'bill_no' => $data['bill_no']
                        ?? $this->numbers->next($company, Bill::class, 'bill_no', $prefix),
                    // Set only at creation so a later edit can't wipe the link to the
                    // purchase order this bill receives against.
                    'purchase_order_id' => $data['purchase_order_id'] ?? null,
                    'status' => BillStatus::Draft,
                    // A document transacts in the vendor's currency (null = home),
                    // fixed at creation. Without a rate of its own, the rate on
                    // file is locked when it first posts.
                    'currency_code' => $currencyCode,
                ]);
            }

            // Subtotal, Discount and Payment items belong to sales forms only.
            app(SalesLineBuilder::class)->lineTypes($data['lines'] ?? [], null);

            $lines = OrderLineLinks::forBill($bill, $data['lines']);

            $bill->rememberTaxCodesBeingReplaced();
            $kept = KeptLineAmounts::of($existing ?? $madeFrom);
            app(LinesBeforeEdit::class)->note($bill);
            $bill->lines()->delete();
            // Lines are rewritten without touching the header: move its version.
            if (! $bill->wasRecentlyCreated) {
                $bill->bumpRowVersion();
            }

            foreach ($lines as $index => $line) {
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
                    kept: $kept->forOrderLine($line['purchase_order_line_id'] ?? null),
                );

                // A tax amount only means something against a tax code: with no
                // code there is no agency to post it to, so the poster would skip
                // it and the rounding plug would quietly push it into an expense.
                $override = $taxCode !== null && isset($line['tax_override_cents']) ? (int) $line['tax_override_cents'] : null;
                $taxCents = $override !== null ? (int) $override : $totals['tax_cents'];

                $secondaryOverride = $secondaryTaxCode !== null && isset($line['secondary_tax_override_cents']) ? (int) $line['secondary_tax_override_cents'] : null;
                $secondaryTaxCents = $secondaryOverride !== null ? (int) $secondaryOverride : $totals['secondary_tax_cents'];

                // Everything so far is what the bill says; book the business share.
                // An inventory item's cost is the stock's, not a mixed-use expense.
                $percent = BusinessUseShare::normalize($line['business_use_percent'] ?? null);
                BusinessUseShare::assertAccount($percent, $line['account_id']);
                BusinessUseShare::assertNotStockItem($percent, $line['item_id'] ?? null);
                $subtotalCents = BusinessUseShare::of($totals['subtotal_cents'], $percent);
                $taxCents = BusinessUseShare::of($taxCents, $percent);
                $secondaryTaxCents = BusinessUseShare::of($secondaryTaxCents, $percent);

                $bill->lines()->create([
                    'item_id' => $line['item_id'] ?? null,
                    'purchase_order_line_id' => $line['purchase_order_line_id'] ?? null,
                    'account_id' => $line['account_id'],
                    'description' => $line['description'] ?? null,
                    'quantity' => $line['quantity'],
                    'unit_price_cents' => (int) $line['unit_price_cents'],
                    'line_discount_cents' => $totals['discount_cents'],
                    'line_discount_pct' => $line['line_discount_pct'] ?? null,
                    'tax_code_id' => $taxCode?->id,
                    'secondary_tax_code_id' => $secondaryTaxCode?->id,
                    'line_subtotal_cents' => $subtotalCents,
                    'business_use_percent' => $percent,
                    'full_amount_cents' => $percent !== null ? $totals['subtotal_cents'] : null,
                    'line_tax_cents' => $taxCents,
                    'tax_override_cents' => $override !== null ? (int) $override : null,
                    'secondary_tax_cents' => $secondaryTaxCents,
                    'secondary_tax_override_cents' => $secondaryOverride !== null ? (int) $secondaryOverride : null,
                    'line_total_cents' => $subtotalCents + $taxCents + $secondaryTaxCents,
                    'line_order' => $index,
                    'class_id' => $line['class_id'] ?? null,
                    'location_id' => $line['location_id'] ?? null,
                ]);
            }

            $bill->refresh();
            $bill->recalculateTotals();

            // Rejected inside this transaction, so nothing is written: a paid bill
            // can't drop below its payments, and one whose recoverable tax has no
            // agency could not be reposted.
            if ($bill->journal_entry_id !== null) {
                $this->payments->ensureTotalCoversApplications($bill);
                TaxAgencyGuard::ensurePurchaseTaxCanPost($bill->lines);
            }

            return $bill;
        });
    }

    /**
     * The bill's currency is its vendor's, null for the home currency. A
     * currency named with it has been held to that ({@see DocumentCurrencyGuard}).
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
     * The due date given, else the terms' from the bill date. An update that gives none
     * keeps the saved one while the date and terms it follows stay the same.
     *
     * @param  array<string, mixed>  $data
     */
    protected function resolveDueDate(array $data, CarbonImmutable $billDate, ?Bill $existing = null): CarbonImmutable
    {
        if (! empty($data['due_date'])) {
            return CarbonImmutable::parse($data['due_date']);
        }

        if (
            $existing?->due_date !== null
            && ! array_key_exists('due_date', $data)
            && CarbonImmutable::parse($existing->bill_date)->isSameDay($billDate)
            && (int) $existing->terms_id === (int) ($data['terms_id'] ?? 0)
        ) {
            return CarbonImmutable::parse($existing->due_date);
        }

        if (! empty($data['terms_id'])) {
            $term = PaymentTerm::find($data['terms_id']);
            if ($term) {
                return $term->dueDateFrom($billDate);
            }
        }

        return $billDate;
    }
}
