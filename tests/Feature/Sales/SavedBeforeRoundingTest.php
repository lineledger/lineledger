<?php

use App\Actions\Purchasing\FulfillPurchaseOrder;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SavePurchaseOrder;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Actions\Sales\ConvertEstimateToInvoice;
use App\Actions\Sales\ConvertEstimateToSalesOrder;
use App\Actions\Sales\FulfillSalesOrder;
use App\Actions\Sales\RefundSalesReceipt;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveEstimate;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesOrder;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\TaxCode;
use App\Models\VendorCredit;
use App\Services\Posting\BillPoster;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\VendorCreditPoster;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;

/*
 * Before 1.6.0 quantity × price dropped a fraction of a cent: 2.5 × 33.33 was
 * 83.32, not 83.33. A document saved then may have been sent, paid or filed, so
 * opening it and saving it, or making another document from it, must not move it
 * by that cent. Only a line whose quantity or price is new is rounded.
 *
 * Every document here is one line of 2.5 × 33.33 with 5% GST: 83.32 + 4.17 as
 * saved then, 83.33 + 4.17 as saved now.
 */

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::Canada, 'BC')->create();
    $this->owner = actAsCompanyOwner($this->company);
    app()->instance('current_company', $this->company);

    $this->party = Contact::create(['display_name' => 'Old Friend', 'is_customer' => true, 'is_vendor' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
});

afterEach(fn () => app()->forgetInstance('current_company'));

/**
 * Save a document of each kind, as its form or the API does.
 *
 * @param  array<string, mixed>  $line
 */
function discountTaxRoundedDocument(string $kind, array $line = [], array $header = []): Model
{
    $t = test();
    [$action, $date, $account] = match ($kind) {
        'invoice' => [SaveInvoice::class, 'invoice_date', $t->income],
        'estimate' => [SaveEstimate::class, 'estimate_date', $t->income],
        'sales order' => [SaveSalesOrder::class, 'order_date', $t->income],
        'sales receipt' => [SaveSalesReceipt::class, 'receipt_date', $t->income],
        'credit memo' => [SaveCreditMemo::class, 'credit_memo_date', $t->income],
        'bill' => [SaveBill::class, 'bill_date', $t->expense],
        'vendor credit' => [SaveVendorCredit::class, 'vendor_credit_date', $t->expense],
        'purchase order' => [SavePurchaseOrder::class, 'po_date', $t->expense],
    };

    return app($action)->handle([
        'contact_id' => $t->party->id,
        $date => '2026-03-10',
        'deposit_to_account_id' => $t->undeposited->id,
        ...$header,
        'lines' => [['account_id' => $account->id, 'description' => 'Hours', 'quantity' => '2.5', 'unit_price_cents' => 3333, 'tax_code_id' => $t->gst->id, ...$line]],
    ]);
}

/** Put a document's line and totals back to what versions before 1.6.0 stored. */
function discountTaxSavedBefore(Model $document, bool $pricesIncludeTax = false): Model
{
    $document->lines()->sole()->forceFill($pricesIncludeTax
        ? ['line_subtotal_cents' => 7935, 'line_tax_cents' => 397, 'line_total_cents' => 8332]
        : ['line_subtotal_cents' => 8332, 'line_tax_cents' => 417, 'line_total_cents' => 8749])->save();
    $document->refresh()->recalculateTotals();

    return $document->fresh(['lines']);
}

/** @return array{0: int, 1: int, 2: int} subtotal, tax, total */
function discountTaxFigures(Model $document): array
{
    $document = $document->fresh();

    return [(int) $document->subtotal_cents, (int) $document->tax_cents, (int) $document->total_cents];
}

/** Open a saved document in its form. */
function discountTaxForm(string $kind, Model $document)
{
    [$page, $parameter] = match ($kind) {
        'invoice' => ['invoices', 'invoice'],
        'estimate' => ['estimates', 'estimate'],
        'sales order' => ['sales-orders', 'salesOrder'],
        'sales receipt' => ['sales-receipts', 'receipt'],
        'credit memo' => ['credit-memos', 'credit_memo'],
        'bill' => ['bills', 'bill'],
        'vendor credit' => ['vendor-credits', 'vendor_credit'],
        'purchase order' => ['purchase-orders', 'purchaseOrder'],
    };

    return Livewire::test("pages::{$page}.form", ['company' => test()->company, $parameter => $document]);
}

