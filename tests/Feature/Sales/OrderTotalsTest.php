<?php

use App\Actions\Purchasing\FulfillPurchaseOrder;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SavePurchaseOrder;
use App\Actions\Sales\ConvertEstimateToSalesOrder;
use App\Actions\Sales\FulfillSalesOrder;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveEstimate;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesOrder;
use App\Enums\AccountSubtype;
use App\Enums\ItemType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SalesOrderStatus;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Classification;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\BillPoster;
use App\Services\Posting\InvoicePoster;
use Livewire\Livewire;

/*
 * An invoice made from a sales order, or a bill made from a purchase order, says what
 * the order says: the discounts, both taxes and the rest of each line. Made in parts,
 * they come to the order's total to the cent.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    actAsCompanyOwner($this->company);

    $account = fn (AccountSubtype $subtype): int => (int) Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail()->id;
    $this->income = $account(AccountSubtype::Income);
    $this->expense = $account(AccountSubtype::Expense);
    $this->customer = Contact::create(['display_name' => 'Order Customer', 'is_customer' => true]);
    $this->vendor = Contact::create(['display_name' => 'Order Vendor', 'is_vendor' => true]);

    $agency = (int) TaxAgency::query()->firstOrFail()->id;
    $this->gst = TaxCode::create(['code' => 'T5', 'name' => 'Five', 'rate_basis_points' => 500, 'is_recoverable' => true, 'is_active' => true, 'agency_id' => $agency]);
    $this->qst = TaxCode::create(['code' => 'T9', 'name' => 'Nine', 'rate_basis_points' => 997.5, 'is_recoverable' => true, 'is_active' => true, 'agency_id' => $agency]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/** @param  list<array<string, mixed>>  $lines */
function discountTaxOrder(string $kind, array $lines, array $header = []): SalesOrder|PurchaseOrder
{
    $test = test();
    $sales = $kind === 'sales order';
    $lines = array_map(fn (array $line): array => $line + [
        'account_id' => $sales ? $test->income : $test->expense, 'description' => 'Line', 'quantity' => '1',
        'unit_price_cents' => 1000, 'tax_code_id' => $test->gst->id, 'secondary_tax_code_id' => $test->qst->id,
    ], $lines);

    return $sales
        ? app(SaveSalesOrder::class)->handle($header + ['contact_id' => $test->customer->id, 'order_date' => '2026-05-20', 'lines' => $lines])
        : app(SavePurchaseOrder::class)->handle($header + ['contact_id' => $test->vendor->id, 'po_date' => '2026-05-20', 'lines' => $lines]);
}

/** Invoice or bill part of an order, by line position; everything left without quantities. */
function discountTaxMake(SalesOrder|PurchaseOrder $order, ?array $quantities = null): Invoice|Bill
{
    $order = $order->fresh(['lines']);
    $map = $order->lines->values()->mapWithKeys(fn ($line, int $i): array => [$line->id => $quantities === null ? $line->qtyBackordered() : ($quantities[$i] ?? 0)])->all();

    return $order instanceof SalesOrder
        ? app(FulfillSalesOrder::class)->handle($order, $map)->fresh('lines')
        : app(FulfillPurchaseOrder::class)->handle($order, $map)->fresh('lines');
}

/** What the order says, and what its invoices or bills that count come to together. */
function discountTaxSums(SalesOrder|PurchaseOrder $order): array
{
    $columns = ['line_discount_cents', 'line_subtotal_cents', 'line_tax_cents', 'secondary_tax_cents', 'line_total_cents'];
    $order = $order->fresh(['lines']);
    $documents = ($order instanceof SalesOrder ? $order->invoices() : $order->bills())->with('lines')->get()->reject(fn ($document): bool => $document->status->value === 'void');
    $sum = fn ($lines): array => array_map(fn (string $column): int => (int) $lines->sum($column), $columns);

    return [
        [...$sum($order->lines), (int) $order->total_cents],
        [...$sum($documents->flatMap->lines), (int) $documents->sum('total_cents')],
    ];
}

