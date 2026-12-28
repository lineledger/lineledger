<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\ItemType;
use App\Enums\TaxAppliesTo;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\TaxCode;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Reporting\InvoicePdfRenderer;
use App\Support\Tax\LineTaxBreakdown;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;

/*
 * Characterization tests for the sales pipeline every invoice, sales receipt
 * and credit memo goes through (SalesLineBuilder, DocumentLineSequence,
 * TaxCalculator and the three posters).
 *
 * The figures below were pinned on the code as it stood BEFORE tax overrides,
 * prices that include tax and amount discounts were added to these documents
 * (1.6.0): a document that uses none of those fields must compute, store, post
 * and print exactly as it did. If one of these fails, the shared pipeline
 * changed what a document is worth. Don't re-pin the numbers; find out why.
 *
 * They moved once since, on purpose and also in 1.6.0: quantity × price is
 * rounded to the cent instead of dropping the fraction, and an invoice's tax is
 * worked out after its own discount. Documents saved before that keep the old
 * figures, which SavedBeforeRoundingTest and InvoiceDiscountTaxTest hold.
 *
 * Each line row is: [type, quantity, unit price, line discount, pre-tax
 * amount, tax, second tax, total]. Each journal row is: [account code, debit,
 * credit].
 */

beforeEach(function () {
    // No test here may reach the real rate provider.
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->forCountry(Country::Canada, 'BC')->create();
    $this->owner = actAsCompanyOwner($this->company);
    app()->instance('current_company', $this->company);

    $this->sales = Account::query()->where('code', '4000')->firstOrFail();
    $this->services = Account::query()->where('code', '4100')->firstOrFail();
    $this->undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->pst = TaxCode::query()->where('code', 'PST-BC')->firstOrFail();
    // 9.975%: a rate that never divides evenly. Posts to the PST agency's account.
    $this->qst = TaxCode::create([
        'code' => 'QST',
        'name' => 'QST (9.975%)',
        'rate_basis_points' => 997.5,
        'agency_id' => $this->pst->agency_id,
        'applies_to' => TaxAppliesTo::Both,
        'is_recoverable' => true,
        'is_active' => true,
    ]);

    $this->customer = Contact::create(['display_name' => 'Baseline Customer', 'is_customer' => true]);
    $this->subtotalItem = Item::factory()->create(['name' => 'Subtotal', 'type' => ItemType::Subtotal, 'income_account_id' => null]);
    $this->percentOff = Item::factory()->create(['name' => 'Loyalty discount', 'type' => ItemType::Discount, 'income_account_id' => $this->sales->id, 'default_rate_pct' => '10', 'default_price_cents' => 0]);
    $this->amountOff = Item::factory()->create(['name' => 'Coupon', 'type' => ItemType::Discount, 'income_account_id' => $this->services->id, 'default_price_cents' => 500]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * A saved document's lines as stored, one row each.
 *
 * @return list<array{0: string, 1: string, 2: int, 3: int, 4: int, 5: int, 6: int, 7: int}>
 */
function salesBaselineLines(Model $document): array
{
    return $document->fresh()->lines->map(fn ($line): array => [
        $line->line_type->value,
        (string) $line->quantity,
        (int) $line->unit_price_cents,
        (int) $line->line_discount_cents,
        (int) $line->line_subtotal_cents,
        (int) $line->line_tax_cents,
        (int) $line->secondary_tax_cents,
        (int) $line->line_total_cents,
    ])->all();
}

/**
 * The journal a document posted, one row per leg in order.
 *
 * @return list<array{0: string, 1: int, 2: int}>
 */
function salesBaselineJournal(Model $document): array
{
    $entry = JournalEntry::query()->findOrFail($document->fresh()->journal_entry_id);

    return $entry->lines()->with('account')->orderBy('line_order')->orderBy('id')->get()
        ->map(fn ($leg): array => [$leg->account->code, (int) $leg->debit_cents, (int) $leg->credit_cents])
        ->all();
}

/**
 * The text of one table of a printed document, tags and spacing removed.
 */
function salesBaselinePrinted(string $html, string $tableClass): string
{
    preg_match('/<table class="'.preg_quote($tableClass, '/').'">(.*?)<\/table>/s', $html, $match);

    return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace(['</td>', '</th>', '</tr>'], [' | ', ' | ', "\n"], $match[1] ?? '')))));
}

