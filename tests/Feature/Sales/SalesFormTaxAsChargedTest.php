<?php

use App\Actions\Banking\SaveDeposit;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\InvoiceLayout;
use App\Enums\ItemType;
use App\Enums\TaxAppliesTo;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\FormStyle;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Item;
use App\Models\SalesReceipt;
use App\Models\TaxCode;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Reporting\InvoicePdfRenderer;
use App\Support\Tax\LineTaxBreakdown;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;
use Smalot\PdfParser\Parser;

/*
 * The invoice, sales receipt and credit memo forms, and the pages and prints
 * that show those documents, when a document carries what an online shop sent
 * over the API: a tax amount stated per line, prices that include tax, and a
 * line discount that is an amount. The forms have no input for the stated tax
 * or the amount, so they carry both through an edit.
 */

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::Canada, 'BC')->create();
    $this->owner = actAsCompanyOwner($this->company);
    app()->instance('current_company', $this->company);

    $this->sales = Account::query()->where('code', '4000')->firstOrFail();
    $this->undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->pst = TaxCode::query()->where('code', 'PST-BC')->firstOrFail();
    $this->vat = TaxCode::create([
        'code' => 'VAT20', 'name' => 'VAT (20%)', 'rate_basis_points' => 2000, 'agency_id' => $this->pst->agency_id,
        'applies_to' => TaxAppliesTo::Both, 'is_recoverable' => true, 'is_active' => true,
    ]);
    $this->customer = Contact::create(['display_name' => 'Online Shopper', 'is_customer' => true, 'email' => 'shopper@example.com']);

    // The invoice and credit memo forms hide the Disc % column until it is turned on.
    InvoiceSetting::updateOrCreate(['company_id' => $this->company->id], ['show_discount_column' => true, 'show_tax_column' => true]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

/**
 * One of the three documents, saved the way the API saves it and posted.
 *
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $extra
 */
function shopDocument(string $kind, array $lines, array $extra = []): Model
{
    $t = test();
    $lines = array_map(fn (array $line): array => ['account_id' => $t->sales->id, ...$line], $lines);

    $document = match ($kind) {
        'invoice' => app(SaveInvoice::class)->handle(['contact_id' => $t->customer->id, 'invoice_date' => '2026-03-10', 'due_date' => '2026-04-09', 'lines' => $lines, ...$extra]),
        'sales receipt' => app(SaveSalesReceipt::class)->handle(['contact_id' => $t->customer->id, 'receipt_date' => '2026-03-11', 'deposit_to_account_id' => $t->undeposited->id, 'lines' => $lines, ...$extra]),
        'credit memo' => app(SaveCreditMemo::class)->handle(['contact_id' => $t->customer->id, 'credit_memo_date' => '2026-03-12', 'lines' => $lines, ...$extra]),
    };

    match ($kind) {
        'invoice' => app(InvoicePoster::class)->post($document),
        'sales receipt' => app(SalesReceiptPoster::class)->post($document),
        'credit memo' => app(CreditMemoPoster::class)->post($document),
    };

    return $document->fresh();
}

/**
 * The document's edit form, and the name of its save action.
 *
 * @return array{0: Livewire\Features\SupportTesting\Testable, 1: string}
 */
function shopForm(string $kind, Model $document): array
{
    $company = test()->company;

    return match ($kind) {
        'invoice' => [Livewire::test('pages::invoices.form', ['company' => $company, 'invoice' => $document]), 'postInvoice'],
        'sales receipt' => [Livewire::test('pages::sales-receipts.form', ['company' => $company, 'receipt' => $document]), 'post'],
        'credit memo' => [Livewire::test('pages::credit-memos.form', ['company' => $company, 'credit_memo' => $document]), 'postCreditMemo'],
    };
}

/**
 * @return list<array{0: int, 1: int, 2: int, 3: int}>
 */
function shopLines(Model $document): array
{
    return $document->fresh()->lines->map(fn ($line): array => [
        (int) $line->line_subtotal_cents, (int) $line->line_tax_cents, (int) $line->secondary_tax_cents, (int) $line->line_total_cents,
    ])->all();
}

dataset('the three forms', ['invoice', 'sales receipt', 'credit memo']);

// ---- a stated tax --------------------------------------------------------------

it('keeps a line\'s stated tax while that line is untouched', function (string $kind) {
    $document = shopDocument($kind, [
        ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 501, 'secondary_tax_override_cents' => 699],
        ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 2000, 'tax_code_id' => $this->gst->id],
    ]);

    [$form, $save] = shopForm($kind, $document);

    // It opens with the tax it was saved with.
    $form->assertSet('lines.0.tax', 501)
        ->assertSet('lines.0.secondary_tax', 699)
        ->assertSet('lines.0.tax_override', 501)
        ->assertSet('lines.0.secondary_tax_override', 699)
        ->assertSet('lines.1.tax_override', null);

    // Its wording changes, and so does another line's quantity (which re-works
    // every line): the stated tax stays where it is.
    $form->set('lines.0.description', 'Kettle, steel')
        ->set('lines.1.quantity', '4')
        ->assertSet('lines.0.tax', 501)
        ->assertSet('lines.0.secondary_tax', 699)
        ->assertSet('lines.0.total', 11200)
        ->assertSet('lines.1.tax', 400)
        ->call($save)
        ->assertHasNoErrors();

    $saved = $document->fresh();

    expect(shopLines($document))->toBe([[10000, 501, 699, 11200], [8000, 400, 0, 8400]])
        ->and($saved->lines[0]->tax_override_cents)->toBe(501)
        ->and($saved->lines[0]->secondary_tax_override_cents)->toBe(699)
        ->and($saved->lines[0]->description)->toBe('Kettle, steel')
        ->and($saved->lines[1]->tax_override_cents)->toBeNull()
        ->and($saved->total_cents)->toBe(19600);
})->with('the three forms');