/** Save a document's lines again, as a form or an API client sends them back, with some of them changed. */
function discountTaxSaveAgain(Invoice|Bill $document, array $changes = []): Invoice|Bill
{
    $document = $document->fresh('lines');
    $keep = ['item_id', 'sales_order_line_id', 'purchase_order_line_id', 'account_id', 'description', 'quantity', 'unit_price_cents', 'rate_pct', 'line_discount_pct', 'line_discount_cents', 'tax_code_id', 'secondary_tax_code_id', 'class_id', 'location_id'];
    $lines = $document->lines->values()->map(fn ($line, int $i): array => ($changes[$i] ?? []) + array_intersect_key($line->getAttributes(), array_flip($keep)))->all();
    $data = ['contact_id' => $document->contact_id, 'lines' => $lines];

    return $document instanceof Invoice
        ? app(SaveInvoice::class)->handle($data + ['invoice_date' => '2026-05-21'], $document)
        : app(SaveBill::class)->handle($data + ['bill_date' => '2026-05-21'], $document);
}

dataset('order kinds', ['sales order', 'purchase order']);

it('makes an invoice or bill that says what the order says', function (string $kind) {
    $class = Classification::create(['name' => 'North', 'is_active' => true]);
    $location = Location::create(['name' => 'Depot', 'is_active' => true]);
    $order = discountTaxOrder($kind, [
        ['quantity' => '3', 'unit_price_cents' => 1999, 'line_discount_pct' => '10', 'class_id' => $class->id, 'location_id' => $location->id, 'service_date' => '2026-05-18'],
        ['quantity' => '2', 'unit_price_cents' => 5000, 'line_discount_cents' => 1250],
    ]);

    $made = discountTaxMake($order);
    [$first, $second] = $made->lines->all();

    expect((int) $made->total_cents)->toBe((int) $order->total_cents)
        ->and((int) $made->subtotal_cents)->toBe(5397 + 8750)
        ->and((float) $first->line_discount_pct)->toBe(10.0)
        ->and($first->line_discount_cents)->toBe(600)
        ->and($first->tax_code_id)->toBe($this->gst->id)
        ->and($first->secondary_tax_code_id)->toBe($this->qst->id)
        ->and($first->class_id)->toBe($class->id)
        ->and($first->location_id)->toBe($location->id)
        ->and($second->line_discount_pct)->toBeNull()
        ->and($second->line_discount_cents)->toBe(1250);

    if ($kind === 'sales order') {
        expect($first->service_date->toDateString())->toBe('2026-05-18');
    }
})->with('order kinds');

it('carries the rep, the message and the shipping details of a sales order', function () {
    $order = discountTaxOrder('sales order', [['quantity' => '2']], [
        'customer_message' => 'Thank you', 'customer_po' => 'PO-9', 'ship_date' => '2026-05-25', 'ship_via' => 'Truck', 'fob' => 'Origin', 'tracking_no' => 'TRACK-1',
    ]);
    $first = discountTaxMake($order, [1]);
    $second = discountTaxMake($order);

    expect($first->only(['customer_message', 'customer_po', 'ship_via', 'fob', 'tracking_no']))
        ->toBe(['customer_message' => 'Thank you', 'customer_po' => 'PO-9', 'ship_via' => 'Truck', 'fob' => 'Origin', 'tracking_no' => 'TRACK-1'])
        ->and($first->ship_date->toDateString())->toBe('2026-05-25')
        // The date and the number were the first shipment's.
        ->and($second->only(['customer_message', 'ship_via', 'fob', 'ship_date', 'tracking_no']))
        ->toBe(['customer_message' => 'Thank you', 'ship_via' => 'Truck', 'fob' => 'Origin', 'ship_date' => null, 'tracking_no' => null]);
});

it('shares an amount off a line over its parts, the last one taking the rest', function (string $kind) {
    $order = discountTaxOrder($kind, [['quantity' => '3', 'unit_price_cents' => 5000, 'line_discount_cents' => 10000]]);

    $discounts = array_map(fn (): int => (int) discountTaxMake($order, [1])->lines->first()->line_discount_cents, [1, 2, 3]);
    [$says, $comesTo] = discountTaxSums($order);

    expect($discounts)->toBe([3333, 3334, 3333])
        ->and($comesTo)->toBe($says);
})->with('order kinds');