/**
 * An invoice with every kind of line the pipeline handles: one tax, two taxes
 * with a line discount, a markup with a rate that doesn't divide evenly, a
 * Subtotal, a percentage Discount of it, a negative line, a fixed Discount and
 * a line of odd cents, under a discount on the whole invoice.
 *
 * @return array<string, mixed>
 */
function salesBaselineInvoiceData(): array
{
    $t = test();

    return [
        'contact_id' => $t->customer->id,
        'invoice_no' => 'BASE-INV-1',
        'invoice_date' => '2026-03-10',
        'due_date' => '2026-04-09',
        'document_discount_pct' => '5',
        'lines' => [
            ['account_id' => $t->sales->id, 'description' => 'Widgets', 'quantity' => '3', 'unit_price_cents' => 1999, 'tax_code_id' => $t->gst->id],
            ['account_id' => $t->services->id, 'description' => 'Fitting', 'quantity' => '2.5', 'unit_price_cents' => 3333, 'line_discount_pct' => '12.5', 'tax_code_id' => $t->gst->id, 'secondary_tax_code_id' => $t->pst->id],
            ['account_id' => $t->services->id, 'description' => 'Parts at cost plus', 'quantity' => '1', 'unit_price_cents' => 10000, 'line_markup_pct' => '10', 'tax_code_id' => $t->gst->id, 'secondary_tax_code_id' => $t->qst->id],
            ['item_id' => $t->subtotalItem->id],
            ['item_id' => $t->percentOff->id, 'tax_code_id' => $t->gst->id],
            ['account_id' => $t->sales->id, 'description' => 'Goodwill credit', 'quantity' => '1', 'unit_price_cents' => -1500, 'tax_code_id' => $t->gst->id],
            ['item_id' => $t->amountOff->id],
            ['account_id' => $t->sales->id, 'description' => 'Washers', 'quantity' => '7', 'unit_price_cents' => 7, 'tax_code_id' => $t->qst->id],
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function salesBaselineReceiptData(): array
{
    $t = test();

    return [
        'contact_id' => $t->customer->id,
        'sales_receipt_no' => 'BASE-SR-1',
        'receipt_date' => '2026-03-11',
        'deposit_to_account_id' => $t->undeposited->id,
        'reference' => 'ch_baseline',
        'lines' => [
            ['account_id' => $t->sales->id, 'description' => 'Mug', 'quantity' => '2', 'unit_price_cents' => 1499, 'tax_code_id' => $t->gst->id, 'secondary_tax_code_id' => $t->pst->id],
            ['account_id' => $t->sales->id, 'description' => 'Poster', 'quantity' => '3', 'unit_price_cents' => 999, 'line_discount_pct' => '10', 'tax_code_id' => $t->gst->id],
            ['item_id' => $t->subtotalItem->id],
            ['item_id' => $t->percentOff->id, 'rate_pct' => '15', 'tax_code_id' => $t->gst->id],
            ['account_id' => $t->services->id, 'description' => 'Shipping', 'quantity' => '1', 'unit_price_cents' => 1250, 'tax_code_id' => $t->gst->id, 'secondary_tax_code_id' => $t->qst->id],
            ['account_id' => $t->sales->id, 'description' => 'Gift card redeemed', 'quantity' => '1', 'unit_price_cents' => -1000],
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function salesBaselineCreditMemoData(): array
{
    $t = test();

    return [
        'contact_id' => $t->customer->id,
        'credit_memo_no' => 'BASE-CM-1',
        'credit_memo_date' => '2026-03-12',
        'lines' => [
            ['account_id' => $t->services->id, 'description' => 'Service refunded', 'quantity' => '2', 'unit_price_cents' => 5000, 'tax_code_id' => $t->gst->id, 'secondary_tax_code_id' => $t->pst->id],
            // A re-charge inside the credit: a negative quantity.
            ['account_id' => $t->sales->id, 'description' => 'Substitute kept', 'quantity' => '-1', 'unit_price_cents' => 1999, 'tax_code_id' => $t->gst->id],
            ['account_id' => $t->sales->id, 'description' => 'Returned stock', 'quantity' => '1.5', 'unit_price_cents' => 3333, 'line_discount_pct' => '20', 'tax_code_id' => $t->qst->id],
            ['item_id' => $t->percentOff->id, 'tax_code_id' => $t->qst->id],
        ],
    ];
}

// ---- invoices ------------------------------------------------------------------

it('computes and stores an invoice of every kind of line as it always has', function () {
    $invoice = app(SaveInvoice::class)->handle(salesBaselineInvoiceData());

    expect(salesBaselineLines($invoice))->toBe([
        ['standard', '3.0000', 1999, 0, 5997, 285, 0, 6282],
        ['standard', '2.5000', 3333, 1042, 7291, 346, 485, 8122],
        ['standard', '1.0000', 10000, 0, 11000, 523, 1042, 12565],
        ['subtotal', '1.0000', 0, 0, 0, 0, 0, 0],
        ['discount', '1.0000', -2429, 0, -2429, -115, 0, -2544],
        ['standard', '1.0000', -1500, 0, -1500, -71, 0, -1571],
        ['discount', '1.0000', -500, 0, -500, 0, 0, -500],
        ['standard', '7.0000', 7, 0, 49, 5, 0, 54],
    ]);

    $invoice->refresh();

    expect([$invoice->subtotal_cents, $invoice->tax_cents, $invoice->document_discount_cents, $invoice->total_cents])
        ->toBe([19908, 2500, 995, 21413])
        ->and((int) $invoice->lines[2]->line_markup_cents)->toBe(1000);
});

it('posts that invoice to the same accounts for the same amounts, and reposts it unchanged', function () {
    $invoice = app(SaveInvoice::class)->handle(salesBaselineInvoiceData());
    app(InvoicePoster::class)->post($invoice);

    $journal = [
        ['1100', 21413, 0],
        ['4990', 995, 0],
        ['4000', 0, 2117],
        ['4100', 0, 17791],
        ['2200', 0, 968],
        ['2210', 0, 1532],
    ];

    expect(salesBaselineJournal($invoice))->toBe($journal);

    $lines = salesBaselineLines($invoice);
    app(InvoicePoster::class)->repost($invoice->fresh());

    expect(salesBaselineJournal($invoice))->toBe($journal)
        ->and(salesBaselineLines($invoice))->toBe($lines)
        ->and($invoice->fresh()->total_cents)->toBe(21413);
});

it('returns that invoice over the API with the amounts it always returned, and keeps them through a read then update', function () {
    $invoice = app(SaveInvoice::class)->handle(salesBaselineInvoiceData());
    app(InvoicePoster::class)->post($invoice);

    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Baseline', $this->owner->id);
    $h = ['Authorization' => "Bearer {$plain}"];
    app()->forgetInstance('current_company');

    $read = $this->getJson("/api/v1/invoices/{$invoice->id}", $h)->assertOk()->json('data');

    $figures = fn (array $data): array => [
        'totals' => [$data['subtotal_cents'], $data['tax_cents'], $data['document_discount_cents'], $data['total_cents'], $data['balance_cents']],
        'lines' => array_map(fn (array $line): array => [
            $line['line_type'], $line['quantity'], $line['unit_price_cents'], $line['line_discount_cents'], $line['line_discount_pct'],
            $line['line_markup_cents'], $line['amount_cents'], $line['line_subtotal_cents'], $line['line_tax_cents'], $line['secondary_tax_cents'], $line['line_total_cents'],
        ], $data['lines']),
    ];

    $expected = [
        'totals' => [19908, 2500, 995, 21413, 21413],
        'lines' => [
            ['standard', '3.0000', 1999, 0, null, 0, 5997, 5997, 285, 0, 6282],
            ['standard', '2.5000', 3333, 1042, '12.5000', 0, 7291, 7291, 346, 485, 8122],
            ['standard', '1.0000', 10000, 0, null, 1000, 11000, 11000, 523, 1042, 12565],
            ['subtotal', '1.0000', 0, 0, null, 0, 24288, 0, 0, 0, 0],
            ['discount', '1.0000', -2429, 0, null, 0, -2429, -2429, -115, 0, -2544],
            ['standard', '1.0000', -1500, 0, null, 0, -1500, -1500, -71, 0, -1571],
            ['discount', '1.0000', -500, 0, null, 0, -500, -500, 0, 0, -500],
            ['standard', '7.0000', 7, 0, null, 0, 49, 49, 5, 0, 54],
        ],
    ];

    expect($figures($read))->toBe($expected);

    // What a client that knows none of the 1.6.0 fields sends back: the
    // document as it was before them.
    $body = [
        'contact_id' => $read['contact_id'],
        'invoice_date' => $read['invoice_date'],
        'due_date' => $read['due_date'],
        'document_discount_pct' => $read['document_discount_pct'],
        'lines' => array_map(fn (array $line): array => collect($line)->only([
            'description', 'quantity', 'unit_price_cents', 'rate_pct', 'line_discount_pct', 'line_discount_cents',
            'line_markup_pct', 'line_markup_cents', 'account_id', 'item_id', 'tax_code_id', 'secondary_tax_code_id',
        ])->all(), $read['lines']),
    ];

    $updated = $this->patchJson("/api/v1/invoices/{$invoice->id}", $body, $h)->assertOk()->json('data');

    expect($figures($updated))->toBe($expected);

    app()->instance('current_company', $this->company);
    expect(salesBaselineJournal($invoice))->toBe([
        ['1100', 21413, 0],
        ['4990', 995, 0],
        ['4000', 0, 2117],
        ['4100', 0, 17791],
        ['2200', 0, 968],
        ['2210', 0, 1532],
    ]);
});

it('prints that invoice with the same line amounts and totals', function () {
    $invoice = app(SaveInvoice::class)->handle(salesBaselineInvoiceData());
    app(InvoicePoster::class)->post($invoice);

    $html = app(InvoicePdfRenderer::class)->html($this->company, $invoice->fresh());

    expect(salesBaselinePrinted($html, 'lines'))->toBe('Item | Description | Qty | Price Each | Amount | | Widgets | 3 | 19.99 | 59.97 | | Fitting | 2.5 | 33.33 less 10.42 disc | 72.91 | | Parts at cost plus | 1 | 100.00 | 110.00 | Subtotal | | | | 242.88 | Loyalty discount | | | -10% | -24.29 | | Goodwill credit | 1 | -15.00 | -15.00 | Coupon | | | -5.00 | -5.00 | | Washers | 7 | 0.07 | 0.49 |')
        ->and(salesBaselinePrinted($html, 'totals'))->toBe('Subtotal | 199.08 | Discount | -9.95 | GST (5%) | 9.68 | PST (7%) | 4.85 | QST (9.975%) | 10.47 | Total | $214.13 |');
});

it('opens that invoice in the form with the amounts it was saved with, and saves it back unchanged', function () {
    $invoice = app(SaveInvoice::class)->handle(salesBaselineInvoiceData());
    app(InvoicePoster::class)->post($invoice);

    $lines = salesBaselineLines($invoice);
    $journal = salesBaselineJournal($invoice);

    $form = Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice->fresh()]);

    expect(array_column($form->get('lines'), 'amount'))->toBe([6282, 8122, 12565, 26969, -2544, -1571, -500, 54])
        ->and($form->get('totals'))->toBe(['subtotal' => 19908, 'tax' => 2500, 'discount' => 995, 'total' => 21413, 'payments' => 0, 'balance' => 21413]);

    // Editing only the wording re-works every line through the same pipeline.
    $form->set('lines.0.description', 'Widgets, boxed')
        ->call('postInvoice')
        ->assertHasNoErrors();

    expect(salesBaselineLines($invoice))->toBe($lines)
        ->and(salesBaselineJournal($invoice))->toBe($journal)
        ->and($invoice->fresh()->total_cents)->toBe(21413)
        ->and($invoice->fresh()->lines[0]->description)->toBe('Widgets, boxed');
});

it('converts a foreign-currency invoice at its rate with the same rounding plug', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $american = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);

    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $american->id,
        'invoice_no' => 'BASE-INV-USD',
        'invoice_date' => '2026-03-10',
        'due_date' => '2026-04-09',
        'fx_rate' => '1.3567',
        'lines' => [
            ['account_id' => $this->sales->id, 'description' => 'Export widgets', 'quantity' => '3', 'unit_price_cents' => 3333, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id],
            ['account_id' => $this->services->id, 'description' => 'Freight', 'quantity' => '1', 'unit_price_cents' => 4567, 'line_discount_pct' => '7.5', 'tax_code_id' => $this->gst->id],
            ['account_id' => $this->sales->id, 'description' => 'Allowance', 'quantity' => '1', 'unit_price_cents' => -777, 'tax_code_id' => $this->qst->id],
        ],
    ]);
    app(InvoicePoster::class)->post($invoice);
    $invoice->refresh();

    expect(salesBaselineLines($invoice))->toBe([
        ['standard', '3.0000', 3333, 0, 9999, 500, 700, 11199],
        ['standard', '1.0000', 4567, 343, 4224, 211, 0, 4435],
        ['standard', '1.0000', -777, 0, -777, -78, 0, -855],
    ])
        ->and([$invoice->subtotal_cents, $invoice->tax_cents, $invoice->total_cents, (int) $invoice->home_total_cents])->toBe([13446, 1333, 14779, 20051])
        ->and(salesBaselineJournal($invoice))->toBe([
            ['1100-USD', 20051, 0],
            ['4000', 0, 12511],
            ['4100', 0, 5731],
            ['2200', 0, 965],
            ['2210', 0, 844],
        ]);
});