it('works the tax out again once the line it was stated for changes', function (string $kind, string $field, mixed $value, array $expected) {
    $document = shopDocument($kind, [
        ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 501],
    ]);

    [$form, $save] = shopForm($kind, $document);

    $form->set("lines.0.{$field}", $value instanceof Closure ? $value() : $value)
        ->assertSet('lines.0.tax_override', null)
        ->assertSet('lines.0.tax_basis', '')
        ->call($save)
        ->assertHasNoErrors();

    expect(shopLines($document))->toBe([$expected])
        ->and($document->fresh()->lines[0]->tax_override_cents)->toBeNull();
})->with('the three forms')->with([
    'its quantity' => ['quantity', '2', [20000, 1000, 0, 21000]],
    'its price' => ['unit_price', '50.00', [5000, 250, 0, 5250]],
    'its discount' => ['discount_pct', '10', [9000, 450, 0, 9450]],
    'its tax codes' => ['tax_code_ids', fn () => [test()->gst->id, test()->pst->id], [10000, 500, 700, 11200]],
]);

it('keeps a stated tax when a field is typed over with the same value', function () {
    $invoice = shopDocument('invoice', [
        ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 501],
    ]);

    [$form, $save] = shopForm('invoice', $invoice);

    // "1.0" is the same quantity as "1", and "100" the same price as "100.00".
    $form->set('lines.0.quantity', '1.0')
        ->set('lines.0.unit_price', '100')
        ->assertSet('lines.0.tax_override', 501)
        ->assertSet('lines.0.tax', 501)
        ->call($save)
        ->assertHasNoErrors();

    expect(shopLines($invoice))->toBe([[10000, 501, 0, 10501]]);
});

it('drops a percentage discount line\'s stated tax when the line above it changes', function () {
    $promo = Item::factory()->create(['name' => 'Promo', 'type' => ItemType::Discount, 'income_account_id' => $this->sales->id, 'default_rate_pct' => '10', 'default_price_cents' => 0]);

    $receipt = shopDocument('sales receipt', [
        ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id],
        // 10% of the line above: −10.00, on which the shop stated −0.51 of tax.
        ['item_id' => $promo->id, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => -51],
    ]);

    expect(shopLines($receipt))->toBe([[10000, 500, 0, 10500], [-1000, -51, 0, -1051]]);

    [$form, $save] = shopForm('sales receipt', $receipt);

    // Untouched, it stays through an edit of something else.
    $form->set('lines.0.description', 'Kettle, steel')
        ->assertSet('lines.1.tax', -51)
        // The discount line itself is not edited, but it is now 10% of 200.00.
        ->set('lines.0.quantity', '2')
        ->assertSet('lines.1.subtotal', -2000)
        ->assertSet('lines.1.tax_override', null)
        ->assertSet('lines.1.tax', -100)
        ->call($save)
        ->assertHasNoErrors();

    expect(shopLines($receipt))->toBe([[20000, 1000, 0, 21000], [-2000, -100, 0, -2100]]);
});

// ---- prices that include tax ---------------------------------------------------

it('opens a tax-inclusive document with the box ticked, and saves it back unchanged', function (string $kind) {
    $document = shopDocument($kind, [
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'tax_code_id' => $this->vat->id],
        ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 11200, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 501],
    ], ['prices_include_tax' => true]);

    [$form, $save] = shopForm($kind, $document);

    $form->assertSet('prices_include_tax', true)
        ->assertSee('Amounts include tax')
        // Each line's Amount is what its price multiplies out to.
        ->assertSet('lines.0.amount', 3000)
        ->assertSet('lines.0.subtotal', 2500)
        ->assertSet('lines.1.amount', 11200)
        ->set('lines.0.description', 'Tea, loose leaf')
        ->assertSet('lines.0.total', 3000)
        ->assertSet('lines.0.tax', 500)
        ->assertSet('lines.1.tax', 501)
        ->assertSet('lines.1.subtotal', 9999)
        ->call($save)
        ->assertHasNoErrors();

    expect(shopLines($document))->toBe([[2500, 500, 0, 3000], [9999, 501, 700, 11200]])
        ->and($document->fresh()->prices_include_tax)->toBeTrue()
        ->and($document->fresh()->total_cents)->toBe(14200);
})->with('the three forms');