it('rounds each part by itself and evens out the cents, so the parts come to the order', function (string $kind) {
    // 1.6665 of tax on each of three: 5.00 on the order, and 5.01 if each were rounded up.
    $order = discountTaxOrder($kind, [['quantity' => '3', 'unit_price_cents' => 3333, 'secondary_tax_code_id' => null]]);

    $taxes = array_map(fn (): int => (int) discountTaxMake($order, [1])->tax_cents, [1, 2, 3]);

    expect($taxes)->toBe([167, 167, 166])
        ->and((int) $order->tax_cents)->toBe(500);
})->with('order kinds');

it('comes to the order to the cent however it is split, voided, deleted or edited', function (string $kind) {
    mt_srand(20260520);

    for ($round = 0; $round < 25; $round++) {
        $lines = [];

        foreach (range(1, mt_rand(1, 4)) as $ignored) {
            $quantity = mt_rand(0, 2) === 0 ? mt_rand(5, 400) / 10 : mt_rand(1, 30);
            $price = mt_rand(1, 9999);
            $lines[] = ['quantity' => (string) $quantity, 'unit_price_cents' => $price]
                + match (mt_rand(0, 2)) {
                    0 => ['line_discount_pct' => (string) (mt_rand(0, 4000) / 100)],
                    1 => ['line_discount_cents' => mt_rand(0, (int) ($quantity * $price))],
                    default => [],
                }
            + (mt_rand(0, 1) === 0 ? ['secondary_tax_code_id' => null] : []);
        }

        $order = discountTaxOrder($kind, $lines);
        $made = [];

        foreach (range(1, 12) as $step) {
            $left = $order->fresh(['lines'])->lines->map(fn ($line): float => $line->qtyBackordered())->all();
            $now = array_map(fn (float $quantity): float => min($quantity, round(mt_rand(0, 100) / 100 * $quantity, mt_rand(0, 1)) ?: $quantity), $left);

            if (array_sum($now) > 0) {
                $made[] = discountTaxMake($order, $now);
            }

            $index = array_rand($made);
            $document = $made[$index];

            if ($step % 4 === 0) {
                $document instanceof Invoice ? app(InvoicePoster::class)->post($document) : app(BillPoster::class)->post($document);
                $document instanceof Invoice ? app(InvoicePoster::class)->void($document->fresh()) : app(BillPoster::class)->void($document->fresh());
                unset($made[$index]);
            } elseif ($step % 4 === 1) {
                app(TransactionDeleter::class)->delete($document->fresh());
                unset($made[$index]);
            } elseif ($step % 4 === 2) {
                $line = $document->fresh('lines')->lines->first();
                discountTaxSaveAgain($document, [0 => ['quantity' => (string) round((float) $line->quantity / 2, 4)]]);
            } else {
                $before = $document->fresh()->total_cents;
                expect((int) discountTaxSaveAgain($document)->total_cents)->toBe((int) $before);
            }
        }

        if ($order->fresh(['lines'])->lines->sum(fn ($line): float => $line->qtyBackordered()) > 0) {
            $made[] = discountTaxMake($order);
        }

        [$says, $comesTo] = discountTaxSums($order);
        expect($comesTo)->toBe($says, "{$kind} in round {$round}");
    }
})->with('order kinds');

