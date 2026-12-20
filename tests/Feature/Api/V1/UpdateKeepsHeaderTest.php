<?php

use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\ItemType;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\PaymentMethod;
use App\Models\PaymentTerm;
use App\Models\SalesOrder;
use App\Models\SalesReceipt;
use App\Models\TaxCode;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;

/*
 * An update says what it changes about a document's header. What it leaves out,
 * because the client has no use for it or because the API has no such field,
 * stays as somebody saved it; null clears a field.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Shop', $this->owner->id);
    $this->key = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->contact = Contact::create(['display_name' => 'Acme', 'is_customer' => true, 'is_vendor' => true]);
    $this->rep = Contact::create(['display_name' => 'Annika Anderson', 'is_employee' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->net30 = PaymentTerm::query()->where('days', 30)->firstOrFail();
    $this->method = PaymentMethod::query()->firstOrFail();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * Each document: its model, the fields its update requires, the optional header
 * fields the API has, and those only the web app has.
 *
 * @return array{0: class-string<Model>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>}
 */
function discountTaxHeader(string $resource): array
{
    $shipping = ['ship_date' => '2026-05-25', 'ship_via' => 'Courier', 'fob' => 'Winnipeg', 'tracking_no' => '1Z 42'];
    $purchaseOrder = ['customer_po' => 'PO 1701', 'contract_contact' => 'J. Reid'];
    $line = ['description' => 'Teapot', 'quantity' => '2', 'unit_price_cents' => 5000, 'account_id' => test()->income->id];
    $customer = test()->contact->id;

    return match ($resource) {
        'invoices' => [
            Invoice::class,
            ['contact_id' => $customer, 'invoice_date' => '2026-05-20', 'lines' => [$line]],
            ['sales_rep_id' => test()->rep->id, 'terms_id' => test()->net30->id, 'memo' => 'Our memo', ...$purchaseOrder],
            ['customer_message' => 'Thank you!', ...$shipping],
        ],
        'credit-memos' => [
            CreditMemo::class,
            ['contact_id' => $customer, 'credit_memo_date' => '2026-05-20', 'lines' => [$line]],
            ['sales_rep_id' => test()->rep->id, 'memo' => 'Our memo'],
            ['customer_message' => 'Sorry!'],
        ],
        'sales-orders' => [
            SalesOrder::class,
            ['contact_id' => $customer, 'order_date' => '2026-05-20', 'lines' => [$line]],
            ['expected_date' => '2026-06-01', 'terms_id' => test()->net30->id, 'memo' => 'Our memo', 'customer_message' => 'Thank you!'],
            ['sales_rep_id' => test()->rep->id, ...$purchaseOrder, ...$shipping],
        ],
        'bills' => [
            Bill::class,
            ['contact_id' => $customer, 'bill_date' => '2026-05-20', 'lines' => [[...$line, 'account_id' => test()->expense->id]]],
            ['vendor_reference' => 'V-88', 'terms_id' => test()->net30->id, 'memo' => 'Our memo'],
            [],
        ],
        'sales-receipts' => [
            SalesReceipt::class,
            ['receipt_date' => '2026-05-20', 'deposit_to_account_id' => test()->bank->id, 'lines' => [$line]],
            ['contact_id' => $customer, 'payment_method_id' => test()->method->id, 'reference' => 'ch_1', 'memo' => 'Our memo'],
            [],
        ],
    };
}

/** @return array<string, mixed> a document's saved values of these fields, dates as Y-m-d */
function discountTaxSaved(string $model, int $id, array $fields): array
{
    return collect($model::query()->findOrFail($id)->only(array_keys($fields)))
        ->map(fn (mixed $value): mixed => $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value)
        ->all();
}

dataset('documents with a header', [
    'a draft invoice' => ['invoices', false],
    'a posted invoice' => ['invoices', true],
    'a draft credit memo' => ['credit-memos', false],
    'a posted credit memo' => ['credit-memos', true],
    'a sales order' => ['sales-orders', null],
    'a draft bill' => ['bills', false],
    'a posted bill' => ['bills', true],
    'a draft sales receipt' => ['sales-receipts', false],
    'a posted sales receipt' => ['sales-receipts', true],
]);