it('re-works every line when the box is ticked or cleared, and keeps the tax a line states', function (string $kind) {
    $document = shopDocument($kind, [
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'tax_code_id' => $this->vat->id],
        ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 501],
    ]);

    [$form, $save] = shopForm($kind, $document);

    $form->assertSet('prices_include_tax', false)
        ->assertSet('lines.0.total', 3600)
        ->set('prices_include_tax', true)
        // The same prices are now gross.
        ->assertSet('lines.0.total', 3000)
        ->assertSet('lines.0.subtotal', 2500)
        ->assertSet('lines.0.tax', 500)
        // What the shop charged is still what it charged: 5.01, now inside the 100.00.
        ->assertSet('lines.1.tax_override', 501)
        ->assertSet('lines.1.total', 10000)
        ->assertSet('lines.1.tax', 501)
        ->assertSet('lines.1.subtotal', 9499)
        ->call($save)
        ->assertHasNoErrors();

    expect(shopLines($document))->toBe([[2500, 500, 0, 3000], [9499, 501, 0, 10000]])
        ->and($document->fresh()->prices_include_tax)->toBeTrue()
        ->and($document->fresh()->lines[1]->tax_override_cents)->toBe(501)
        ->and($document->fresh()->total_cents)->toBe(13000);

    // And back again.
    [$form, $save] = shopForm($kind, $document->fresh());

    $form->assertSet('prices_include_tax', true)
        ->set('prices_include_tax', false)
        ->assertSet('lines.0.total', 3600)
        ->assertSet('lines.1.tax', 501)
        ->call($save)
        ->assertHasNoErrors();

    expect(shopLines($document))->toBe([[3000, 600, 0, 3600], [10000, 501, 0, 10501]])
        ->and($document->fresh()->lines[1]->tax_override_cents)->toBe(501)
        ->and($document->fresh()->prices_include_tax)->toBeFalse();
})->with('the three forms');

it('leaves a document as it was when the box is ticked and cleared again', function (string $kind) {
    $document = shopDocument($kind, [
        ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 501, 'secondary_tax_override_cents' => 699],
        ['description' => 'Mug', 'quantity' => '2', 'unit_price_cents' => 1499, 'line_discount_cents' => 300, 'tax_code_id' => $this->gst->id],
    ]);

    $before = shopLines($document);

    [$form, $save] = shopForm($kind, $document);

    $form->set('prices_include_tax', true)
        ->set('prices_include_tax', false)
        ->assertSet('lines.0.tax_override', 501)
        ->assertSet('lines.0.secondary_tax_override', 699)
        ->call($save)
        ->assertHasNoErrors();

    $saved = $document->fresh();

    expect(shopLines($document))->toBe($before)
        ->and($before[0])->toBe([10000, 501, 699, 11200])
        ->and([$saved->lines[0]->tax_override_cents, $saved->lines[0]->secondary_tax_override_cents])->toBe([501, 699])
        ->and((int) $saved->lines[1]->line_discount_cents)->toBe(300);
})->with('the three forms');

it('says by the lines why a stated tax larger than a line whose price now includes it can\'t be saved', function (string $kind) {
    // 1.00 with 1.50 of tax on top, as some shop charged it. Inside a 1.00
    // price there is no room for 1.50 of tax.
    $document = shopDocument($kind, [
        ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id],
        ['description' => 'Deposit return', 'quantity' => '1', 'unit_price_cents' => 100, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 150],
    ]);

    $before = shopLines($document);

    [$form, $save] = shopForm($kind, $document);

    $form->set('prices_include_tax', true)
        ->call($save)
        ->assertHasErrors(['lines.1.tax_override_cents'])
        ->assertSeeHtml('data-test="line-stated-tax-error"')
        ->assertSee('Line 2: The tax on this line is more than the line\'s amount, which already includes it.')
        ->assertNoRedirect();

    // Nothing was written, and clearing the box again saves.
    expect(shopLines($document))->toBe($before)
        ->and($document->fresh()->prices_include_tax)->toBeFalse();

    $form->set('prices_include_tax', false)
        ->call($save)
        ->assertHasNoErrors();

    expect(shopLines($document))->toBe($before);
})->with('the three forms');

it('refuses a stated tax outside the range the API allows', function (string $kind) {
    $document = shopDocument($kind, [
        ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 501],
    ]);

    [$form, $save] = shopForm($kind, $document);

    // The form has no input for this; it takes a request written by hand.
    $form->set('lines.0.tax_override', 5_000_000_000_000)
        ->call($save)
        ->assertHasErrors(['lines.0.tax_override'])
        ->assertSeeHtml('data-test="line-stated-tax-error"');

    [$form, $save] = shopForm($kind, $document->fresh());

    $form->set('lines.0.tax_override', -1_000_000_000_000)
        ->call($save)
        ->assertHasErrors(['lines.0.tax_override']);

    expect(shopLines($document))->toBe([[10000, 501, 0, 10501]]);
})->with('the three forms');

it('takes an invoice\'s own discount off the gross amounts on the form, as it is saved', function () {
    InvoiceSetting::updateOrCreate(['company_id' => $this->company->id], ['show_document_discount' => true]);

    $invoice = shopDocument('invoice', [
        ['description' => 'Tea', 'quantity' => '4', 'unit_price_cents' => 3000, 'tax_code_id' => $this->vat->id],
    ], ['prices_include_tax' => true]);

    [$form] = shopForm('invoice', $invoice);

    $form->set('document_discount_pct', '10');

    expect($form->get('totals'))->toMatchArray(['subtotal' => 10000, 'tax' => 1800, 'discount' => 1000, 'total' => 10800]);

    $form->call('postInvoice')->assertHasNoErrors();

    expect($invoice->fresh()->document_discount_cents)->toBe(1000)
        ->and($invoice->fresh()->total_cents)->toBe(10800);
});