it('keeps the order\'s cents when the last invoice or bill is opened in its form and saved', function (string $kind) {
    $order = discountTaxOrder($kind, [
        ['quantity' => '3', 'unit_price_cents' => 3333, 'line_discount_pct' => '10'],
        ['quantity' => '3', 'unit_price_cents' => 3333, 'line_discount_cents' => 1000],
    ]);
    discountTaxMake($order, [1, 1]);
    discountTaxMake($order, [1, 1]);
    $last = discountTaxMake($order);
    [$says] = discountTaxSums($order);
    $form = $kind === 'sales order' ? ['pages::invoices.form', 'invoice'] : ['pages::bills.form', 'bill'];

    $page = Livewire::test($form[0], ['company' => $this->company, $form[1] => $last])
        ->assertSee('3.33 off')
        ->set('lines.0.description', 'Reworded')
        // Any change to a line works it out again.
        ->set('lines.0.quantity', '1.0')
        ->set('lines.1.quantity', '1.0');
    expect(array_sum(array_column($page->get('lines'), 'total')))->toBe((int) $last->total_cents);
    $page->call('saveDraft')->assertHasNoErrors();

    $saved = $last->fresh('lines');
    expect($saved->lines->first()->description)->toBe('Reworded')
        ->and($saved->only(['subtotal_cents', 'tax_cents', 'total_cents']))->toBe($last->only(['subtotal_cents', 'tax_cents', 'total_cents']))
        ->and(discountTaxSums($order)[1])->toBe($says)
        // Another quantity is worked out by itself.
        ->and((int) $page->set('lines.0.quantity', '2')->get('lines.0.subtotal'))->toBe(5999);
})->with('order kinds');

it('takes an amount off a bill line away, or replaces it, when the bill form is told to', function () {
    $bill = discountTaxMake(discountTaxOrder('purchase order', [['quantity' => '2', 'unit_price_cents' => 5000, 'line_discount_cents' => 1250]]));
    $form = fn () => Livewire::test('pages::bills.form', ['company' => $this->company, 'bill' => $bill->fresh()]);

    $form()->set('lines.0.discount_pct', '50')->assertDontSeeHtml('line-discount-amount-remove')->call('saveDraft')->assertHasNoErrors();
    expect($bill->fresh()->lines->first()->only(['line_discount_cents', 'line_subtotal_cents']))->toBe(['line_discount_cents' => 5000, 'line_subtotal_cents' => 5000]);

    discountTaxSaveAgain($bill, [0 => ['line_discount_pct' => null, 'line_discount_cents' => 1250]]);
    $form()->assertSee('12.50 off')->set('lines.0.discount_cents', 0)->call('saveDraft')->assertHasNoErrors();
    expect((int) $bill->fresh()->subtotal_cents)->toBe(10000);

    // A copy of the bill has it too.
    discountTaxSaveAgain($bill, [0 => ['line_discount_cents' => 1250]]);
    Livewire::withQueryParams(['from' => $bill->id])->test('pages::bills.form', ['company' => $this->company])->call('saveDraft')->assertHasNoErrors();
    expect((int) Bill::query()->whereKeyNot($bill->id)->sole()->subtotal_cents)->toBe(8750);
});

it('evens out the cents of a Subtotal and a percentage Discount line too', function () {
    $subtotal = Item::factory()->create(['name' => 'Subtotal', 'type' => ItemType::Subtotal, 'income_account_id' => null]);
    $discount = Item::factory()->create(['name' => 'Discount', 'type' => ItemType::Discount, 'income_account_id' => $this->income]);

    mt_srand(42);

    for ($round = 0; $round < 15; $round++) {
        $line = fn (): array => ['quantity' => (string) mt_rand(2, 9), 'unit_price_cents' => mt_rand(100, 9999)];
        $order = discountTaxOrder('sales order', [
            $line(), $line(),
            ['item_id' => $subtotal->id, 'tax_code_id' => null, 'secondary_tax_code_id' => null],
            ['item_id' => $discount->id, 'rate_pct' => (string) mt_rand(1, 30)],
            $line(),
            ['item_id' => $discount->id, 'rate_pct' => '7.5', 'secondary_tax_code_id' => null],
        ]);

        $first = null;

        while ($order->fresh(['lines'])->effectiveStatus() !== SalesOrderStatus::Closed) {
            $left = $order->fresh(['lines'])->lines->map(fn ($line): float => $line->qtyBackordered())->all();
            $now = array_map(fn (float $quantity): float => min($quantity, (float) mt_rand(1, 4)), $left);
            $invoice = discountTaxMake($order, $now);
            $first ??= $invoice;
            expect((int) discountTaxSaveAgain($invoice)->total_cents)->toBe((int) $invoice->total_cents);
        }

        app(TransactionDeleter::class)->delete($first);
        discountTaxMake($order);

        [$says, $comesTo] = discountTaxSums($order);
        expect($comesTo)->toBe($says, "round {$round}");
    }
});