it('keeps the header fields an update leaves out, whether or not the API has them', function (string $resource, ?bool $posted) {
    [$model, $required, $known, $webOnly] = discountTaxHeader($resource);

    $id = $this->postJson("/api/v1/{$resource}", [...$required, ...$known, ...($posted === null ? [] : ['post' => $posted])], $this->key)
        ->assertCreated()->json('data.id');
    // What somebody then typed in the web app.
    $model::query()->findOrFail($id)->update($webOnly);

    $required['lines'][0]['quantity'] = '3';
    $this->patchJson("/api/v1/{$resource}/{$id}", $required, $this->key)->assertOk()->assertJsonPath('data.total_cents', 15000);

    expect(discountTaxSaved($model, $id, $known + $webOnly))->toBe($known + $webOnly);
})->with('documents with a header');

it('clears a header field sent as null, and nothing else', function (string $resource, ?bool $posted) {
    [$model, $required, $known, $webOnly] = discountTaxHeader($resource);

    $id = $this->postJson("/api/v1/{$resource}", [...$required, ...$known, ...($posted === null ? [] : ['post' => $posted])], $this->key)
        ->assertCreated()->json('data.id');
    $model::query()->findOrFail($id)->update($webOnly);

    $cleared = array_map(fn (): mixed => null, $known);
    $this->putJson("/api/v1/{$resource}/{$id}", [...$required, ...$cleared], $this->key)->assertOk();

    expect(discountTaxSaved($model, $id, $known + $webOnly))->toBe($cleared + $webOnly);
})->with('documents with a header');

it('changes nothing when a document is read and sent back whole', function (string $resource, ?bool $posted) {
    [$model, $required, $known, $webOnly] = discountTaxHeader($resource);

    $id = $this->postJson("/api/v1/{$resource}", [...$required, ...$known, ...($posted === null ? [] : ['post' => $posted])], $this->key)
        ->assertCreated()->json('data.id');
    $model::query()->findOrFail($id)->update($webOnly);

    $columns = fn (): array => collect($model::query()->findOrFail($id)->getAttributes())->except(['row_version', 'updated_at'])->all();
    $before = $columns();
    $read = $this->getJson("/api/v1/{$resource}/{$id}", $this->key)->assertOk()->json('data');
    $this->putJson("/api/v1/{$resource}/{$id}", $read, $this->key)->assertOk();

    expect($columns())->toBe($before);
})->with('documents with a header');

// ---- due dates -----------------------------------------------------------------

it('keeps a due date an update leaves out until the date or the terms it follows change', function (string $resource, string $date) {
    [, $required, $known] = discountTaxHeader($resource);
    $net15 = PaymentTerm::query()->where('days', 15)->firstOr(fn () => PaymentTerm::create(['name' => 'Net 15', 'days' => 15]));

    // Agreed with the customer or vendor: not what net 30 comes to.
    $id = $this->postJson("/api/v1/{$resource}", [...$required, 'terms_id' => $known['terms_id'], 'due_date' => '2026-07-31'], $this->key)
        ->assertCreated()->json('data.id');
    $update = fn (array $fields) => $this->patchJson("/api/v1/{$resource}/{$id}", [...$required, ...$fields], $this->key)->assertOk();

    $update([])->assertJsonPath('data.due_date', '2026-07-31');
    $update(['terms_id' => $known['terms_id']])->assertJsonPath('data.due_date', '2026-07-31');
    // Net 30 from the new date, then net 15 from the old one.
    $update([$date => '2026-08-10'])->assertJsonPath('data.due_date', '2026-09-09');
    $update(['terms_id' => $net15->id])->assertJsonPath('data.due_date', '2026-06-04');
    $update(['due_date' => '2026-07-31'])->assertJsonPath('data.due_date', '2026-07-31')->assertJsonPath('data.terms_id', $net15->id);
    // Null asks for it to be worked out again.
    $update(['due_date' => null])->assertJsonPath('data.due_date', '2026-06-04');
})->with([
    'invoice' => ['invoices', 'invoice_date'],
    'bill' => ['bills', 'bill_date'],
]);

// ---- the invoice's own discount ---------------------------------------------------