it('starts a new document with tax added on top, and saves it tax-inclusive when the box is ticked', function () {
    Livewire::test('pages::sales-receipts.form', ['company' => $this->company])
        ->assertSet('prices_include_tax', false)
        ->set('deposit_to_account_id', $this->undeposited->id)
        ->set('lines.0.account_id', $this->sales->id)
        ->set('lines.0.description', 'Tea')
        ->set('lines.0.quantity', '3')
        ->set('lines.0.unit_price', '9.99')
        ->set('lines.0.tax_code_ids', [$this->vat->id])
        ->assertSet('lines.0.total', 3596)
        ->set('prices_include_tax', true)
        ->assertSet('lines.0.total', 2997)
        ->assertSet('lines.0.subtotal', 2498)
        ->call('post')
        ->assertHasNoErrors();

    $receipt = SalesReceipt::query()->firstOrFail();

    expect($receipt->prices_include_tax)->toBeTrue()
        ->and(shopLines($receipt))->toBe([[2498, 499, 0, 2997]]);
});

// ---- a discount that is an amount ----------------------------------------------

it('shows a line\'s amount discount and keeps it, and the total, when something else is edited', function (string $kind) {
    $document = shopDocument($kind, [
        ['description' => 'Kettle', 'quantity' => '3', 'unit_price_cents' => 1999, 'line_discount_cents' => 1234, 'tax_code_id' => $this->gst->id],
        ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 2000, 'line_discount_pct' => '10'],
    ]);

    expect($document->total_cents)->toBe(6801);

    [$form, $save] = shopForm($kind, $document);

    $form->assertSet('lines.0.discount_cents', 1234)
        ->assertSet('lines.0.discount_pct', '')
        // A percentage is still a percentage.
        ->assertSet('lines.1.discount_cents', 0)
        ->assertSet('lines.1.discount_pct', '10')
        ->assertSeeHtml('data-test="line-discount-amount"')
        ->assertSee('12.34 off')
        ->set('lines.0.description', 'Kettle, steel')
        ->set('lines.1.description', 'Mug, blue')
        ->assertSet('lines.0.subtotal', 4763)
        ->call($save)
        ->assertHasNoErrors();

    $saved = $document->fresh();

    expect(shopLines($document))->toBe([[4763, 238, 0, 5001], [1800, 0, 0, 1800]])
        ->and((int) $saved->lines[0]->line_discount_cents)->toBe(1234)
        ->and($saved->lines[0]->line_discount_pct)->toBeNull()
        ->and($saved->total_cents)->toBe(6801);
})->with('the three forms');

it('shows an invoice line\'s amount discount, and lets it be removed, with the Disc % column switched off', function () {
    // The column is off until someone turns it on.
    InvoiceSetting::updateOrCreate(['company_id' => $this->company->id], ['show_discount_column' => false]);

    $invoice = shopDocument('invoice', [
        ['description' => 'Mug', 'quantity' => '2', 'unit_price_cents' => 1499, 'line_discount_cents' => 300, 'tax_code_id' => $this->gst->id],
        ['description' => 'Tea', 'quantity' => '1', 'unit_price_cents' => 1000, 'line_discount_pct' => '10'],
    ]);

    [$form, $save] = shopForm('invoice', $invoice);

    // 2 × 14.99 shows as 26.98 before tax for a reason the page gives.
    $form->assertDontSeeHtml('data-test="line-discount-pct"')
        ->assertSee('3.00 off')
        ->assertSeeHtml('data-test="line-discount-amount-remove"')
        ->assertSet('lines.0.subtotal', 2698);

    // Once only, and never for a percentage.
    expect(substr_count($form->html(), 'data-test="line-discount-amount"'))->toBe(1);

    // What its button does.
    $form->set('lines.0.discount_cents', 0)
        ->assertSet('lines.0.subtotal', 2998)
        ->assertDontSeeHtml('data-test="line-discount-amount"')
        ->call($save)
        ->assertHasNoErrors();

    expect((int) $invoice->fresh()->lines[0]->line_discount_cents)->toBe(0)
        // The percentage on the other line, which the page never showed, is kept.
        ->and($invoice->fresh()->lines[1]->line_discount_pct)->toBe('10.0000');

    // With the column on, the amount shows in its cell, still only once.
    InvoiceSetting::updateOrCreate(['company_id' => $this->company->id], ['show_discount_column' => true]);
    $again = shopDocument('invoice', [['description' => 'Mug', 'quantity' => '2', 'unit_price_cents' => 1499, 'line_discount_cents' => 300]]);

    [$form] = shopForm('invoice', $again);

    expect(substr_count($form->html(), 'data-test="line-discount-amount"'))->toBe(1);
});