it('tells two lines alike apart', function (string $kind) {
    $alike = ['quantity' => '3', 'unit_price_cents' => 3333, 'secondary_tax_code_id' => null];
    $order = discountTaxOrder($kind, [$alike, $alike]);
    discountTaxMake($order, [1, 0]);
    discountTaxMake($order, [1, 1]);
    // The first line is complete with this one, the second isn't.
    $third = discountTaxMake($order, [1, 1]);

    expect($third->lines->pluck('line_tax_cents')->all())->toBe([166, 167])
        ->and(discountTaxSaveAgain($third)->lines()->pluck('line_tax_cents')->all())->toBe([166, 167]);

    discountTaxMake($order);
    [$says, $comesTo] = discountTaxSums($order);
    expect($comesTo)->toBe($says);
})->with('order kinds');

it('carries tax codes, a class and a location that are inactive since', function (string $kind) {
    $class = Classification::create(['name' => 'North', 'is_active' => true]);
    $order = discountTaxOrder($kind, [['quantity' => '4', 'unit_price_cents' => 1234, 'class_id' => $class->id]]);
    $this->gst->update(['is_active' => false]);
    $this->qst->update(['is_active' => false]);
    $class->update(['is_active' => false]);

    $made = discountTaxMake($order);
    $form = $kind === 'sales order' ? ['pages::invoices.form', 'invoice'] : ['pages::bills.form', 'bill'];
    Livewire::test($form[0], ['company' => $this->company, $form[1] => $made])->call('saveDraft')->assertHasNoErrors();
    $line = $made->fresh('lines')->lines->first();

    expect((int) $made->total_cents)->toBe((int) $order->total_cents)
        ->and($line->only(['tax_code_id', 'secondary_tax_code_id', 'class_id']))->toBe(['tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->qst->id, 'class_id' => $class->id])
        ->and((int) $line->line_total_cents)->toBe((int) $order->total_cents);
})->with('order kinds');

it('evens out only rounding, never what was changed on purpose', function (string $kind) {
    $line = ['quantity' => '2', 'unit_price_cents' => 1001, 'line_discount_pct' => '10', 'secondary_tax_code_id' => null];
    $second = function (array $changes) use ($kind, $line): array {
        $order = discountTaxOrder($kind, [$line]);
        discountTaxSaveAgain(discountTaxMake($order, [1]), [0 => $changes]);

        return discountTaxMake($order)->lines->first()->only(['line_discount_cents', 'line_subtotal_cents', 'line_tax_cents']);
    };
    $own = ['line_discount_cents' => 100, 'line_subtotal_cents' => 901, 'line_tax_cents' => 45];

    // The order says 20.02 less 2.00 and 0.90 of tax: both parts as they are.
    expect($second([]))->toBe($own)
        // Another price, no discount (as a version before 1.6.0 left it), another tax.
        ->and($second(['unit_price_cents' => 1002]))->toBe($own)
        ->and($second(['line_discount_pct' => null, 'line_discount_cents' => 0]))->toBe($own)
        ->and($second(['tax_code_id' => $this->qst->id]))->toBe($own)
        ->and($second(['tax_override_cents' => 47]))->toBe($own);

    // A new rate taxes what is made from then on, and nothing is taken back.
    $order = discountTaxOrder($kind, [['quantity' => '2', 'unit_price_cents' => 10000, 'secondary_tax_code_id' => null]]);
    discountTaxMake($order, [1]);
    $this->gst->update(['rate_basis_points' => 700]);
    expect((int) discountTaxMake($order)->tax_cents)->toBe(700);
})->with('order kinds');

it('gives what is left of an amount off to the next part, whatever the parts before it took', function (string $kind) {
    $order = discountTaxOrder($kind, [['quantity' => '4', 'unit_price_cents' => 5000, 'line_discount_cents' => 4000]]);
    $first = discountTaxMake($order, [2]);
    expect((int) $first->lines->first()->line_discount_cents)->toBe(2000);

    discountTaxSaveAgain($first, [0 => ['line_discount_cents' => 500]]);
    expect((int) discountTaxMake($order, [1])->lines->first()->line_discount_cents)->toBe(1750)
        ->and((int) discountTaxMake($order)->lines->first()->line_discount_cents)->toBe(1750);

    [$says, $comesTo] = discountTaxSums($order);
    expect($comesTo)->toBe($says);
})->with('order kinds');

it('invoices a sales order over the API to the order\'s total', function () {
    $order = discountTaxOrder('sales order', [['quantity' => '3', 'unit_price_cents' => 3333, 'line_discount_pct' => '10', 'service_date' => '2026-05-18']]);
    $this->qst->update(['is_active' => false]);
    $id = $order->lines->first()->id;
    ['plaintext' => $key] = CompanyApiKey::mint($this->company, 'Test');
    app()->forgetInstance('current_company');

    $totals = [];

    foreach ([1, 1, 1] as $quantity) {
        $invoice = $this->postJson("/api/v1/sales-orders/{$order->id}/fulfill", ['lines' => [$id => $quantity]], ['Authorization' => "Bearer {$key}"])->assertCreated()->json('data');
        $totals[] = $invoice['total_cents'];
        expect($invoice['lines'][0])->toMatchArray(['line_discount_pct' => '10.0000', 'secondary_tax_code_id' => $this->qst->id, 'service_date' => '2026-05-18']);
    }

    expect(array_sum($totals))->toBe((int) $order->total_cents);
});

it('comes to the estimate when it goes through a sales order', function () {
    $estimate = app(SaveEstimate::class)->handle(['contact_id' => $this->customer->id, 'estimate_date' => '2026-05-19', 'lines' => [
        ['account_id' => $this->income, 'description' => 'Line', 'quantity' => '3', 'unit_price_cents' => 3333, 'line_discount_cents' => 1000, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->qst->id],
    ]]);
    $order = app(ConvertEstimateToSalesOrder::class)->handle($estimate);

    expect(array_sum(array_map(fn (): int => (int) discountTaxMake($order, [1])->total_cents, [1, 2, 3])))->toBe((int) $estimate->total_cents);
});

it('credits the last invoice of an order at what it charged', function () {
    $order = discountTaxOrder('sales order', [['quantity' => '3', 'unit_price_cents' => 3333, 'secondary_tax_code_id' => null]]);
    discountTaxMake($order, [1]);
    discountTaxMake($order, [1]);
    $last = discountTaxMake($order);
    app(InvoicePoster::class)->post($last);

    $form = Livewire::withQueryParams(['invoice' => $last->id])->test('pages::credit-memos.form', ['company' => $this->company]);
    $form->call('saveDraft')->assertHasNoErrors();
    $credit = $last->contact->creditMemos()->sole();
    expect((int) $credit->total_cents)->toBe((int) $last->total_cents);

    // And so it does when it is saved again.
    $line = $credit->lines()->sole();
    app(SaveCreditMemo::class)->handle(['contact_id' => $credit->contact_id, 'credit_memo_date' => '2026-05-22', 'lines' => [$line->only(['account_id', 'description', 'quantity', 'unit_price_cents', 'tax_code_id'])]], $credit);
    expect((int) $credit->fresh()->total_cents)->toBe((int) $last->total_cents);
});

it('closes the order when everything is made, and counts a purchase order the same way', function () {
    foreach (['sales order' => SalesOrderStatus::Closed, 'purchase order' => PurchaseOrderStatus::Closed] as $kind => $closed) {
        $order = discountTaxOrder($kind, [['quantity' => '3', 'line_discount_pct' => '5']]);
        discountTaxMake($order, [1]);
        discountTaxMake($order);

        expect($order->fresh(['lines'])->effectiveStatus())->toBe($closed);
    }
});
