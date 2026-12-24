<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Sales\SalesLineBuilder;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveEstimate;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesOrder;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\ItemType;
use App\Enums\TaxAppliesTo;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Reporting\ReportCalculator;
use App\Services\Tax\VatDocumentValues;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/*
 * Tax on a sales document as the system that made the sale worked it out:
 * a tax amount stated per line, prices that already include tax, and a
 * discount that is an amount. Through the shared Actions and posters, for
 * invoices, sales receipts and credit memos.
 *
 * Each line row is [pre-tax amount, tax, second tax, total]; each journal row
 * is [account code, debit, credit].
 */

beforeEach(function () {
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->forCountry(Country::Canada, 'BC')->create();
    $this->owner = actAsCompanyOwner($this->company);
    app()->instance('current_company', $this->company);

    $this->sales = Account::query()->where('code', '4000')->firstOrFail();
    $this->services = Account::query()->where('code', '4100')->firstOrFail();
    $this->undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->pst = TaxCode::query()->where('code', 'PST-BC')->firstOrFail();
    $this->vat = TaxCode::create([
        'code' => 'VAT20',
        'name' => 'VAT (20%)',
        'rate_basis_points' => 2000,
        'agency_id' => $this->pst->agency_id,
        'applies_to' => TaxAppliesTo::Both,
        'is_recoverable' => true,
        'is_active' => true,
    ]);

    $this->customer = Contact::create(['display_name' => 'Online Shopper', 'is_customer' => true]);
    $this->subtotalItem = Item::factory()->create(['name' => 'Subtotal', 'type' => ItemType::Subtotal, 'income_account_id' => null]);
    $this->percentOff = Item::factory()->create(['name' => 'Promo', 'type' => ItemType::Discount, 'income_account_id' => $this->sales->id, 'default_rate_pct' => '10', 'default_price_cents' => 0]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

/**
 * @return list<array{0: int, 1: int, 2: int, 3: int}>
 */
function chargedLines(Model $document): array
{
    return $document->fresh()->lines->map(fn ($line): array => [
        (int) $line->line_subtotal_cents, (int) $line->line_tax_cents, (int) $line->secondary_tax_cents, (int) $line->line_total_cents,
    ])->all();
}

/**
 * @return list<array{0: string, 1: int, 2: int}>
 */
function chargedJournal(Model $document): array
{
    return JournalEntry::query()->findOrFail($document->fresh()->journal_entry_id)
        ->lines()->with('account')->orderBy('line_order')->orderBy('id')->get()
        ->map(fn ($leg): array => [$leg->account->code, (int) $leg->debit_cents, (int) $leg->credit_cents])
        ->all();
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $overrides
 */
function chargedInvoice(array $lines, array $overrides = []): Model
{
    return app(SaveInvoice::class)->handle([
        'contact_id' => test()->customer->id,
        'invoice_date' => '2026-03-10',
        'due_date' => '2026-04-09',
        'lines' => $lines,
        ...$overrides,
    ]);
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $overrides
 */
function chargedReceipt(array $lines, array $overrides = []): Model
{
    return app(SaveSalesReceipt::class)->handle([
        'receipt_date' => '2026-03-11',
        'deposit_to_account_id' => test()->undeposited->id,
        'lines' => $lines,
        ...$overrides,
    ]);
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $overrides
 */
function chargedCreditMemo(array $lines, array $overrides = []): Model
{
    return app(SaveCreditMemo::class)->handle([
        'contact_id' => test()->customer->id,
        'credit_memo_date' => '2026-03-12',
        'lines' => $lines,
        ...$overrides,
    ]);
}

// ---- a tax stated per line -----------------------------------------------------

it('uses and stores the tax stated for each of a line\'s tax codes, and posts it', function () {
    $invoice = chargedInvoice([
        // 5% of 100.00 is 5.00; the shop charged 5.01.
        ['account_id' => $this->sales->id, 'description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 501],
        // Only the second tax is stated: GST is still worked out.
        ['account_id' => $this->services->id, 'description' => 'Delivery', 'quantity' => '2', 'unit_price_cents' => 2550, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'secondary_tax_override_cents' => 356],
        // No stated tax: exactly as before.
        ['account_id' => $this->sales->id, 'description' => 'Mug', 'quantity' => '3', 'unit_price_cents' => 1999, 'tax_code_id' => $this->gst->id],
    ]);

    expect(chargedLines($invoice))->toBe([
        [10000, 501, 0, 10501],
        [5100, 255, 356, 5711],
        [5997, 300, 0, 6297],
    ]);

    $invoice->refresh();

    expect([$invoice->subtotal_cents, $invoice->tax_cents, $invoice->total_cents])->toBe([21097, 1412, 22509])
        ->and($invoice->lines->pluck('tax_override_cents')->all())->toBe([501, null, null])
        ->and($invoice->lines->pluck('secondary_tax_override_cents')->all())->toBe([null, 356, null]);

    app(InvoicePoster::class)->post($invoice);

    expect(chargedJournal($invoice))->toBe([
        ['1100', 22509, 0],
        ['4000', 0, 15997],
        ['4100', 0, 5100],
        ['2200', 0, 1056],
        ['2210', 0, 356],
    ]);
});

it('keeps a stated tax through a repost, and through a save that sends it back', function () {
    $lines = [
        ['account_id' => $this->sales->id, 'description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 501],
        ['account_id' => $this->sales->id, 'description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 2000, 'tax_code_id' => $this->gst->id],
    ];
    $invoice = chargedInvoice($lines);
    app(InvoicePoster::class)->post($invoice);

    $journal = chargedJournal($invoice);

    app(InvoicePoster::class)->repost($invoice->fresh());

    expect(chargedJournal($invoice))->toBe($journal)
        ->and(chargedLines($invoice))->toBe([[10000, 501, 0, 10501], [2000, 100, 0, 2100]]);

    // Another line changes; the first is sent back as it was read.
    $lines[1]['quantity'] = '4';
    app(SaveInvoice::class)->handle(['contact_id' => $this->customer->id, 'invoice_date' => '2026-03-10', 'due_date' => '2026-04-09', 'lines' => $lines], $invoice->fresh());
    app(InvoicePoster::class)->repost($invoice->fresh());

    expect(chargedLines($invoice))->toBe([[10000, 501, 0, 10501], [8000, 400, 0, 8400]])
        ->and($invoice->fresh()->lines[0]->tax_override_cents)->toBe(501)
        ->and(chargedJournal($invoice))->toBe([['1100', 18901, 0], ['4000', 0, 18000], ['2200', 0, 901]]);

    // Sent back without it, the tax is worked out from the rate again.
    unset($lines[0]['tax_override_cents']);
    app(SaveInvoice::class)->handle(['contact_id' => $this->customer->id, 'invoice_date' => '2026-03-10', 'due_date' => '2026-04-09', 'lines' => $lines], $invoice->fresh());

    expect(chargedLines($invoice)[0])->toBe([10000, 500, 0, 10500])
        ->and($invoice->fresh()->lines[0]->tax_override_cents)->toBeNull();
});

it('refuses a stated tax with no tax code beside it', function (array $line, string $field) {
    expect(fn () => chargedInvoice([['account_id' => $this->sales->id, 'description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, ...$line]]))
        ->toThrow(function (ValidationException $e) use ($field) {
            expect($e->errors())->toHaveKey("lines.0.{$field}")
                ->and($e->errors()["lines.0.{$field}"][0])->toBe('A tax amount needs its tax code on the same line: without one there is no tax agency to post it to.');
        });

    expect(Invoice::query()->count())->toBe(0);
})->with([
    'no tax code at all' => [fn () => ['tax_override_cents' => 500], 'tax_override_cents'],
    'a negative amount with no tax code' => [fn () => ['tax_override_cents' => -1], 'tax_override_cents'],
    'a second tax with only a first code' => [fn () => ['tax_code_id' => test()->gst->id, 'secondary_tax_override_cents' => 700], 'secondary_tax_override_cents'],
    'a first tax with only a second code' => [fn () => ['secondary_tax_code_id' => test()->pst->id, 'tax_override_cents' => 500], 'tax_override_cents'],
]);

it('refuses a stated tax on a subtotal line, which has no tax code', function () {
    expect(fn () => chargedInvoice([
        ['account_id' => $this->sales->id, 'description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id],
        ['item_id' => $this->subtotalItem->id, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 500],
    ]))->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('lines.1.tax_override_cents'));
});

it('takes a stated zero with no tax code beside it as nothing stated', function (string $kind) {
    // What a connector sends when it always passes on the shop's per-line tax:
    // 0 and 0 for an untaxed line, and 0 for the second tax of a line with one.
    $lines = [
        ['account_id' => $this->sales->id, 'description' => 'Gift card', 'quantity' => '1', 'unit_price_cents' => 5000, 'tax_override_cents' => 0, 'secondary_tax_override_cents' => 0],
        ['account_id' => $this->sales->id, 'description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 501, 'secondary_tax_override_cents' => 0],
        ['item_id' => $this->subtotalItem->id, 'tax_override_cents' => 0],
        // Zero against a tax code is still a stated tax: the shop charged none.
        ['account_id' => $this->sales->id, 'description' => 'Book', 'quantity' => '1', 'unit_price_cents' => 2000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 0],
    ];

    $document = match ($kind) {
        'invoice' => chargedInvoice($lines),
        'sales receipt' => chargedReceipt($lines),
        'credit memo' => chargedCreditMemo($lines),
    };

    expect(chargedLines($document))->toBe([[5000, 0, 0, 5000], [10000, 501, 0, 10501], [0, 0, 0, 0], [2000, 0, 0, 2000]])
        ->and($document->fresh()->lines->pluck('tax_override_cents')->all())->toBe([null, 501, null, 0])
        ->and($document->fresh()->lines->pluck('secondary_tax_override_cents')->all())->toBe([null, null, null, null]);
})->with(['invoice', 'sales receipt', 'credit memo']);

it('refuses a stated tax on a tax code with no tax agency, which has no account to post it to', function (string $kind) {
    // A code like this posts nothing to tax payable: the posters credit a
    // line's tax to its code's agency, and without one the amount would be
    // plugged into income while the document still called it tax.
    $noAgency = TaxCode::create(['code' => 'WOO', 'name' => 'Shop tax', 'rate_basis_points' => 0, 'agency_id' => null, 'applies_to' => TaxAppliesTo::Both, 'is_recoverable' => true, 'is_active' => true]);

    $save = fn (array $lines): Model => match ($kind) {
        'invoice' => chargedInvoice($lines),
        'sales receipt' => chargedReceipt($lines),
        'credit memo' => chargedCreditMemo($lines),
    };
    $line = ['account_id' => $this->sales->id, 'description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 10000];
    $message = 'Tax code WOO has no tax agency, so a tax amount on it has nowhere to post. Give the tax code a tax agency first.';

    expect(fn () => $save([[...$line, 'tax_code_id' => $noAgency->id, 'tax_override_cents' => 500]]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors()['lines.0.tax_override_cents'][0] ?? null)->toBe($message));

    // The second tax code is held to the same rule.
    expect(fn () => $save([[...$line, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $noAgency->id, 'secondary_tax_override_cents' => 700]]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors()['lines.0.secondary_tax_override_cents'][0] ?? null)->toBe($message));

    // No tax stated for it, or a stated zero, posts nothing and is fine.
    $document = $save([
        [...$line, 'tax_code_id' => $noAgency->id],
        [...$line, 'tax_code_id' => $noAgency->id, 'tax_override_cents' => 0],
    ]);

    expect(chargedLines($document))->toBe([[10000, 0, 0, 10000], [10000, 0, 0, 10000]])
        ->and($document->fresh()->lines->pluck('tax_override_cents')->all())->toBe([null, 0]);
})->with(['invoice', 'sales receipt', 'credit memo']);

it('refuses a stated tax whose sign disagrees with its line', function (array $line, string $message) {
    expect(fn () => chargedInvoice([
        ['account_id' => $this->sales->id, 'description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 50000, 'tax_code_id' => $this->gst->id],
        ['account_id' => $this->sales->id, 'description' => 'Line under test', 'tax_code_id' => $this->gst->id, ...$line],
    ]))->toThrow(fn (ValidationException $e) => expect($e->errors()['lines.1.tax_override_cents'][0] ?? null)->toBe($message));
})->with([
    'negative tax on a positive line' => [fn () => ['quantity' => '1', 'unit_price_cents' => 10000, 'tax_override_cents' => -500], 'This line\'s amount is positive, so its tax can\'t be negative.'],
    'positive tax on a negative line' => [fn () => ['quantity' => '1', 'unit_price_cents' => -1000, 'tax_override_cents' => 50], 'This line\'s amount is negative, so its tax can\'t be positive.'],
    'any tax on a line that comes to zero' => [fn () => ['quantity' => '1', 'unit_price_cents' => 0, 'tax_override_cents' => 1], 'This line comes to zero, so its tax must be zero too.'],
    'any tax on a line discounted to zero' => [fn () => ['quantity' => '1', 'unit_price_cents' => 1000, 'line_discount_pct' => '100', 'tax_override_cents' => 50], 'This line comes to zero, so its tax must be zero too.'],
]);

it('takes a negative stated tax on a negative line, a discount line and a credit memo\'s re-charge', function () {
    $invoice = chargedInvoice([
        ['account_id' => $this->sales->id, 'description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 500],
        ['account_id' => $this->sales->id, 'description' => 'Coupon', 'quantity' => '1', 'unit_price_cents' => -1999, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => -99],
        ['item_id' => $this->percentOff->id, 'unit_price_cents' => 500, 'rate_pct' => null, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => -24],
        // Zero is always allowed: the shop charged no tax on this line.
        ['account_id' => $this->sales->id, 'description' => 'Gift wrap', 'quantity' => '1', 'unit_price_cents' => 300, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 0],
    ]);

    expect(chargedLines($invoice))->toBe([
        [10000, 500, 0, 10500],
        [-1999, -99, 0, -2098],
        [-500, -24, 0, -524],
        [300, 0, 0, 300],
    ]);

    $memo = chargedCreditMemo([
        ['account_id' => $this->sales->id, 'description' => 'Returned', 'quantity' => '2', 'unit_price_cents' => 5000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 501],
        ['account_id' => $this->sales->id, 'description' => 'Kept instead', 'quantity' => '-1', 'unit_price_cents' => 1999, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => -101],
    ]);
    app(CreditMemoPoster::class)->post($memo);

    expect(chargedLines($memo))->toBe([[10000, 501, 0, 10501], [-1999, -101, 0, -2100]])
        ->and(chargedJournal($memo))->toBe([['4000', 8001, 0], ['2200', 400, 0], ['1100', 0, 8401]]);
});

it('ignores a stated tax and the inclusive flag on estimates and sales orders, which post no tax', function () {
    $line = ['account_id' => $this->sales->id, 'description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 777];

    $estimate = app(SaveEstimate::class)->handle(['contact_id' => $this->customer->id, 'estimate_date' => '2026-03-10', 'prices_include_tax' => true, 'lines' => [$line]]);
    $order = app(SaveSalesOrder::class)->handle(['contact_id' => $this->customer->id, 'order_date' => '2026-03-10', 'prices_include_tax' => true, 'lines' => [$line]]);

    expect((int) $estimate->fresh()->lines[0]->line_tax_cents)->toBe(500)
        ->and((int) $estimate->fresh()->lines[0]->line_total_cents)->toBe(10500)
        ->and((int) $order->fresh()->lines[0]->line_tax_cents)->toBe(500)
        ->and((int) $order->fresh()->lines[0]->line_total_cents)->toBe(10500);
});

// ---- prices that include tax ---------------------------------------------------

it('takes the tax out of gross prices on a sales receipt, stores net, tax and gross, and posts them', function () {
    $receipt = chargedReceipt([
        // 3 × 10.00 including 20% VAT: worth 30.00, never 30.01.
        ['account_id' => $this->sales->id, 'description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'tax_code_id' => $this->vat->id],
        // Two taxes and a 10% discount: 2 × 14.99 less 3.00 = 26.98 gross.
        ['account_id' => $this->sales->id, 'description' => 'Mug', 'quantity' => '2', 'unit_price_cents' => 1499, 'line_discount_pct' => '10', 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id],
        ['item_id' => $this->subtotalItem->id],
        // 10% of the 56.98 gross subtotal.
        ['item_id' => $this->percentOff->id, 'tax_code_id' => $this->vat->id],
        ['account_id' => $this->services->id, 'description' => 'Shipping', 'quantity' => '1', 'unit_price_cents' => 495],
        ['account_id' => $this->sales->id, 'description' => 'Gift card', 'quantity' => '1', 'unit_price_cents' => -500],
    ], ['prices_include_tax' => true]);

    expect(chargedLines($receipt))->toBe([
        [2500, 500, 0, 3000],
        [2409, 120, 169, 2698],
        [0, 0, 0, 0],
        [-475, -95, 0, -570],
        [495, 0, 0, 495],
        [-500, 0, 0, -500],
    ]);

    $receipt->refresh();

    // The total is the gross prices added up: 30.00 + 26.98 − 5.70 + 4.95 − 5.00.
    expect([$receipt->subtotal_cents, $receipt->tax_cents, $receipt->total_cents, $receipt->prices_include_tax])->toBe([4429, 694, 5123, true])
        ->and((int) $receipt->lines[1]->line_discount_cents)->toBe(300)
        ->and((int) $receipt->lines[3]->unit_price_cents)->toBe(-570);

    app(SalesReceiptPoster::class)->post($receipt);

    expect(chargedJournal($receipt))->toBe([
        ['1200', 5123, 0],
        ['4000', 0, 3934],
        ['4100', 0, 495],
        ['2210', 0, 574],
        ['2200', 0, 120],
    ]);

    // A repost reads the same stored figures.
    $journal = chargedJournal($receipt);
    app(SalesReceiptPoster::class)->repost($receipt->fresh());

    expect(chargedJournal($receipt))->toBe($journal);
});

it('takes a stated tax out of a gross price, and refuses one larger than the price', function () {
    $receipt = chargedReceipt([
        // 30.00 gross would split 25.00 + 5.00; the shop reported 4.99 of tax.
        ['account_id' => $this->sales->id, 'description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'tax_code_id' => $this->vat->id, 'tax_override_cents' => 499],
        ['account_id' => $this->sales->id, 'description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 11200, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 501, 'secondary_tax_override_cents' => 699],
    ], ['prices_include_tax' => true]);

    expect(chargedLines($receipt))->toBe([[2501, 499, 0, 3000], [10000, 501, 699, 11200]])
        ->and($receipt->fresh()->total_cents)->toBe(14200);

    expect(fn () => chargedReceipt([
        ['account_id' => $this->sales->id, 'description' => 'Tea', 'quantity' => '1', 'unit_price_cents' => 1000, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 600, 'secondary_tax_override_cents' => 401],
    ], ['prices_include_tax' => true]))->toThrow(fn (ValidationException $e) => expect($e->errors()['lines.0.tax_override_cents'][0] ?? null)
        ->toBe('The tax on this line is more than the line\'s amount, which already includes it.'));
});

it('takes an invoice\'s own discount off the gross amounts when prices include tax', function () {
    $lines = [
        ['account_id' => $this->sales->id, 'description' => 'Tea', 'quantity' => '4', 'unit_price_cents' => 3000, 'tax_code_id' => $this->vat->id],
        ['account_id' => $this->services->id, 'description' => 'Shipping', 'quantity' => '1', 'unit_price_cents' => 600, 'tax_code_id' => $this->vat->id, 'tax_override_cents' => 101],
    ];

    $invoice = chargedInvoice($lines, ['prices_include_tax' => true, 'document_discount_pct' => '10']);
    $invoice->refresh();

    // 10% of the 126.00 of gross amounts, not of the 104.99 before tax: 113.40 is
    // left, and the 20% of it that was not stated is taken out of 108.00.
    expect(chargedLines($invoice))->toBe([[10000, 1800, 0, 12000], [499, 101, 0, 600]])
        ->and([$invoice->subtotal_cents, $invoice->tax_cents, $invoice->document_discount_cents, $invoice->total_cents])->toBe([10499, 1901, 1060, 11340]);

    app(InvoicePoster::class)->post($invoice);

    // The part of the discount that isn't tax posts on its own. Stated tax never moves.
    expect(chargedJournal($invoice))->toBe([
        ['1100', 11340, 0],
        ['4990', 1060, 0],
        ['4000', 0, 10000],
        ['4100', 0, 499],
        ['2210', 0, 1901],
    ]);

    // The same invoice with tax added on top takes 10% of the pre-tax subtotal.
    $net = chargedInvoice($lines, ['document_discount_pct' => '10'])->refresh();

    expect([$net->subtotal_cents, $net->tax_cents, $net->document_discount_cents, $net->total_cents])->toBe([12600, 2261, 1260, 13601]);
});

it('works a credit memo out from gross prices, re-charge included', function () {
    $memo = chargedCreditMemo([
        ['account_id' => $this->sales->id, 'description' => 'Returned', 'quantity' => '2', 'unit_price_cents' => 5600, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id],
        ['account_id' => $this->sales->id, 'description' => 'Kept instead', 'quantity' => '-1', 'unit_price_cents' => 1999, 'tax_code_id' => $this->vat->id],
    ], ['prices_include_tax' => true]);

    expect(chargedLines($memo))->toBe([[10000, 500, 700, 11200], [-1666, -333, 0, -1999]])
        ->and($memo->fresh()->total_cents)->toBe(9201);

    app(CreditMemoPoster::class)->post($memo);

    expect(chargedJournal($memo))->toBe([['4000', 8334, 0], ['2200', 500, 0], ['2210', 367, 0], ['1100', 0, 9201]]);
});

it('keeps the setting when an update leaves it out, and re-works every line when it changes', function () {
    $lines = [['account_id' => $this->sales->id, 'description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'tax_code_id' => $this->vat->id]];
    $receipt = chargedReceipt($lines, ['prices_include_tax' => true]);

    // A caller that predates the field: no key at all, then an explicit null.
    foreach ([[], ['prices_include_tax' => null]] as $extra) {
        app(SaveSalesReceipt::class)->handle(['receipt_date' => '2026-03-11', 'deposit_to_account_id' => $this->undeposited->id, 'lines' => $lines, ...$extra], $receipt->fresh());

        expect($receipt->fresh()->prices_include_tax)->toBeTrue()
            ->and(chargedLines($receipt))->toBe([[2500, 500, 0, 3000]]);
    }

    app(SaveSalesReceipt::class)->handle(['receipt_date' => '2026-03-11', 'deposit_to_account_id' => $this->undeposited->id, 'prices_include_tax' => false, 'lines' => $lines], $receipt->fresh());

    expect($receipt->fresh()->prices_include_tax)->toBeFalse()
        ->and(chargedLines($receipt))->toBe([[3000, 600, 0, 3600]]);

    // The same on an invoice and a credit memo; a new document starts at false.
    $invoice = chargedInvoice($lines, ['prices_include_tax' => true]);
    app(SaveInvoice::class)->handle(['contact_id' => $this->customer->id, 'invoice_date' => '2026-03-10', 'due_date' => '2026-04-09', 'lines' => $lines], $invoice->fresh());

    $memo = chargedCreditMemo($lines, ['prices_include_tax' => true]);
    app(SaveCreditMemo::class)->handle(['contact_id' => $this->customer->id, 'credit_memo_date' => '2026-03-12', 'lines' => $lines], $memo->fresh());

    expect($invoice->fresh()->prices_include_tax)->toBeTrue()
        ->and(chargedLines($invoice))->toBe([[2500, 500, 0, 3000]])
        ->and($memo->fresh()->prices_include_tax)->toBeTrue()
        ->and(chargedLines($memo))->toBe([[2500, 500, 0, 3000]])
        ->and(chargedInvoice($lines)->fresh()->prices_include_tax)->toBeFalse();
});

it('balances a foreign-currency receipt whose prices include tax', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');

    $receipt = chargedReceipt([
        ['account_id' => $this->sales->id, 'description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 3333, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id],
        ['account_id' => $this->services->id, 'description' => 'Shipping', 'quantity' => '1', 'unit_price_cents' => 777, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 38],
    ], ['prices_include_tax' => true, 'currency_code' => 'USD', 'fx_rate' => '1.3567', 'deposit_to_account_id' => Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail()->id]);

    app(SalesReceiptPoster::class)->post($receipt);
    $receipt->refresh();

    $entry = JournalEntry::query()->findOrFail($receipt->journal_entry_id);

    // 99.99 + 7.77 = 107.76 USD, exactly, at 1.3567.
    expect(chargedLines($receipt))->toBe([[8928, 446, 625, 9999], [739, 38, 0, 777]])
        ->and($receipt->total_cents)->toBe(10776)
        ->and((int) $receipt->home_total_cents)->toBe(14620)
        ->and($entry->isBalanced())->toBeTrue()
        ->and((int) $entry->lines->sum('debit_cents'))->toBe(14620);
});

// ---- a discount that is an amount ----------------------------------------------

it('takes an amount off a line before tax, clamps it to the line, and lets a percentage win', function () {
    $invoice = chargedInvoice([
        ['account_id' => $this->sales->id, 'description' => 'Kettle', 'quantity' => '2', 'unit_price_cents' => 5000, 'line_discount_cents' => 1234, 'tax_code_id' => $this->gst->id],
        // More than the line is worth: the line comes to nothing, never below.
        ['account_id' => $this->sales->id, 'description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 1000, 'line_discount_cents' => 5000, 'tax_code_id' => $this->gst->id],
        // Both sent: the percentage is used.
        ['account_id' => $this->sales->id, 'description' => 'Tea', 'quantity' => '1', 'unit_price_cents' => 8000, 'line_discount_cents' => 1, 'line_discount_pct' => '25', 'tax_code_id' => $this->gst->id],
    ]);

    expect(chargedLines($invoice))->toBe([[8766, 438, 0, 9204], [0, 0, 0, 0], [6000, 300, 0, 6300]])
        ->and($invoice->fresh()->lines->map(fn ($l) => [(int) $l->line_discount_cents, $l->line_discount_pct])->all())
        ->toBe([[1234, null], [1000, null], [2000, '25.0000']]);

    app(InvoicePoster::class)->post($invoice);

    expect(chargedJournal($invoice))->toBe([['1100', 15504, 0], ['4000', 0, 14766], ['2200', 0, 738]]);
});

// ---- what reads a saved line -----------------------------------------------------

it('reports the tax and the net as stored, so the sales tax report and VAT values need no change', function () {
    $agency = TaxAgency::query()->findOrFail($this->pst->agency_id);

    $receipt = chargedReceipt([
        ['account_id' => $this->sales->id, 'description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'tax_code_id' => $this->vat->id, 'tax_override_cents' => 499],
        ['account_id' => $this->sales->id, 'description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 999, 'tax_code_id' => $this->vat->id],
    ], ['prices_include_tax' => true]);
    app(SalesReceiptPoster::class)->post($receipt);

    $invoice = chargedInvoice([
        ['account_id' => $this->sales->id, 'description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->vat->id, 'tax_override_cents' => 2001],
    ]);
    app(InvoicePoster::class)->post($invoice);

    $start = CarbonImmutable::parse('2026-03-01');
    $end = CarbonImmutable::parse('2026-03-31');

    // Collected, from the ledger: 4.99 stated, 1.66 taken out of 9.99, 20.01 stated.
    expect(app(ReportCalculator::class)->salesTaxForAgency($agency, $start, $end)['collected'])->toBe(2666)
        // Value of sales excluding tax, from the documents: 25.01 + 8.33 + 100.00.
        ->and(app(VatDocumentValues::class)->netSalesCents($agency, $start, $end))->toBe(13334);
});

it('leaves a bill computing exactly as it did', function () {
    $vendor = Contact::create(['display_name' => 'Supplier', 'is_vendor' => true]);
    $expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();

    $bill = app(SaveBill::class)->handle([
        'contact_id' => $vendor->id,
        'bill_no' => 'B-1',
        'bill_date' => '2026-03-10',
        'due_date' => '2026-04-09',
        // Keys a purchase document has no use for are not read.
        'prices_include_tax' => true,
        'lines' => [
            ['account_id' => $expense->id, 'description' => 'Paper', 'quantity' => '3', 'unit_price_cents' => 1000, 'line_discount_pct' => '10', 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id],
            ['account_id' => $expense->id, 'description' => 'Ink', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 501],
        ],
    ]);

    expect(chargedLines($bill))->toBe([[2700, 135, 189, 3024], [10000, 501, 0, 10501]])
        ->and($bill->fresh()->total_cents)->toBe(13525);
});

// ---- a document made from another -------------------------------------------------

it('copies a sales receipt\'s lines to a credit memo that comes to the same amounts to the cent', function (bool $pricesIncludeTax) {
    $fixedOff = Item::factory()->create(['name' => 'Voucher', 'type' => ItemType::Discount, 'income_account_id' => $this->sales->id, 'default_rate_pct' => '25', 'default_price_cents' => 0]);

    $receipt = chargedReceipt([
        // A coupon as an amount, two taxes, both as the shop charged them.
        ['account_id' => $this->sales->id, 'description' => 'Mug', 'quantity' => '2', 'unit_price_cents' => 1499, 'line_discount_cents' => 300, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 121, 'secondary_tax_override_cents' => 168, 'service_date' => '2026-03-09'],
        // A percentage discount, tax worked out.
        ['account_id' => $this->services->id, 'description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 999, 'line_discount_pct' => '12.5', 'tax_code_id' => $this->vat->id],
        ['item_id' => $this->subtotalItem->id],
        // 10% of the subtotal, with its own stated (negative) tax.
        ['item_id' => $this->percentOff->id, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => -26],
        // A Discount item used as a fixed amount, though the item defaults to 25%.
        ['item_id' => $fixedOff->id, 'rate_pct' => null, 'unit_price_cents' => 150],
        ['account_id' => $this->services->id, 'description' => 'Shipping', 'quantity' => '1', 'unit_price_cents' => 850, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 0],
        // A gift card redeemed as its own negative-price line, with the tax
        // the shop took back on it. The credit memo API refuses a negative
        // price on a plain line; the Action, which a copy goes through, takes it.
        ['account_id' => $this->sales->id, 'description' => 'Gift card', 'quantity' => '1', 'unit_price_cents' => -500, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => -24],
    ], ['prices_include_tax' => $pricesIncludeTax]);
    app(SalesReceiptPoster::class)->post($receipt);
    $receipt->refresh();

    $memo = chargedCreditMemo(
        app(SalesLineBuilder::class)->copyLines($receipt->lines),
        ['prices_include_tax' => $receipt->prices_include_tax],
    );
    app(CreditMemoPoster::class)->post($memo);
    $memo->refresh();

    expect(chargedLines($memo))->toBe(chargedLines($receipt))
        ->and([$memo->subtotal_cents, $memo->tax_cents, $memo->total_cents])->toBe([$receipt->subtotal_cents, $receipt->tax_cents, $receipt->total_cents])
        ->and($memo->prices_include_tax)->toBe($pricesIncludeTax)
        ->and($memo->lines->map(fn ($l) => [$l->line_type->value, (string) $l->quantity, (int) $l->unit_price_cents, (int) $l->line_discount_cents, $l->line_discount_pct, $l->rate_pct, $l->tax_override_cents, $l->secondary_tax_override_cents, $l->service_date?->toDateString()])->all())
        ->toBe($receipt->lines->map(fn ($l) => [$l->line_type->value, (string) $l->quantity, (int) $l->unit_price_cents, (int) $l->line_discount_cents, $l->line_discount_pct, $l->rate_pct, $l->tax_override_cents, $l->secondary_tax_override_cents, $l->service_date?->toDateString()])->all());

    // The credit memo's entry is the receipt's, mirrored: income and tax come
    // back out for the same amounts.
    $legs = fn (Model $document): array => collect(chargedJournal($document))
        ->reject(fn (array $leg): bool => in_array($leg[0], ['1200', '1100'], true))
        ->mapWithKeys(fn (array $leg): array => [$leg[0] => $leg[1] - $leg[2]])
        ->all();

    expect($legs($memo))->toBe(array_map(fn (int $amount): int => -$amount, $legs($receipt)));
})->with(['prices that include tax' => [true], 'tax on top' => [false]]);

it('leaves a payment line out of a copy, and carries the columns it is asked to', function () {
    $receipt = chargedReceipt([
        ['account_id' => $this->sales->id, 'description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 1000, 'fund_id' => null, 'class_id' => null],
    ]);

    $copies = app(SalesLineBuilder::class)->copyLines($receipt->fresh()->lines, ['fund_id']);

    expect($copies)->toHaveCount(1)
        ->and($copies[0])->toHaveKeys(['fund_id', 'rate_pct', 'tax_override_cents', 'secondary_tax_override_cents', 'line_discount_cents', 'line_discount_pct'])
        ->and($copies[0]['quantity'])->toBe('1.0000')
        ->and($copies[0]['tax_override_cents'])->toBeNull();

    $payment = Item::factory()->create(['name' => 'Deposit taken', 'type' => ItemType::Payment, 'income_account_id' => null, 'deposit_account_id' => $this->undeposited->id]);
    $invoice = chargedInvoice([
        ['account_id' => $this->sales->id, 'description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000],
        ['item_id' => $payment->id, 'unit_price_cents' => 2500],
    ]);

    expect(app(SalesLineBuilder::class)->copyLines($invoice->fresh()->lines))->toHaveCount(1);
});
