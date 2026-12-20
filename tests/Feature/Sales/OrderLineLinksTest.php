<?php

use App\Actions\Purchasing\FulfillPurchaseOrder;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SavePurchaseOrder;
use App\Actions\Sales\FulfillSalesOrder;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesOrder;
use App\Enums\AccountSubtype;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SalesOrderStatus;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use Livewire\Livewire;

/*
 * An order counts what has been invoiced (or billed) from the lines that link to
 * its own. Saving the invoice or bill rewrites its lines, and must keep the links.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    actAsCompanyOwner($this->company);

    $account = fn (AccountSubtype $subtype): int => (int) Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail()->id;
    $this->income = $account(AccountSubtype::Income);
    $this->expense = $account(AccountSubtype::Expense);
    $this->customer = (int) Contact::create(['display_name' => 'Order Customer', 'is_customer' => true])->id;
    $this->vendor = (int) Contact::create(['display_name' => 'Order Vendor', 'is_vendor' => true])->id;
    $this->widget = (int) Item::factory()->create(['company_id' => $this->company->id, 'name' => 'Widget', 'income_account_id' => $this->income, 'expense_account_id' => $this->expense])->id;
    $this->gadget = (int) Item::factory()->create(['company_id' => $this->company->id, 'name' => 'Gadget', 'income_account_id' => $this->income, 'expense_account_id' => $this->expense])->id;

    // Three order lines: two of one item, and one with no item.
    $lines = fn (int $account): array => [
        ['item_id' => $this->widget, 'account_id' => $account, 'description' => 'Widget, red', 'quantity' => '10', 'unit_price_cents' => 1000],
        ['item_id' => $this->widget, 'account_id' => $account, 'description' => 'Widget, blue', 'quantity' => '5', 'unit_price_cents' => 1000],
        ['item_id' => null, 'account_id' => $account, 'description' => 'Engraving', 'quantity' => '2', 'unit_price_cents' => 500],
    ];

    $this->salesOrder = app(SaveSalesOrder::class)->handle(['contact_id' => $this->customer, 'order_date' => '2026-05-20', 'lines' => $lines($this->income)]);
    $this->purchaseOrder = app(SavePurchaseOrder::class)->handle(['contact_id' => $this->vendor, 'po_date' => '2026-05-20', 'lines' => $lines($this->expense)]);

    $this->invoiced = fn (): Invoice => app(FulfillSalesOrder::class)->handle($this->salesOrder, $this->salesOrder->lines->pluck('quantity', 'id')->all());
    $this->billed = fn (): Bill => app(FulfillPurchaseOrder::class)->handle($this->purchaseOrder, $this->purchaseOrder->lines->pluck('quantity', 'id')->all());

    $this->links = fn (Invoice|Bill $document): array => $document->fresh('lines')->lines->pluck($document instanceof Invoice ? 'sales_order_line_id' : 'purchase_order_line_id')->all();
    $this->salesStatus = fn (): SalesOrderStatus => SalesOrder::query()->findOrFail($this->salesOrder->id)->effectiveStatus();
    $this->purchaseStatus = fn (): PurchaseOrderStatus => PurchaseOrder::query()->findOrFail($this->purchaseOrder->id)->effectiveStatus();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('keeps an order closed when its draft invoice is saved, posted and edited from the invoice form', function () {
    $links = $this->salesOrder->lines->pluck('id')->all();
    $invoice = ($this->invoiced)();
    expect(($this->links)($invoice))->toBe($links);

    foreach (['saveDraft', 'postInvoice', 'postInvoice'] as $method) {
        Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice->fresh()])
            ->set('lines.2.description', "Engraving, {$method}")
            ->call($method)
            ->assertHasNoErrors();

        expect(($this->links)($invoice))->toBe($links)
            ->and(($this->salesStatus)())->toBe(SalesOrderStatus::Closed);
    }

    expect($invoice->fresh()->journal_entry_id)->not->toBeNull();
});

it('keeps a purchase order closed when its draft bill is saved, posted and edited from the bill form', function () {
    $links = $this->purchaseOrder->lines->pluck('id')->all();
    $bill = ($this->billed)();
    expect(($this->links)($bill))->toBe($links);

    foreach (['saveDraft', 'postBill', 'postBill'] as $method) {
        Livewire::test('pages::bills.form', ['company' => $this->company, 'bill' => $bill->fresh()])
            ->set('lines.2.description', "Engraving, {$method}")
            ->call($method)
            ->assertHasNoErrors();

        expect(($this->links)($bill))->toBe($links)
            ->and(($this->purchaseStatus)())->toBe(PurchaseOrderStatus::Closed);
    }

    expect($bill->fresh()->journal_entry_id)->not->toBeNull();
});

it('puts back on order what is taken off the invoice, or sold as another item', function () {
    [$red, $blue, $engraving] = $this->salesOrder->lines->pluck('id')->all();
    $invoice = ($this->invoiced)();

    Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice])
        ->call('removeLine', 0)
        ->set('lines.0.item_id', $this->gadget)
        ->call('addLine')
        ->set('lines.2.description', 'Extra')
        ->set('lines.2.account_id', $this->income)
        ->set('lines.2.unit_price', '3.00')
        ->call('saveDraft')
        ->assertHasNoErrors();

    expect(($this->links)($invoice))->toBe([null, $engraving, null])
        ->and(($this->salesStatus)())->toBe(SalesOrderStatus::Partial);
});

it('never links to a line of another order, whatever the browser sends', function () {
    $other = app(SaveSalesOrder::class)->handle(['contact_id' => $this->customer, 'order_date' => '2026-05-21', 'lines' => [['account_id' => $this->income, 'description' => 'Other', 'quantity' => '1', 'unit_price_cents' => 1000]]]);
    $invoice = ($this->invoiced)();
    $plain = app(SaveInvoice::class)->handle(['contact_id' => $this->customer, 'invoice_date' => '2026-05-20', 'lines' => [['account_id' => $this->income, 'quantity' => '1', 'unit_price_cents' => 1000]]]);

    Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice])
        ->set('lines.2.sales_order_line_id', $other->lines->first()->id)
        ->call('saveDraft');
    Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $plain])
        ->set('lines.0.sales_order_line_id', $other->lines->first()->id)
        ->call('saveDraft');

    expect(($this->links)($invoice)[2])->toBeNull()
        ->and(($this->links)($plain))->toBe([null]);
});

it('copies no link to a duplicate of a bill', function () {
    $bill = ($this->billed)();

    Livewire::withQueryParams(['from' => $bill->id])
        ->test('pages::bills.form', ['company' => $this->company])
        ->call('saveDraft')
        ->assertHasNoErrors();

    expect(($this->links)(Bill::query()->whereKeyNot($bill->id)->sole()))->toBe([null, null, null]);
});

it('keeps the links through a full update over the API', function (string $kind) {
    ['plaintext' => $key] = CompanyApiKey::mint($this->company, 'Test');
    $document = $kind === 'invoices' ? ($this->invoiced)() : ($this->billed)();
    [$red, $blue, $engraving] = ($this->links)($document);
    app()->forgetInstance('current_company');

    $auth = ['Authorization' => "Bearer {$key}"];
    $this->postJson("/api/v1/{$kind}/{$document->id}/post", [], $auth)->assertOk();
    $read = $this->getJson("/api/v1/{$kind}/{$document->id}", $auth)->assertOk()->json('data');
    $date = $kind === 'invoices' ? 'invoice_date' : 'bill_date';
    $put = fn (array $lines) => $this->putJson("/api/v1/{$kind}/{$document->id}", ['contact_id' => $read['contact_id'], $date => $read[$date], 'lines' => $lines], $auth)->assertOk();
    $line = fn (int $i, array $changes = []): array => $changes + collect($read['lines'][$i])->only(['item_id', 'account_id', 'description', 'quantity', 'unit_price_cents'])->all();
    $links = function () use ($document): array {
        app()->instance('current_company', $this->company);

        return ($this->links)($document);
    };

    // Sent back as read, then in another order with a line added and others reworded.
    $put([$line(0), $line(1), $line(2)]);
    expect($links())->toBe([$red, $blue, $engraving]);

    $put([$line(1), $line(0, ['description' => 'Widget, dark red']), $line(2, ['description' => 'Engraving, both sides']), $line(2, ['description' => 'Wrapping'])]);
    expect($links())->toBe([$blue, $red, $engraving, null]);

    // Two lines gone: theirs is on order again.
    $put([$line(0, ['item_id' => $this->gadget, 'description' => 'Gadget']), $line(1)]);
    expect($links())->toBe([null, $blue]);
})->with(['invoices', 'bills']);

it('leaves the link out of the actions that make a document of no order', function () {
    $bill = app(SaveBill::class)->handle(['contact_id' => $this->vendor, 'bill_date' => '2026-05-20', 'lines' => [['account_id' => $this->expense, 'quantity' => '1', 'unit_price_cents' => 1000, 'purchase_order_line_id' => $this->purchaseOrder->lines->first()->id]]]);

    expect(($this->links)($bill))->toBe([null]);
});