it('keeps an amount discount when the quantity or price changes, never taking a line below zero', function () {
    $receipt = shopDocument('sales receipt', [
        ['description' => 'Kettle', 'quantity' => '3', 'unit_price_cents' => 1999, 'line_discount_cents' => 1234],
    ]);

    [$form, $save] = shopForm('sales receipt', $receipt);

    // It is an amount off, not a share of the line: 4 × 19.99 − 12.34.
    $form->set('lines.0.quantity', '4')
        ->assertSet('lines.0.discount_cents', 1234)
        ->assertSet('lines.0.subtotal', 6762)
        // A line worth less than the discount comes to nothing.
        ->set('lines.0.quantity', '1')
        ->set('lines.0.unit_price', '5.00')
        ->assertSet('lines.0.subtotal', 0)
        ->set('lines.0.unit_price', '20.00')
        ->assertSet('lines.0.subtotal', 766)
        ->call($save)
        ->assertHasNoErrors();

    expect(shopLines($receipt))->toBe([[766, 0, 0, 766]])
        ->and((int) $receipt->fresh()->lines[0]->line_discount_cents)->toBe(1234);
});

it('replaces an amount discount with a percentage once one is typed', function (string $kind) {
    $document = shopDocument($kind, [
        ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'line_discount_cents' => 1234],
    ]);

    [$form, $save] = shopForm($kind, $document);

    $form->set('lines.0.discount_pct', '25')
        ->assertSet('lines.0.discount_cents', 0)
        ->assertSet('lines.0.subtotal', 7500)
        ->assertDontSeeHtml('data-test="line-discount-amount"')
        ->call($save)
        ->assertHasNoErrors();

    $line = $document->fresh()->lines[0];

    expect([(int) $line->line_discount_cents, $line->line_discount_pct, (int) $line->line_subtotal_cents])->toBe([2500, '25.0000', 7500]);
})->with('the three forms');

it('clears an amount discount from the line', function (string $kind) {
    $document = shopDocument($kind, [
        ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'line_discount_cents' => 1234],
    ]);

    [$form, $save] = shopForm($kind, $document);

    // What the remove button beside the amount does.
    $form->set('lines.0.discount_cents', 0)
        ->assertSet('lines.0.subtotal', 10000)
        ->assertDontSeeHtml('data-test="line-discount-amount"')
        ->call($save)
        ->assertHasNoErrors();

    $line = $document->fresh()->lines[0];

    expect([(int) $line->line_discount_cents, $line->line_discount_pct, (int) $line->line_subtotal_cents])->toBe([0, null, 10000]);
})->with('the three forms');

// ---- a sales receipt a deposit holds ---------------------------------------------

it('keeps a held sales receipt\'s stated tax through an edit, and refuses the checkbox when it would change the total', function () {
    // 3 × 10.00 including 20%, with 4.99 of tax as the shop charged it: 30.00,
    // which a deposit has since moved to the bank.
    $receipt = shopDocument('sales receipt', [
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'tax_code_id' => $this->vat->id, 'tax_override_cents' => 499],
    ], ['prices_include_tax' => true]);

    $deposit = app(SaveDeposit::class)->handle([
        'bank_account_id' => Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail()->id,
        'deposit_date' => '2026-03-12',
        'lines' => [['sales_receipt_id' => $receipt->id]],
    ]);
    app(DepositPoster::class)->post($deposit);

    $reason = "This sales receipt is on deposit {$deposit->fresh()->deposit_no}, so its total and the account it was received into can't change. Remove it from the deposit, or delete the deposit, first.";

    // Clearing the box puts the 4.99 of tax on top of the 30.00 the deposit banked.
    [$form, $save] = shopForm('sales receipt', $receipt->fresh());

    $form->set('prices_include_tax', false)
        ->assertSet('lines.0.total', 3499)
        ->call($save)
        ->assertHasErrors(['lines' => $reason])
        ->assertNoRedirect();

    expect($receipt->fresh()->prices_include_tax)->toBeTrue()
        ->and(shopLines($receipt))->toBe([[2501, 499, 0, 3000]]);

    // Anything that leaves the total alone still saves, stated tax and all.
    [$form, $save] = shopForm('sales receipt', $receipt->fresh());

    $form->set('lines.0.description', 'Tea, loose leaf')
        ->call($save)
        ->assertHasNoErrors();

    expect(shopLines($receipt))->toBe([[2501, 499, 0, 3000]])
        ->and($receipt->fresh()->lines[0]->tax_override_cents)->toBe(499)
        ->and($receipt->fresh()->lines[0]->description)->toBe('Tea, loose leaf');
});

// ---- a credit memo made from an invoice ----------------------------------------

it('credits an invoice in the invoice\'s own terms: inclusive prices, stated tax and amount discounts', function () {
    $invoice = shopDocument('invoice', [
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 999, 'line_discount_cents' => 250, 'tax_code_id' => $this->vat->id, 'tax_override_cents' => 457],
        ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 11200, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 501, 'secondary_tax_override_cents' => 699],
        ['description' => 'Shipping', 'quantity' => '1', 'unit_price_cents' => 850, 'tax_code_id' => $this->gst->id],
    ], ['prices_include_tax' => true]);

    $form = Livewire::withQueryParams(['invoice' => $invoice->id])
        ->test('pages::credit-memos.form', ['company' => $this->company]);

    $form->assertSet('prices_include_tax', true)
        ->assertSet('lines.0.discount_cents', 250)
        ->assertSet('lines.0.tax_override', 457)
        ->assertSet('lines.1.tax_override', 501)
        ->assertSet('lines.1.secondary_tax_override', 699)
        ->assertSet('lines.2.tax_override', null)
        ->call('postCreditMemo')
        ->assertHasNoErrors();

    $memo = CreditMemo::query()->firstOrFail();

    // Line for line and to the cent what was invoiced.
    expect($memo->prices_include_tax)->toBeTrue()
        ->and(shopLines($memo))->toBe(shopLines($invoice))
        ->and(shopLines($memo))->toBe([[2290, 457, 0, 2747], [10000, 501, 699, 11200], [810, 40, 0, 850]])
        ->and([$memo->subtotal_cents, $memo->tax_cents, $memo->total_cents])->toBe([$invoice->subtotal_cents, $invoice->tax_cents, $invoice->total_cents])
        ->and($memo->lines->pluck('tax_override_cents')->all())->toBe([457, 501, null])
        ->and((int) $memo->lines[0]->line_discount_cents)->toBe(250);
});

