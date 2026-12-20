<?php

use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\ItemType;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\TaxCode;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Support\Sales\InvoiceCreditLines;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * A credit memo started from an invoice gives back what the invoice charged. An
 * invoice can have a discount on the whole document and a credit memo can't, so
 * each line comes with its share of that discount already off it.
 */

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::Canada, 'BC')->create();
    actAsCompanyOwner($this->company);
    app()->instance('current_company', $this->company);

    $this->customer = Contact::create(['display_name' => 'Returning Customer', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->pst = TaxCode::query()->where('code', 'PST-BC')->firstOrFail();
});

afterEach(fn () => app()->forgetInstance('current_company'));

function discountTaxSourceInvoice(array $lines, array $data = []): Invoice
{
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => test()->customer->id,
        'invoice_date' => '2026-03-10',
        'due_date' => '2026-04-09',
        'document_discount_pct' => '10',
        'lines' => array_map(fn (array $line): array => [...(isset($line['item_id']) ? [] : ['account_id' => test()->income->id, 'quantity' => '1']), ...$line], $lines),
        ...$data,
    ]);
    app(InvoicePoster::class)->post($invoice);

    return $invoice->fresh(['lines']);
}

function discountTaxCreditForm(Invoice $invoice)
{
    return Livewire::withQueryParams(['invoice' => $invoice->id])->test('pages::credit-memos.form', ['company' => test()->company]);
}

it('credits a discounted invoice for exactly what it charged', function (array $lines, array $data) {
    $invoice = discountTaxSourceInvoice($lines, $data);
    $form = discountTaxCreditForm($invoice);

    expect($form->get('totals'))->toMatchArray(['tax' => $invoice->tax_cents, 'total' => $invoice->total_cents]);

    $form->call('saveDraft')->assertHasNoErrors();
    $memo = CreditMemo::query()->with('lines')->sole();

    expect([$memo->tax_cents, $memo->total_cents])->toBe([$invoice->tax_cents, $invoice->total_cents])
        ->and($memo->subtotal_cents)->toBe($invoice->subtotal_cents - $invoice->document_discount_cents);

    // Both of the customer's balances, and the tax agency's, are back to nothing.
    app(CreditMemoPoster::class)->post($memo);
    expect((int) DB::table('journal_lines')->where('account_id', $this->gst->agency->payable_account_id)->sum(DB::raw('debit_cents - credit_cents')))->toBe(0);
})->with([
    'one line' => [fn () => [['unit_price_cents' => 100000, 'tax_code_id' => test()->gst->id]], []],
    'two taxes, a line discount, an exempt line and a coupon line' => [fn () => [
        ['unit_price_cents' => 10001, 'quantity' => '3', 'line_discount_pct' => '5', 'tax_code_id' => test()->gst->id, 'secondary_tax_code_id' => test()->pst->id],
        ['unit_price_cents' => 4999],
        ['unit_price_cents' => -1500, 'tax_code_id' => test()->gst->id],
    ], ['document_discount_pct' => '12.5']],
    'prices that include tax' => [fn () => [
        ['unit_price_cents' => 11201, 'tax_code_id' => test()->gst->id, 'secondary_tax_code_id' => test()->pst->id],
        ['unit_price_cents' => 2500, 'quantity' => '1.5', 'tax_code_id' => test()->gst->id],
    ], ['prices_include_tax' => true]],
    'tax stated as charged' => [fn () => [['unit_price_cents' => 10000, 'tax_code_id' => test()->gst->id, 'tax_override_cents' => 499]], []],
    'a subtotal and a percentage discount line' => [fn () => [
        ['unit_price_cents' => 9999, 'tax_code_id' => test()->gst->id],
        ['unit_price_cents' => 3333, 'tax_code_id' => test()->gst->id],
        ['item_id' => Item::factory()->create(['name' => 'Subtotal', 'type' => ItemType::Subtotal, 'income_account_id' => null])->id],
        ['item_id' => Item::factory()->create(['name' => 'Loyalty', 'type' => ItemType::Discount, 'income_account_id' => test()->income->id, 'default_rate_pct' => '15', 'default_price_cents' => 0])->id, 'tax_code_id' => test()->gst->id],
    ], []],
]);

it('gives back the tax an invoice saved before 1.6.0 charged before its discount', function () {
    $invoice = discountTaxSourceInvoice([['unit_price_cents' => 100000, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id]]);
    $invoice->lines[0]->forceFill(['line_tax_cents' => 5000, 'secondary_tax_cents' => 7000, 'line_total_cents' => 112000])->save();
    DB::table('invoices')->where('id', $invoice->id)->update(['document_discount_reduces_tax' => false]);
    $invoice->refresh()->recalculateTotals();

    $form = discountTaxCreditForm($invoice->fresh());
    expect($form->get('totals'))->toMatchArray(['subtotal' => 90000, 'tax' => 12000, 'total' => 102000]);

    $form->call('saveDraft')->assertHasNoErrors();
    expect(CreditMemo::query()->sole()->total_cents)->toBe($invoice->fresh()->total_cents)->toBe(102000);
});

it('credits part of a line for that part of its discount', function () {
    $invoice = discountTaxSourceInvoice([['unit_price_cents' => 1000, 'quantity' => '4', 'tax_code_id' => $this->gst->id]]);

    // One of four at 10.00, 10% off: 9.00 and its tax.
    $form = discountTaxCreditForm($invoice)->set('lines.0.quantity', '1');

    expect($form->get('totals'))->toMatchArray(['subtotal' => 900, 'tax' => 45, 'total' => 945]);
});

it('copies the lines of an invoice with no discount as they are', function () {
    $invoice = discountTaxSourceInvoice([['unit_price_cents' => 10000, 'tax_code_id' => $this->gst->id]], ['document_discount_pct' => null]);

    expect(InvoiceCreditLines::of($invoice)->first())->toBe($invoice->lines[0]);
});