dataset('documents with lines', [
    'invoice' => ['invoice', 'saveDraft'],
    'estimate' => ['estimate', 'save'],
    'sales order' => ['sales order', 'save'],
    'sales receipt' => ['sales receipt', 'saveDraft'],
    'credit memo' => ['credit memo', 'saveDraft'],
    'bill' => ['bill', 'saveDraft'],
    'vendor credit' => ['vendor credit', 'saveDraft'],
    'purchase order' => ['purchase order', 'save'],
]);

it('rounds a new document\'s line, on the form as it is saved', function (string $kind, string $save) {
    $document = discountTaxRoundedDocument($kind);
    expect(discountTaxFigures($document))->toBe([8333, 417, 8750]);

    $form = discountTaxForm($kind, $document->fresh());
    expect($form->get('totals.total'))->toBe(8750);

    $form->call($save)->assertHasNoErrors();
    expect(discountTaxFigures($document))->toBe([8333, 417, 8750]);
})->with('documents with lines');

it('keeps an older document\'s total through its form, and rounds a line that changes', function (string $kind, string $save) {
    $document = discountTaxSavedBefore(discountTaxRoundedDocument($kind));
    expect(discountTaxFigures($document))->toBe([8332, 417, 8749]);

    $form = discountTaxForm($kind, $document)->set('memo', 'Thanks')->set('lines.0.description', 'Hours, March');
    expect($form->get('totals.total'))->toBe(8749);

    $form->call($save)->assertHasNoErrors();
    expect(discountTaxFigures($document))->toBe([8332, 417, 8749]);

    // A new price, even one that would have dropped a fraction, is rounded.
    $form = discountTaxForm($kind, $document->fresh())->set('lines.0.unit_price', '33.35');
    expect($form->get('totals.subtotal'))->toBe(8338);

    $form->call($save)->assertHasNoErrors();
    expect(discountTaxFigures($document)[0])->toBe(8338);
})->with('documents with lines');

it('keeps an older posted document\'s total and entry when it is saved again', function (string $kind, string $poster) {
    $document = discountTaxSavedBefore(discountTaxRoundedDocument($kind));
    app($poster)->post($document);

    $legs = fn (): array => $document->fresh()->journalEntry->lines()->orderBy('line_order')->orderBy('id')->get()->map(fn ($leg): array => [$leg->account_id, $leg->debit_cents, $leg->credit_cents])->all();
    $posted = $legs();

    discountTaxForm($kind, $document->fresh())->set('memo', 'Thanks')->call(match ($kind) {
        'invoice' => 'postInvoice',
        'sales receipt' => 'post',
        'credit memo' => 'postCreditMemo',
        'bill' => 'postBill',
        'vendor credit' => 'postVendorCredit',
    })->assertHasNoErrors();

    expect(discountTaxFigures($document))->toBe([8332, 417, 8749])
        ->and($legs())->toBe($posted);
})->with([
    'invoice' => ['invoice', InvoicePoster::class],
    'sales receipt' => ['sales receipt', SalesReceiptPoster::class],
    'credit memo' => ['credit memo', CreditMemoPoster::class],
    'bill' => ['bill', BillPoster::class],
    'vendor credit' => ['vendor credit', VendorCreditPoster::class],
]);

it('keeps it under a line discount, and where prices include tax', function () {
    $discounted = discountTaxRoundedDocument('invoice', ['line_discount_pct' => '10']);
    // 83.32 less 8.33, as it was saved before.
    $discounted->lines()->sole()->forceFill(['line_discount_cents' => 833, 'line_subtotal_cents' => 7499, 'line_tax_cents' => 375, 'line_total_cents' => 7874])->save();
    $discounted->refresh()->recalculateTotals();

    $inclusive = discountTaxSavedBefore(discountTaxRoundedDocument('invoice', header: ['prices_include_tax' => true]), pricesIncludeTax: true);

    foreach ([[$discounted, [7499, 375, 7874]], [$inclusive, [7935, 397, 8332]]] as [$invoice, $figures]) {
        $form = discountTaxForm('invoice', $invoice->fresh());
        expect($form->get('totals.total'))->toBe($figures[2]);
        $form->set('memo', 'Thanks')->call('saveDraft')->assertHasNoErrors();
        expect(discountTaxFigures($invoice))->toBe($figures);
    }
});