// ---- sales receipts ------------------------------------------------------------

it('computes, stores and posts a sales receipt as it always has', function () {
    $receipt = app(SaveSalesReceipt::class)->handle(salesBaselineReceiptData());

    expect(salesBaselineLines($receipt))->toBe([
        ['standard', '2.0000', 1499, 0, 2998, 150, 210, 3358],
        ['standard', '3.0000', 999, 300, 2697, 135, 0, 2832],
        ['subtotal', '1.0000', 0, 0, 0, 0, 0, 0],
        ['discount', '1.0000', -854, 0, -854, -43, 0, -897],
        ['standard', '1.0000', 1250, 0, 1250, 63, 125, 1438],
        ['standard', '1.0000', -1000, 0, -1000, 0, 0, -1000],
    ]);

    $receipt->refresh();
    expect([$receipt->subtotal_cents, $receipt->tax_cents, $receipt->total_cents])->toBe([5091, 640, 5731]);

    app(SalesReceiptPoster::class)->post($receipt);
    $journal = salesBaselineJournal($receipt);

    expect($journal)->toBe([
        ['1200', 5731, 0],
        ['4000', 0, 3841],
        ['4100', 0, 1250],
        ['2200', 0, 305],
        ['2210', 0, 335],
    ]);

    app(SalesReceiptPoster::class)->repost($receipt->fresh());

    expect(salesBaselineJournal($receipt))->toBe($journal);
});