it('keeps an invoice\'s own discount when an update leaves it out, and takes it off on null or zero', function (array $clear) {
    [, $required] = discountTaxHeader('invoices');
    $required['lines'][0]['tax_code_id'] = $this->gst->id;

    $id = $this->postJson('/api/v1/invoices', [...$required, 'document_discount_pct' => '10'], $this->key)
        ->assertCreated()->assertJsonPath('data.total_cents', 9450)->json('data.id');

    // Ten percent of what the lines come to now: 150.00 less 15.00, and 5% GST on 135.00.
    $required['lines'][0]['quantity'] = '3';
    $this->patchJson("/api/v1/invoices/{$id}", $required, $this->key)->assertOk()
        ->assertJsonPath('data.document_discount_pct', '10.0000')
        ->assertJsonPath('data.document_discount_cents', 1500)
        ->assertJsonPath('data.tax_cents', 675)
        ->assertJsonPath('data.total_cents', 14175);

    $this->patchJson("/api/v1/invoices/{$id}", [...$required, ...$clear], $this->key)->assertOk()
        ->assertJsonPath('data.document_discount_pct', null)
        ->assertJsonPath('data.document_discount_cents', 0)
        ->assertJsonPath('data.total_cents', 15750);
})->with([
    'null' => [['document_discount_pct' => null]],
    'null and the amount as read' => [['document_discount_pct' => null, 'document_discount_cents' => 0]],
    'an amount of zero' => [['document_discount_cents' => 0]],
]);

it('refuses lines whose kept discount would come to more than an invoice can hold', function () {
    [, $required] = discountTaxHeader('invoices');
    $id = $this->postJson('/api/v1/invoices', [...$required, 'document_discount_pct' => '50'], $this->key)->assertCreated()->json('data.id');

    $required['lines'][0] = [...$required['lines'][0], 'quantity' => '1', 'unit_price_cents' => 9_000_000_000];
    $errors = $this->patchJson("/api/v1/invoices/{$id}", $required, $this->key)->assertStatus(422)->json('errors');

    expect($errors)->toHaveKey('document_discount_pct');
    $this->patchJson("/api/v1/invoices/{$id}", [...$required, 'document_discount_pct' => null], $this->key)->assertOk();
});

it('keeps an invoice discount held as an amount', function (bool $inclusive) {
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->contact->id,
        'invoice_date' => '2026-05-20',
        'prices_include_tax' => $inclusive,
        'document_discount_cents' => 1000,
        'lines' => [['account_id' => $this->income->id, 'description' => 'Teapot', 'quantity' => '2', 'unit_price_cents' => 5000, 'tax_code_id' => $this->gst->id]],
    ]);
    $before = $invoice->fresh()->only(['document_discount_cents', 'tax_cents', 'total_cents']);

    [, $required] = discountTaxHeader('invoices');
    $required['lines'][0]['tax_code_id'] = $this->gst->id;
    $this->patchJson("/api/v1/invoices/{$invoice->id}", $required, $this->key)->assertOk();

    expect($invoice->fresh()->only(['document_discount_cents', 'tax_cents', 'total_cents']))->toBe($before);
})->with(['tax on top' => [false], 'prices include tax' => [true]]);

// ---- elsewhere -----------------------------------------------------------------

it('keeps an item\'s category, which the API does not have', function () {
    $category = ItemCategory::create(['name' => 'Kitchen']);
    $item = Item::create([
        'name' => 'Teapot', 'type' => ItemType::Service, 'income_account_id' => $this->income->id,
        'default_price_cents' => 5000, 'item_category_id' => $category->id,
    ]);

    $this->patchJson("/api/v1/items/{$item->id}", ['name' => 'Teapot', 'income_account_id' => $this->income->id, 'default_price_cents' => 5500], $this->key)
        ->assertOk()->assertJsonPath('data.default_price_cents', 5500);

    expect($item->fresh()->item_category_id)->toBe($category->id);
});

it('still clears a field the web form is saved without', function () {
    [, $required, $known, $webOnly] = discountTaxHeader('invoices');
    $id = $this->postJson('/api/v1/invoices', [...$required, ...$known, 'post' => false], $this->key)->assertCreated()->json('data.id');
    $invoice = Invoice::query()->findOrFail($id);
    $invoice->update($webOnly);

    app()->instance('current_company', $this->company);
    $form = Livewire::actingAs($this->owner)->test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice]);
    foreach (['memo', 'customer_po', 'contract_contact', 'customer_message', 'ship_date', 'ship_via', 'fob', 'tracking_no'] as $field) {
        $form->set($field, '');
    }
    $form->set('sales_rep_id', null)->set('terms_id', null)->call('saveDraft')->assertHasNoErrors();

    expect(array_filter(discountTaxSaved(Invoice::class, $id, $known + $webOnly)))->toBe([]);
});