it('credits only part of a line at the rate, not at the tax stated for the whole line', function () {
    $invoice = shopDocument('invoice', [
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 151],
        ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 501],
    ]);

    Livewire::withQueryParams(['invoice' => $invoice->id])
        ->test('pages::credit-memos.form', ['company' => $this->company])
        // One of the three is returned: the tax for three no longer applies.
        ->set('lines.0.quantity', '1')
        ->assertSet('lines.0.tax_override', null)
        ->assertSet('lines.0.tax', 50)
        ->assertSet('lines.1.tax', 501)
        ->call('postCreditMemo')
        ->assertHasNoErrors();

    expect(shopLines(CreditMemo::query()->firstOrFail()))->toBe([[1000, 50, 0, 1050], [10000, 501, 0, 10501]]);
});

it('credits part of an invoice line with that part of its amount discount', function () {
    // 3 × 10.00 with 9.00 off: 7.00 each, plus 5%.
    $invoice = shopDocument('invoice', [
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'line_discount_cents' => 900, 'tax_code_id' => $this->gst->id],
        // 10.00 off three does not divide: 3.33 for one, 6.67 for two.
        ['description' => 'Mug', 'quantity' => '3', 'unit_price_cents' => 2000, 'line_discount_cents' => 1000],
        ['description' => 'Kettle', 'quantity' => '2', 'unit_price_cents' => 5000, 'line_discount_cents' => 500],
        ['description' => 'Tray', 'quantity' => '2', 'unit_price_cents' => 5000, 'line_discount_cents' => 500],
    ]);

    $form = Livewire::withQueryParams(['invoice' => $invoice->id])
        ->test('pages::credit-memos.form', ['company' => $this->company]);

    // One of the three teas came back: 7.00 + 0.35, not 10.00 − 9.00.
    $form->assertSet('lines.0.discount_cents', 900)
        ->set('lines.0.quantity', '1')
        ->assertSet('lines.0.discount_cents', 300)
        ->assertSet('lines.0.subtotal', 700)
        ->assertSet('lines.0.tax', 35)
        ->assertSee('3.00 off')
        // Two of the mugs, then one, then all three again: always a share of
        // the invoice's 10.00, never of the last share.
        ->set('lines.1.quantity', '2')
        ->assertSet('lines.1.discount_cents', 667)
        ->set('lines.1.quantity', '1')
        ->assertSet('lines.1.discount_cents', 333)
        ->set('lines.1.quantity', '3')
        ->assertSet('lines.1.discount_cents', 1000)
        ->set('lines.1.quantity', '2')
        // A percentage typed instead is the person's own discount: it is not scaled.
        ->set('lines.2.discount_pct', '10')
        ->set('lines.2.quantity', '1')
        ->assertSet('lines.2.discount_cents', 0)
        ->assertSet('lines.2.subtotal', 4500)
        // Nor is a discount they took off brought back by a new quantity.
        ->set('lines.3.discount_cents', 0)
        ->set('lines.3.quantity', '1')
        ->assertSet('lines.3.discount_cents', 0)
        ->assertSet('lines.3.subtotal', 5000)
        ->call('postCreditMemo')
        ->assertHasNoErrors();

    $memo = CreditMemo::query()->firstOrFail();

    expect(shopLines($memo))->toBe([[700, 35, 0, 735], [3333, 0, 0, 3333], [4500, 0, 0, 4500], [5000, 0, 0, 5000]])
        ->and($memo->lines->map(fn ($l) => [(int) $l->line_discount_cents, $l->line_discount_pct])->all())
        ->toBe([[300, null], [667, null], [500, '10.0000'], [0, null]]);
});