it('prints that sales receipt with the same line amounts and totals', function () {
    $receipt = app(SaveSalesReceipt::class)->handle(salesBaselineReceiptData());
    app(SalesReceiptPoster::class)->post($receipt);

    $receipt = $receipt->fresh()->load('contact', 'paymentMethod', 'depositToAccount', 'lines.taxCode');
    $html = view('pdf.sales-receipts.receipt', ['company' => $this->company, 'receipt' => $receipt, 'settings' => $this->company->invoiceSettingsOrNew()])->render();

    expect(salesBaselinePrinted($html, 'lines'))->toBe('Description | Qty | Unit Price | Tax | Amount | Mug | 2 | 14.99 | GST | 33.58 | Poster | 3 | 9.99 less 3.00 disc | GST | 28.32 | | | | — | 61.90 | | | -15% | GST | -8.97 | Shipping | 1 | 12.50 | GST | 14.38 | Gift card redeemed | 1 | -10.00 | — | -10.00 |')
        ->and(salesBaselinePrinted($html, 'totals'))->toBe('Subtotal | 50.91 | Tax | 6.40 | Total Paid | $57.31 |');
});

it('opens that sales receipt in the form and saves it back unchanged', function () {
    $receipt = app(SaveSalesReceipt::class)->handle(salesBaselineReceiptData());
    app(SalesReceiptPoster::class)->post($receipt);

    $lines = salesBaselineLines($receipt);
    $journal = salesBaselineJournal($receipt);

    $form = Livewire::test('pages::sales-receipts.form', ['company' => $this->company, 'receipt' => $receipt->fresh()]);

    expect(array_column($form->get('lines'), 'amount'))->toBe([3358, 2832, 6190, -897, 1438, -1000])
        ->and($form->get('totals'))->toBe(['subtotal' => 5091, 'tax' => 640, 'total' => 5731]);

    $form->set('lines.0.description', 'Mug, blue')
        ->call('post')
        ->assertHasNoErrors();

    expect(salesBaselineLines($receipt))->toBe($lines)
        ->and(salesBaselineJournal($receipt))->toBe($journal);
});