it('keeps an older invoice\'s total through a read and an update over the API', function () {
    $invoice = discountTaxSavedBefore(discountTaxRoundedDocument('invoice'));
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Rounding', $this->owner->id);
    $key = ['Authorization' => "Bearer {$plain}"];
    app()->forgetInstance('current_company');

    $read = $this->getJson("/api/v1/invoices/{$invoice->id}", $key)->assertOk()->json('data');

    $this->patchJson("/api/v1/invoices/{$invoice->id}", [
        ...collect($read)->only(['contact_id', 'invoice_date', 'due_date'])->all(),
        'lines' => array_map(fn (array $line): array => collect($line)->only(['description', 'quantity', 'unit_price_cents', 'account_id', 'tax_code_id'])->all(), $read['lines']),
    ], $key)->assertOk()->assertJsonPath('data.total_cents', 8749);
});

it('makes a document from an older one for the same amount', function () {
    $estimate = discountTaxSavedBefore(discountTaxRoundedDocument('estimate'));
    $ordered = discountTaxSavedBefore(discountTaxRoundedDocument('estimate'));
    $purchaseOrder = discountTaxSavedBefore(discountTaxRoundedDocument('purchase order'));

    $order = app(ConvertEstimateToSalesOrder::class)->handle($ordered);

    $made = [
        app(ConvertEstimateToInvoice::class)->handle($estimate),
        $order,
        app(FulfillSalesOrder::class)->handle($order->fresh(), [$order->lines()->sole()->id => '2.5']),
        app(FulfillPurchaseOrder::class)->handle($purchaseOrder, [$purchaseOrder->lines->sole()->id => '2.5']),
    ];

    foreach ($made as $document) {
        expect(discountTaxFigures($document))->toBe([8332, 417, 8749], $document::class);
    }
});

it('refunds an older sales receipt for exactly what was paid', function () {
    $receipt = discountTaxSavedBefore(discountTaxRoundedDocument('sales receipt'));
    app(SalesReceiptPoster::class)->post($receipt);

    $refund = app(RefundSalesReceipt::class)->handle($receipt->fresh(), ['refund_date' => '2026-03-20']);

    expect($refund['credit_memo']->total_cents)->toBe(8749)
        ->and(abs($refund['receipt']->amount_cents))->toBe(8749);
});

it('credits an older invoice or bill for exactly what it came to', function (string $kind, string $page, string $parameter, string $save, string $credit) {
    $document = discountTaxSavedBefore(discountTaxRoundedDocument($kind));

    $form = Livewire::withQueryParams([$parameter => $document->id])->test("pages::{$page}.form", ['company' => $this->company]);
    expect($form->get('totals.total'))->toBe(8749);

    $form->call($save)->assertHasNoErrors();
    expect(discountTaxFigures($credit::query()->sole()))->toBe([8332, 417, 8749]);
})->with([
    'invoice' => ['invoice', 'credit-memos', 'invoice', 'saveDraft', CreditMemo::class],
    'bill' => ['bill', 'vendor-credits', 'bill', 'saveDraft', VendorCredit::class],
]);

it('rounds a copy of an older bill, which is a new bill', function () {
    $bill = discountTaxSavedBefore(discountTaxRoundedDocument('bill'));

    $form = Livewire::withQueryParams(['from' => $bill->id])->test('pages::bills.form', ['company' => $this->company]);
    expect($form->get('totals.total'))->toBe(8750);

    $form->call('saveDraft')->assertHasNoErrors();
    expect(discountTaxFigures(Bill::query()->orderByDesc('id')->first()))->toBe([8333, 417, 8750]);
});