it('gives a re-charge no share of an invoice line\'s discount, and keeps a fixed amount on a credit memo\'s own line', function () {
    $invoice = shopDocument('invoice', [
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'line_discount_cents' => 900],
        ['description' => 'Mug', 'quantity' => '4', 'unit_price_cents' => 2000],
    ]);

    // A negative quantity re-charges the customer: there is nothing to discount.
    Livewire::withQueryParams(['invoice' => $invoice->id])
        ->test('pages::credit-memos.form', ['company' => $this->company])
        ->set('lines.0.quantity', '-1')
        ->assertSet('lines.0.discount_cents', 0)
        ->assertSet('lines.0.subtotal', -1000)
        // More than was invoiced takes the same rate per unit: 3.00 each.
        ->set('lines.0.quantity', '4')
        ->assertSet('lines.0.discount_cents', 1200)
        ->assertSet('lines.0.subtotal', 2800);

    // A credit memo saved with an amount discount of its own, opened again:
    // the amount is that line's, whatever its quantity becomes.
    $memo = shopDocument('credit memo', [['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'line_discount_cents' => 900]]);

    [$form, $save] = shopForm('credit memo', $memo);

    $form->set('lines.0.quantity', '2')
        ->assertSet('lines.0.discount_cents', 900)
        ->assertSet('lines.0.subtotal', 1100)
        ->call($save)
        ->assertHasNoErrors();

    expect(shopLines($memo))->toBe([[1100, 0, 0, 1100]]);
});

it('keeps the invoice\'s tax codes on a credit memo, untaxed lines included, whatever the customer\'s default tax code', function () {
    // The customer is normally charged GST; shipping on this invoice was not taxed.
    $this->customer->update(['default_tax_code_id' => $this->gst->id]);

    $invoice = shopDocument('invoice', [
        ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 501],
        ['description' => 'Shipping, untaxed', 'quantity' => '1', 'unit_price_cents' => 850],
    ]);

    expect($invoice->total_cents)->toBe(11351);

    $form = Livewire::withQueryParams(['invoice' => $invoice->id])
        ->test('pages::credit-memos.form', ['company' => $this->company]);

    $form->assertSet('lines.0.tax_code_id', $this->gst->id)
        ->assertSet('lines.1.tax_code_id', null)
        ->assertSet('lines.1.tax', 0)
        ->assertSet('lines.1.total', 850);

    expect($form->get('totals')['total'])->toBe(11351);

    // Picking the customer again (or another with a default) still leaves the
    // invoice's lines alone, while a line added by hand takes the defaults, both of them.
    $other = Contact::create(['display_name' => 'Head office', 'is_customer' => true, 'default_tax_code_id' => $this->pst->id, 'default_secondary_tax_code_id' => $this->gst->id]);

    $form->call('addLine')
        ->call('selectContact', $other->id)
        ->assertSet('lines.0.secondary_tax_code_id', null)
        ->assertSet('lines.1.tax_code_id', null)
        ->assertSet('lines.1.secondary_tax_code_id', null)
        ->assertSet('lines.2.tax_code_id', $this->pst->id)
        ->assertSet('lines.2.secondary_tax_code_id', $this->gst->id)
        ->call('removeLine', 2)
        ->call('selectContact', $this->customer->id)
        ->assertSet('lines.1.tax_code_id', null)
        ->call('postCreditMemo')
        ->assertHasNoErrors();

    $memo = CreditMemo::query()->firstOrFail();

    // To the cent what was invoiced: 100.00 + 5.01, and 8.50 with no tax.
    expect(shopLines($memo))->toBe(shopLines($invoice))
        ->and($memo->total_cents)->toBe(11351)
        ->and($memo->lines->pluck('tax_code_id')->all())->toBe([$this->gst->id, null]);
});

it('still gives a new credit memo\'s blank line the customer\'s default tax code', function () {
    $this->customer->update(['default_tax_code_id' => $this->gst->id]);

    Livewire::test('pages::credit-memos.form', ['company' => $this->company])
        ->call('selectContact', $this->customer->id)
        ->assertSet('lines.0.tax_code_id', $this->gst->id);
});

it('credits a marked-up invoice line at what it came to, as a credit memo has no markup', function () {
    $invoice = shopDocument('invoice', [
        // 100.00 plus a 10% markup: 110.00, with 5.51 of tax stated on it.
        ['description' => 'Parts', 'quantity' => '1', 'unit_price_cents' => 10000, 'line_markup_pct' => '10', 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 551],
    ]);

    expect(shopLines($invoice))->toBe([[11000, 551, 0, 11551]]);

    Livewire::withQueryParams(['invoice' => $invoice->id])
        ->test('pages::credit-memos.form', ['company' => $this->company])
        ->call('postCreditMemo')
        ->assertHasNoErrors();

    $memo = CreditMemo::query()->firstOrFail();

    expect(shopLines($memo))->toBe(shopLines($invoice))
        ->and($memo->lines[0]->unit_price_cents)->toBe(11000)
        ->and($memo->lines[0]->tax_override_cents)->toBe(551);
});

// ---- what shows a document -------------------------------------------------------

it('says on the show page that prices include tax and which tax is as charged', function (string $kind, string $page, string $parameter) {
    $inclusive = shopDocument($kind, [
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'tax_code_id' => $this->vat->id, 'tax_override_cents' => 499],
    ], ['prices_include_tax' => true]);

    Livewire::test($page, ['company' => $this->company, $parameter => $inclusive])
        ->assertSee('Prices include tax.')
        ->assertSeeHtml('data-test="line-tax-as-charged"')
        // The gross amount of the line.
        ->assertSee('30.00');

    $ordinary = shopDocument($kind, [
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'tax_code_id' => $this->vat->id],
    ]);

    Livewire::test($page, ['company' => $this->company, $parameter => $ordinary])
        ->assertDontSee('Prices include tax.')
        ->assertDontSeeHtml('data-test="line-tax-as-charged"');
})->with([
    'invoice' => ['invoice', 'pages::invoices.show', 'invoice'],
    'sales receipt' => ['sales receipt', 'pages::sales-receipts.show', 'receipt'],
    'credit memo' => ['credit memo', 'pages::credit-memos.show', 'credit_memo'],
]);