// ---- credit memos --------------------------------------------------------------

it('computes, stores and posts a credit memo as it always has', function () {
    $memo = app(SaveCreditMemo::class)->handle(salesBaselineCreditMemoData());

    expect(salesBaselineLines($memo))->toBe([
        ['standard', '2.0000', 5000, 0, 10000, 500, 700, 11200],
        ['standard', '-1.0000', 1999, 0, -1999, -100, 0, -2099],
        ['standard', '1.5000', 3333, 1000, 4000, 399, 0, 4399],
        ['discount', '1.0000', -400, 0, -400, -40, 0, -440],
    ]);

    $memo->refresh();
    expect([$memo->subtotal_cents, $memo->tax_cents, $memo->total_cents])->toBe([11601, 1459, 13060]);

    app(CreditMemoPoster::class)->post($memo);
    $journal = salesBaselineJournal($memo);

    expect($journal)->toBe([
        ['4100', 10000, 0],
        ['4000', 1601, 0],
        ['2200', 400, 0],
        ['2210', 1059, 0],
        ['1100', 0, 13060],
    ]);

    app(CreditMemoPoster::class)->repost($memo->fresh());

    expect(salesBaselineJournal($memo))->toBe($journal);
});

it('prints that credit memo with the same line amounts and totals', function () {
    $memo = app(SaveCreditMemo::class)->handle(salesBaselineCreditMemoData());
    app(CreditMemoPoster::class)->post($memo);

    $memo = $memo->fresh()->load('lines.taxCode', 'lines.item', 'contact', 'salesRep');
    $html = view('pdf.credit-memos.credit-memo', [
        'company' => $this->company,
        'creditMemo' => $memo,
        'settings' => $this->company->invoiceSettingsOrNew(),
        'taxSummary' => LineTaxBreakdown::forLines($memo->lines),
    ])->render();

    expect(salesBaselinePrinted($html, 'lines'))->toBe('Qty | Item | Description | Price Each | Amount | 2 | | Service refunded | 50.00 | 100.00 | -1 | | Substitute kept | 19.99 | -19.99 | 1.5 | | Returned stock | 33.33 less 10.00 disc | 40.00 | | Loyalty discount | | -10% | -4.00 |')
        ->and(salesBaselinePrinted($html, 'totals'))->toBe('Subtotal | 116.01 | GST (5%) | 4.00 | PST (7%) | 7.00 | QST (9.975%) | 3.59 | Total Credit | $130.60 |');
});

it('opens that credit memo in the form and saves it back unchanged', function () {
    $memo = app(SaveCreditMemo::class)->handle(salesBaselineCreditMemoData());
    app(CreditMemoPoster::class)->post($memo);

    $lines = salesBaselineLines($memo);
    $journal = salesBaselineJournal($memo);

    $form = Livewire::test('pages::credit-memos.form', ['company' => $this->company, 'credit_memo' => $memo->fresh()]);

    expect(array_column($form->get('lines'), 'amount'))->toBe([11200, -2099, 4399, -440])
        ->and($form->get('totals'))->toBe(['subtotal' => 11601, 'tax' => 1459, 'total' => 13060]);

    $form->set('lines.0.description', 'Service refunded in full')
        ->call('postCreditMemo')
        ->assertHasNoErrors();

    expect(salesBaselineLines($memo))->toBe($lines)
        ->and(salesBaselineJournal($memo))->toBe($journal);
});
