<?php

use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\ItemType;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\TaxCode;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Support\Sales\InvoiceCreditLines;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
    'prices that include tax, and a larger line without any' => [fn () => [
        ['unit_price_cents' => 100000, 'tax_code_id' => test()->gst->id, 'secondary_tax_code_id' => test()->pst->id],
        ['unit_price_cents' => -90000],
    ], ['prices_include_tax' => true]],
    'the same, where all of the discount is tax' => [fn () => [
        ['unit_price_cents' => 105000, 'tax_code_id' => test()->gst->id],
        ['unit_price_cents' => -100000],
    ], ['prices_include_tax' => true]],
    'a line markup' => [fn () => [['unit_price_cents' => 100000, 'line_markup_pct' => '20', 'tax_code_id' => test()->gst->id]], []],
    'a line markup and no discount on the invoice' => [fn () => [
        ['unit_price_cents' => 3333, 'quantity' => '1.5', 'line_markup_pct' => '17.5', 'tax_code_id' => test()->gst->id, 'secondary_tax_code_id' => test()->pst->id],
        ['unit_price_cents' => 5000],
    ], ['document_discount_pct' => null]],
    'a line markup and a line discount, in prices that include tax' => [fn () => [
        ['unit_price_cents' => 3333, 'quantity' => '2.5', 'line_markup_pct' => '20', 'line_discount_pct' => '7', 'tax_code_id' => test()->gst->id],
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

/** An invoice as versions before 1.6.0 saved and posted it: taxed before its discount. */
function discountTaxSourceSavedBefore(array $lines, string $pct, bool $inclusive): Invoice
{
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => test()->customer->id,
        'invoice_date' => '2026-03-10',
        'due_date' => '2026-04-09',
        'prices_include_tax' => $inclusive,
        'lines' => array_map(fn (array $line): array => ['account_id' => test()->income->id, 'quantity' => '1', ...$line], $lines),
    ]);

    DB::table('invoices')->where('id', $invoice->id)->update([
        'document_discount_pct' => $pct,
        'document_discount_cents' => (int) round(($inclusive ? $invoice->total_cents : $invoice->subtotal_cents) * (float) $pct / 100),
        'document_discount_reduces_tax' => false,
    ]);
    $invoice->refresh()->recalculateTotals();
    app(InvoicePoster::class)->post($invoice->fresh());

    return $invoice->fresh(['lines']);
}

it('credits the tax of an invoice whose discount left nothing, or less than the tax, to charge it on', function (Closure $source, int $tax, int $total) {
    $invoice = $source();
    expect([$invoice->tax_cents, $invoice->total_cents])->toBe([$tax, $total]);

    $form = discountTaxCreditForm($invoice);
    expect($form->get('totals'))->toMatchArray(['tax' => $tax, 'total' => $total]);
    $form->call('saveDraft')->assertHasNoErrors();

    // Opened and saved again, and read and sent back over the API, it keeps that tax.
    $memo = CreditMemo::query()->sole();
    Livewire::test('pages::credit-memos.form', ['company' => $this->company, 'credit_memo' => $memo])
        ->set('memo', 'Checked')->call('saveDraft')->assertHasNoErrors();
    expect([$memo->refresh()->tax_cents, $memo->total_cents])->toBe([$tax, $total]);

    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Credits', auth()->id());
    // The form above is still open, so it holds the edit lock.
    DB::table('edit_locks')->delete();
    app()->forgetInstance('current_company');
    $read = $this->getJson("/api/v1/credit-memos/{$memo->id}", ['Authorization' => "Bearer {$plain}"])->assertOk()->json('data');
    $this->patchJson("/api/v1/credit-memos/{$memo->id}", $read, ['Authorization' => "Bearer {$plain}"])->assertOk()
        ->assertJsonPath('data.tax_cents', $tax)
        ->assertJsonPath('data.total_cents', $total);
    app()->instance('current_company', $this->company);

    app(CreditMemoPoster::class)->post($memo->fresh(['lines']));
    $entry = $memo->fresh()->journalEntry;
    $left = fn (int $accountId): int => (int) DB::table('journal_lines')->where('account_id', $accountId)->sum(DB::raw('debit_cents - credit_cents'));

    expect($entry->isBalanced())->toBeTrue()
        ->and($left($this->gst->agency->payable_account_id))->toBe(0)
        ->and($left(Account::query()->where('subtype', AccountSubtype::AccountsReceivable->value)->firstOrFail()->id))->toBe(0);
})->with([
    'saved before 1.6.0, all of it off' => [fn () => discountTaxSourceSavedBefore([['unit_price_cents' => 100000, 'tax_code_id' => test()->gst->id]], '100', false), 5000, 5000],
    'with a coupon line' => [fn () => discountTaxSourceSavedBefore([
        ['unit_price_cents' => 100000, 'tax_code_id' => test()->gst->id],
        ['unit_price_cents' => -20000, 'tax_code_id' => test()->gst->id],
    ], '100', false), 4000, 4000],
    'in prices that include tax, nearly all of it off' => [fn () => discountTaxSourceSavedBefore([['unit_price_cents' => 105000, 'tax_code_id' => test()->gst->id]], '99', true), 5000, 1050],
    'tax stated as charged, all of it off' => [fn () => discountTaxSourceInvoice([['unit_price_cents' => 100000, 'tax_code_id' => test()->gst->id, 'tax_override_cents' => 5000]], ['document_discount_pct' => '100']), 5000, 5000],
    'tax stated as charged in prices that include it' => [fn () => discountTaxSourceInvoice([
        ['unit_price_cents' => 105000, 'tax_code_id' => test()->gst->id, 'tax_override_cents' => 5000],
        ['unit_price_cents' => 1000],
    ], ['document_discount_pct' => '99.5', 'prices_include_tax' => true]), 5000, 530],
]);

it('still refuses tax on a line of nothing that no invoice charged', function () {
    $invoice = discountTaxSourceSavedBefore([['unit_price_cents' => 100000, 'tax_code_id' => $this->gst->id]], '100', false);
    $line = ['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 0, 'tax_code_id' => $this->gst->id];
    $save = fn (array $line, ?Invoice $from): CreditMemo => app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->customer->id,
        'credit_memo_date' => '2026-03-20',
        'lines' => [$line],
    ], null, $from);

    expect($save([...$line, 'tax_override_cents' => 5000], $invoice)->total_cents)->toBe(5000)
        ->and(fn () => $save([...$line, 'tax_override_cents' => 5001], $invoice))->toThrow(ValidationException::class, 'This line comes to zero')
        ->and(fn () => $save([...$line, 'tax_override_cents' => 5000], null))->toThrow(ValidationException::class, 'This line comes to zero');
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