it('shows the amount of fixed and percentage line discounts on the sales receipt page and PDF', function () {
    $receipt = shopDocument('sales receipt', [
        ['description' => 'Kettle', 'quantity' => '3', 'unit_price_cents' => 1999, 'line_discount_cents' => 1234],
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 999, 'line_discount_pct' => '10'],
        ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 1499],
    ]);

    $page = Livewire::test('pages::sales-receipts.show', ['company' => $this->company, 'receipt' => $receipt])->html();
    $pdf = $this->get(route('sales-receipts.print', ['company' => $this->company->slug, 'receipt' => $receipt->id]))->assertOk();

    foreach ([strip_tags($page), (new Parser)->parseContent($pdf->getContent())->getText()] as $content) {
        $text = preg_replace('/\s+/', ' ', $content);
        expect($text)->toContain('19.99 less 12.34 disc')
            ->toContain('9.99 less 3.00 disc')
            ->not->toContain('less 0.00 disc');
    }
});

it('prints a tax-inclusive invoice with gross prices and amounts, in each layout', function (InvoiceLayout $layout) {
    $style = FormStyle::create(['name' => $layout->label(), 'layout' => $layout, 'is_default' => true, 'is_active' => true]);

    $invoice = shopDocument('invoice', [
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 999, 'line_discount_cents' => 250, 'tax_code_id' => $this->vat->id],
        ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 11200, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id],
    ], ['prices_include_tax' => true, 'form_style_id' => $style->id]);

    $html = app(InvoicePdfRenderer::class)->html($this->company, $invoice);
    $text = preg_replace('/\s+/', ' ', strip_tags($html));

    preg_match('/<table class="lines">(.*?)<\/table>/s', $html, $rows);
    $rows = preg_replace('/\s+/', ' ', strip_tags($rows[1]));

    // Tea: 3 × 9.99 less 2.50 is 27.47, which is what its row shows (not the
    // 22.89 before tax); the subtotal below the rows is before tax.
    expect($rows)->toContain('9.99')->toContain('27.47')->toContain('112.00')->not->toContain('22.89')
        ->and($text)->toContain('Prices include tax.')
        ->toContain('122.89')
        ->toContain('139.47');

    // The same invoice with tax on top prints its pre-tax amounts and no note.
    $net = shopDocument('invoice', [
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 999, 'line_discount_cents' => 250, 'tax_code_id' => $this->vat->id],
    ], ['form_style_id' => $style->id]);

    expect(preg_replace('/\s+/', ' ', strip_tags(app(InvoicePdfRenderer::class)->html($this->company, $net))))
        ->not->toContain('Prices include tax.')
        ->toContain('27.47')
        ->toContain('32.96');
})->with([InvoiceLayout::Classic, InvoiceLayout::Airy]);

it('prints a tax-inclusive credit memo and sales receipt with gross amounts and the note', function () {
    $lines = [['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 999, 'tax_code_id' => $this->vat->id]];

    $memo = shopDocument('credit memo', $lines, ['prices_include_tax' => true])->load('lines.taxCode', 'lines.item', 'contact', 'salesRep');
    $memoText = preg_replace('/\s+/', ' ', strip_tags(view('pdf.credit-memos.credit-memo', [
        'company' => $this->company, 'creditMemo' => $memo, 'settings' => $this->company->invoiceSettingsOrNew(), 'taxSummary' => LineTaxBreakdown::forLines($memo->lines),
    ])->render()));

    // The row shows 29.97; the subtotal under it the 24.98 before tax.
    expect($memoText)->toContain('Prices include tax.')->toContain('9.99 29.97')->toContain('Subtotal 24.98')->toContain('$29.97');

    $receipt = shopDocument('sales receipt', $lines, ['prices_include_tax' => true])->load('contact', 'paymentMethod', 'depositToAccount', 'lines.taxCode');
    $receiptText = preg_replace('/\s+/', ' ', strip_tags(view('pdf.sales-receipts.receipt', [
        'company' => $this->company, 'receipt' => $receipt, 'settings' => $this->company->invoiceSettingsOrNew(),
    ])->render()));

    expect($receiptText)->toContain('Prices include tax.')->toContain('29.97')->toContain('Subtotal 24.98')->toContain('Tax 4.99');

    // Over HTTP, as the print buttons fetch them.
    $this->get(route('credit-memos.print', ['company' => $this->company->slug, 'credit_memo' => $memo->id]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get(route('sales-receipts.print', ['company' => $this->company->slug, 'receipt' => $receipt->id]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('tells the customer on the portal that prices include tax', function () {
    $invoice = shopDocument('invoice', [
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 999, 'tax_code_id' => $this->vat->id],
    ], ['prices_include_tax' => true]);
    $ordinary = shopDocument('invoice', [['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 999, 'tax_code_id' => $this->vat->id]]);

    // Both are posted by the owner first: the customer guard's id is a contact's,
    // which posted_by_user_id can't hold (MySQL refuses it, SQLite doesn't).
    $this->actingAs($this->customer, 'customer');

    Livewire::test('pages::portal.invoice', ['company' => $this->company, 'invoice' => $invoice])
        ->assertSee('Prices include tax.')
        ->assertSee('29.97')
        ->assertSee('24.98');

    Livewire::test('pages::portal.invoice', ['company' => $this->company, 'invoice' => $ordinary])
        ->assertDontSee('Prices include tax.');
});
