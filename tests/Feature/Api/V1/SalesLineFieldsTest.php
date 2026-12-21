<?php

use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\ItemType;
use App\Models\Account;
use App\Models\Classification;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Location;
use App\Models\TaxCode;
use App\Services\Posting\InvoicePoster;

/*
 * What a sales line stores besides its quantity, price, account and tax: its
 * own discount, its service date, its class and location, and on an invoice
 * its markup (and the invoice's own discount). The web forms save them, so
 * the API has to return them and take them back, or reading a document and
 * sending it back would quietly strip them and change its total.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->class = Classification::create(['name' => 'Online store']);
    $this->location = Location::create(['name' => 'Warehouse']);
    app()->forgetInstance('current_company');

    // What a client sends back after reading a document: the record as it came.
    $this->comparable = fn (array $document): array => [
        ...collect($document)->except(['lines', 'row_version', 'updated_at'])->all(),
        'lines' => array_map(fn (array $line): array => collect($line)->except('id')->all(), $document['lines']),
    ];
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

// ---- invoices ------------------------------------------------------------------

it('keeps an invoice\'s discounts when it was discounted in the web app, read over the API and sent back', function () {
    // Saved the way the invoice form saves it: 10% off the line, 5% off the invoice.
    app()->instance('current_company', $this->company);
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'due_date' => '2026-06-19',
        'document_discount_pct' => '5',
        'lines' => [[
            'account_id' => $this->income->id,
            'description' => 'Consulting',
            'service_date' => '2026-05-18',
            'quantity' => '10',
            'unit_price_cents' => 12000,
            'line_discount_pct' => '10',
            'line_markup_pct' => '2.5',
            'tax_code_id' => $this->gst->id,
            'class_id' => $this->class->id,
            'location_id' => $this->location->id,
        ]],
    ]);
    app(InvoicePoster::class)->post($invoice);
    app()->forgetInstance('current_company');

    $read = $this->getJson("/api/v1/invoices/{$invoice->id}", $this->h)->assertOk()->json('data');

    // 120,000 + 2.5% markup = 123,000; less 10% = 110,700; less the 5% invoice discount (5,535) = 105,165; GST 5,258.
    expect($read['lines'][0])->toMatchArray([
        'service_date' => '2026-05-18',
        'line_markup_pct' => '2.5000',
        'line_markup_cents' => 3000,
        'line_discount_pct' => '10.0000',
        'line_discount_cents' => 12300,
        'line_subtotal_cents' => 110700,
        'line_tax_cents' => 5258,
        'class_id' => $this->class->id,
        'location_id' => $this->location->id,
    ])
        ->and($read['document_discount_pct'])->toBe('5.0000')
        ->and($read['document_discount_cents'])->toBe(5535)
        ->and($read['subtotal_cents'])->toBe(110700)
        ->and($read['total_cents'])->toBe(110423);

    $sentBack = $this->putJson("/api/v1/invoices/{$invoice->id}", $read, $this->h)->assertOk()->json('data');

    expect(($this->comparable)($sentBack))->toBe(($this->comparable)($read))
        ->and($sentBack['status'])->toBe('posted')
        ->and($this->customer->fresh()->ar_balance_cents)->toBe(110423);
});

it('takes a line discount and a markup on an invoice as percentages, with the amounts they work out to', function () {
    $response = $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'lines' => [
            ['description' => 'Discounted', 'quantity' => '2', 'unit_price_cents' => 5000, 'line_discount_pct' => 12.5, 'account_id' => $this->income->id, 'tax_code_id' => $this->gst->id],
            // An amount sent beside the percentage is ignored: the percentage is what counts.
            ['description' => 'Both', 'quantity' => '1', 'unit_price_cents' => 10000, 'line_discount_pct' => '20', 'line_discount_cents' => 1, 'account_id' => $this->income->id],
            ['description' => 'Marked up', 'quantity' => '1', 'unit_price_cents' => 10000, 'line_markup_pct' => '15', 'line_markup_cents' => 1, 'account_id' => $this->income->id],
            ['description' => 'Plain', 'quantity' => '1', 'unit_price_cents' => 1000, 'account_id' => $this->income->id],
        ],
    ], $this->h);

    $response->assertCreated()
        ->assertJsonPath('data.lines.0.line_discount_pct', '12.5000')
        ->assertJsonPath('data.lines.0.line_discount_cents', 1250)
        ->assertJsonPath('data.lines.0.line_subtotal_cents', 8750)
        ->assertJsonPath('data.lines.0.line_tax_cents', 438)
        ->assertJsonPath('data.lines.1.line_discount_pct', '20.0000')
        ->assertJsonPath('data.lines.1.line_discount_cents', 2000)
        ->assertJsonPath('data.lines.1.line_subtotal_cents', 8000)
        ->assertJsonPath('data.lines.2.line_markup_pct', '15.0000')
        ->assertJsonPath('data.lines.2.line_markup_cents', 1500)
        ->assertJsonPath('data.lines.2.line_subtotal_cents', 11500)
        ->assertJsonPath('data.lines.3.line_discount_pct', null)
        ->assertJsonPath('data.lines.3.line_discount_cents', 0)
        ->assertJsonPath('data.lines.3.line_markup_pct', null)
        ->assertJsonPath('data.lines.3.line_markup_cents', 0)
        ->assertJsonPath('data.subtotal_cents', 29250)
        ->assertJsonPath('data.total_cents', 29688)
        ->assertJsonPath('data.document_discount_cents', 0)
        ->assertJsonPath('data.document_discount_pct', null);

    // The income credited is the discounted, marked-up amount.
    $entry = Invoice::withoutGlobalScopes()->findOrFail($response->json('data.id'))->journalEntry;
    expect((int) $entry->lines->where('account_id', $this->income->id)->sum('credit_cents'))->toBe(29250);
});

it('takes a discount on the whole invoice as a percentage, keeps it when an update leaves it out and drops it on null', function () {
    $body = fn (array $overrides = []): array => array_merge([
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 20000, 'account_id' => $this->income->id, 'tax_code_id' => $this->gst->id]],
    ], $overrides);

    $created = $this->postJson('/api/v1/invoices', $body(['document_discount_pct' => '10', 'document_discount_cents' => 1]), $this->h);

    $created->assertCreated()
        ->assertJsonPath('data.document_discount_pct', '10.0000')
        ->assertJsonPath('data.document_discount_cents', 2000)
        ->assertJsonPath('data.subtotal_cents', 20000)
        ->assertJsonPath('data.tax_cents', 900)
        ->assertJsonPath('data.total_cents', 18900);

    $this->putJson('/api/v1/invoices/'.$created->json('data.id'), $body(), $this->h)
        ->assertOk()
        ->assertJsonPath('data.document_discount_pct', '10.0000')
        ->assertJsonPath('data.total_cents', 18900);

    $this->putJson('/api/v1/invoices/'.$created->json('data.id'), $body(['document_discount_pct' => null]), $this->h)
        ->assertOk()
        ->assertJsonPath('data.document_discount_pct', null)
        ->assertJsonPath('data.document_discount_cents', 0)
        ->assertJsonPath('data.total_cents', 21000);
});

it('refuses a markup or an invoice discount sent as an amount with no percentage, but not a line discount', function () {
    $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'document_discount_cents' => 2500,
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 20000, 'line_discount_cents' => 500, 'line_markup_cents' => 300, 'account_id' => $this->income->id]],
    ], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors([
            'document_discount_cents' => 'An invoice\'s discount is a percentage: send document_discount_pct. For a fixed amount off, add a Discount item line.',
            'lines.0.line_markup_cents' => 'A line\'s markup is a percentage: send line_markup_pct.',
        ])
        // A line's discount as an amount is a fixed amount off, which the
        // invoice form keeps (see SalesTaxAsChargedApiTest).
        ->assertJsonMissingValidationErrors('lines.0.line_discount_cents');

    expect(Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);
});

it('counts a line\'s discount when it checks that an invoice isn\'t below zero', function () {
    $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'lines' => [
            ['description' => 'Free of charge', 'quantity' => '1', 'unit_price_cents' => 5000, 'line_discount_pct' => '100', 'account_id' => $this->income->id],
            ['description' => 'Coupon', 'quantity' => '1', 'unit_price_cents' => -100, 'account_id' => $this->income->id],
        ],
    ], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines' => 'The invoice total can\'t be below zero. Use a credit memo for a net credit.']);

    expect(Invoice::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);
});

it('asks for the price of an item that has none when the sale would come to 0.00, and gives it away only when told to', function (string $resource) {
    app()->instance('current_company', $this->company);
    $items = fn (int $price): Item => Item::factory()->create(['income_account_id' => $this->income->id, 'default_price_cents' => $price]);
    [$unpriced, $priced] = [$items(0), $items(1500)];
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->firstOrFail();
    app()->forgetInstance('current_company');
    $send = fn (array ...$lines) => $this->postJson("/api/v1/{$resource}", [
        ...($resource === 'invoices' ? ['contact_id' => $this->customer->id, 'invoice_date' => '2026-05-20'] : ['receipt_date' => '2026-05-20', 'deposit_to_account_id' => $bank->id]),
        'lines' => $lines,
    ], $this->h);
    $message = 'This item has no default price, so send unit_price_cents. Send 0 to give it away.';

    $send(['item_id' => $unpriced->id, 'quantity' => '3'])
        ->assertStatus(422)->assertJsonValidationErrors(['lines.0.unit_price_cents' => $message]);
    // A coupon takes the rest of the sale to 0.00: the price is still missing.
    $send(['item_id' => $priced->id, 'quantity' => '1'], ['description' => 'Coupon', 'account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => -1500], ['item_id' => $unpriced->id, 'quantity' => '3', 'unit_price_cents' => null])
        ->assertStatus(422)->assertJsonValidationErrors(['lines.2.unit_price_cents' => $message])->assertJsonMissingValidationErrors(['lines.0.unit_price_cents', 'lines.1.unit_price_cents']);

    // Beside lines that come to something, it is a line of 0.00, as it always was.
    $send(['item_id' => $priced->id, 'quantity' => '1'], ['item_id' => $unpriced->id, 'quantity' => '3'])
        ->assertCreated()->assertJsonPath('data.total_cents', 1500)->assertJsonPath('data.lines.1.unit_price_cents', 0);

    $id = $send(['item_id' => $unpriced->id, 'quantity' => '3', 'unit_price_cents' => 0])->assertCreated()->assertJsonPath('data.total_cents', 0)->json('data.id');
    $send(['item_id' => $priced->id, 'quantity' => '2'])->assertCreated()->assertJsonPath('data.total_cents', 3000);

    $this->putJson("/api/v1/{$resource}/{$id}", [
        ...($resource === 'invoices' ? ['contact_id' => $this->customer->id, 'invoice_date' => '2026-05-20'] : ['receipt_date' => '2026-05-20', 'deposit_to_account_id' => $bank->id]),
        'lines' => [['item_id' => $unpriced->id, 'quantity' => '3']],
    ], $this->h)->assertStatus(422)->assertJsonValidationErrors(['lines.0.unit_price_cents' => $message]);
})->with(['invoices', 'sales-receipts']);

it('counts the tax when a negative line takes a sale below zero', function (string $resource) {
    app()->instance('current_company', $this->company);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->firstOrFail();
    app()->forgetInstance('current_company');
    $send = fn (int $exempt, array $extra = []) => $this->postJson("/api/v1/{$resource}", [
        ...($resource === 'invoices' ? ['contact_id' => $this->customer->id, 'invoice_date' => '2026-05-20'] : ['receipt_date' => '2026-05-20', 'deposit_to_account_id' => $bank->id]),
        'lines' => [
            ['description' => 'Book', 'quantity' => '1', 'unit_price_cents' => $exempt, 'account_id' => $this->income->id],
            ['description' => 'Coupon', 'quantity' => '1', 'unit_price_cents' => -10000, 'account_id' => $this->income->id, 'tax_code_id' => $this->gst->id],
        ],
        ...$extra,
    ], $this->h);

    // 101.00 less 100.00 and its 5.00 of GST is 4.00 below zero.
    $send(10100)->assertStatus(422)->assertJsonValidationErrors(['lines' => 'can\'t be below zero']);
    $send(10100, ['post' => false])->assertStatus(422)->assertJsonValidationErrors(['lines' => 'can\'t be below zero']);
    $send(10500)->assertCreated()->assertJsonPath('data.total_cents', 0);
    $send(10600)->assertCreated()->assertJsonPath('data.total_cents', 100);
})->with(['invoices', 'sales-receipts']);

it('keeps invoice lines in the order they were sent, whatever each one leaves out', function () {
    app()->instance('current_company', $this->company);
    $subtotal = Item::factory()->create(['type' => ItemType::Subtotal, 'income_account_id' => null]);
    app()->forgetInstance('current_company');

    $response = $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'post' => false,
        'lines' => [
            ['quantity' => '1', 'unit_price_cents' => 1000, 'account_id' => $this->income->id],
            ['description' => 'Second', 'quantity' => '1', 'unit_price_cents' => 2000, 'account_id' => $this->income->id],
            ['item_id' => $subtotal->id],
            ['quantity' => '1', 'unit_price_cents' => 4000, 'account_id' => $this->income->id],
        ],
    ], $this->h)->assertCreated();

    expect(array_column($response->json('data.lines'), 'amount_cents'))->toBe([1000, 2000, 3000, 4000]);
});

// ---- credit memos and sales orders ---------------------------------------------------

it('returns and takes back a line\'s discount, service date, class and location', function (string $resource, string $dateField) {
    app()->instance('current_company', $this->company);
    $subtotal = Item::factory()->create(['type' => ItemType::Subtotal, 'income_account_id' => null]);
    $discount = Item::factory()->create(['type' => ItemType::Discount, 'income_account_id' => $this->income->id]);
    $widget = Item::factory()->create(['income_account_id' => $this->income->id, 'default_price_cents' => 2500]);
    app()->forgetInstance('current_company');

    $created = $this->postJson("/api/v1/{$resource}", [
        'contact_id' => $this->customer->id,
        $dateField => '2026-05-20',
        'lines' => [
            [
                'description' => 'Ceramic mug',
                'service_date' => '2026-05-19',
                'quantity' => '4',
                'unit_price_cents' => 2500,
                'line_discount_pct' => '15',
                'account_id' => $this->income->id,
                'tax_code_id' => $this->gst->id,
                'class_id' => $this->class->id,
                'location_id' => $this->location->id,
            ],
            ['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 8000, 'account_id' => $this->income->id],
            // An item line with no price or account of its own, then the special lines:
            // a Subtotal comes back with no account, a Discount with a negative price.
            ['item_id' => $widget->id, 'quantity' => '4'],
            ['item_id' => $subtotal->id],
            ['item_id' => $discount->id, 'rate_pct' => '10'],
            ['item_id' => $discount->id, 'unit_price_cents' => 250],
        ],
    ], $this->h)->assertCreated();

    $created
        ->assertJsonPath('data.lines.0.service_date', '2026-05-19')
        ->assertJsonPath('data.lines.0.line_discount_pct', '15.0000')
        ->assertJsonPath('data.lines.0.line_discount_cents', 1500)
        ->assertJsonPath('data.lines.0.line_subtotal_cents', 8500)
        ->assertJsonPath('data.lines.0.line_tax_cents', 425)
        ->assertJsonPath('data.lines.0.class_id', $this->class->id)
        ->assertJsonPath('data.lines.0.location_id', $this->location->id)
        ->assertJsonPath('data.lines.1.service_date', null)
        ->assertJsonPath('data.lines.1.line_discount_pct', null)
        ->assertJsonPath('data.lines.1.line_discount_cents', 0)
        ->assertJsonPath('data.lines.1.class_id', null)
        ->assertJsonPath('data.lines.2.unit_price_cents', 2500)
        ->assertJsonPath('data.lines.2.line_subtotal_cents', 10000)
        ->assertJsonPath('data.lines.3.line_type', 'subtotal')
        ->assertJsonPath('data.lines.3.account_id', null)
        ->assertJsonPath('data.lines.3.amount_cents', 26500)
        ->assertJsonPath('data.lines.4.line_type', 'discount')
        ->assertJsonPath('data.lines.4.unit_price_cents', -2650)
        ->assertJsonPath('data.lines.5.unit_price_cents', -250)
        ->assertJsonPath('data.subtotal_cents', 23600)
        ->assertJsonPath('data.total_cents', 24025);

    // Read it and send it back exactly as it came. A sales order reports each
    // line's quantity as qty_ordered, and takes that back as the quantity.
    $read = $this->getJson("/api/v1/{$resource}/".$created->json('data.id'), $this->h)->assertOk()->json('data');
    $sentBack = $this->putJson("/api/v1/{$resource}/{$read['id']}", $read, $this->h)->assertOk()->json('data');

    expect(($this->comparable)($sentBack))->toBe(($this->comparable)($read));
})->with([
    'credit memos' => ['credit-memos', 'credit_memo_date'],
    'sales orders' => ['sales-orders', 'order_date'],
    'invoices' => ['invoices', 'invoice_date'],
]);

it('takes a sales order\'s quantity as qty_ordered when quantity is left out, and quantity when both are sent', function () {
    app()->instance('current_company', $this->company);
    $widget = Item::factory()->create(['income_account_id' => $this->income->id, 'default_price_cents' => 2500]);
    app()->forgetInstance('current_company');

    $order = fn (array $lines) => $this->postJson('/api/v1/sales-orders', ['contact_id' => $this->customer->id, 'order_date' => '2026-05-20', 'lines' => $lines], $this->h);

    // An item line sent back as read used to fall to a quantity of 1: 4 × 25.00 became 25.00.
    $order([['item_id' => $widget->id, 'qty_ordered' => '4.0000']])
        ->assertCreated()
        ->assertJsonPath('data.lines.0.qty_ordered', '4.0000')
        ->assertJsonPath('data.total_cents', 10000);

    // A line with no item was refused for want of a quantity.
    $order([['description' => 'Teapot', 'qty_ordered' => '2', 'unit_price_cents' => 8000, 'account_id' => $this->income->id]])
        ->assertCreated()
        ->assertJsonPath('data.total_cents', 16000);

    $order([['description' => 'Teapot', 'quantity' => '3', 'qty_ordered' => '2', 'unit_price_cents' => 8000, 'account_id' => $this->income->id]])
        ->assertCreated()
        ->assertJsonPath('data.lines.0.qty_ordered', '3.0000');

    // Neither: still required.
    $order([['description' => 'Teapot', 'unit_price_cents' => 8000, 'account_id' => $this->income->id]])
        ->assertStatus(422)
        ->assertJsonValidationErrors('lines.0.quantity');
});

it('takes a negative price back on a Discount item line only', function (string $resource, string $dateField) {
    app()->instance('current_company', $this->company);
    $discount = Item::factory()->create(['type' => ItemType::Discount, 'income_account_id' => $this->income->id]);
    $widget = Item::factory()->create(['income_account_id' => $this->income->id, 'default_price_cents' => 2500]);
    app()->forgetInstance('current_company');

    $send = fn (array $lines) => $this->postJson("/api/v1/{$resource}", ['contact_id' => $this->customer->id, $dateField => '2026-05-20', 'lines' => $lines], $this->h);
    $mug = ['description' => 'Ceramic mug', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id];

    // Either sign is an amount off.
    $send([$mug, ['item_id' => $discount->id, 'unit_price_cents' => -750]])
        ->assertCreated()
        ->assertJsonPath('data.lines.1.unit_price_cents', -750)
        ->assertJsonPath('data.total_cents', 4250);

    // Anywhere else a price is 0 or more, as before.
    $send([$mug, ['description' => 'Coupon', 'quantity' => '1', 'unit_price_cents' => -750, 'account_id' => $this->income->id]])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.1.unit_price_cents' => 'The lines.1.unit price cents field must be at least 0.']);

    $send([$mug, ['item_id' => $widget->id, 'quantity' => '1', 'unit_price_cents' => -750]])
        ->assertStatus(422)
        ->assertJsonValidationErrors('lines.1.unit_price_cents');
})->with([
    'credit memos' => ['credit-memos', 'credit_memo_date'],
    'sales orders' => ['sales-orders', 'order_date'],
]);

it('refuses figures that can\'t be worked out or stored on any sales document, naming the field', function (string $resource, string $dateField) {
    $send = fn (array $line, array $extra = []) => $this->postJson("/api/v1/{$resource}", [
        'contact_id' => $this->customer->id,
        $dateField => '2026-05-20',
        'lines' => [['description' => 'Bullion', 'account_id' => $this->income->id, ...$line]],
        ...$extra,
    ], $this->h);

    $send(['quantity' => '1000', 'unit_price_cents' => 999999999999])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.quantity' => 'The quantity times the unit price comes to more than 9,999,999,999.99, the most one line can be.']);

    $send(['quantity' => '1', 'unit_price_cents' => 999999999999, 'line_discount_pct' => '50'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('lines.0.line_discount_pct');

    if ($resource === 'invoices') {
        $send(['quantity' => '1', 'unit_price_cents' => 999999999999, 'line_markup_pct' => '50'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['lines.0.line_markup_pct' => 'This markup comes to more than 21,474,836.47, the most a line\'s markup can be.']);

        $send(['quantity' => '1', 'unit_price_cents' => 999999999999], ['document_discount_pct' => '50'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['document_discount_pct' => 'This discount comes to more than 21,474,836.47, the most an invoice\'s discount can be. For a larger amount off, add a Discount item line.']);
    }
})->with([
    'invoices' => ['invoices', 'invoice_date'],
    'credit memos' => ['credit-memos', 'credit_memo_date'],
    'sales orders' => ['sales-orders', 'order_date'],
]);

it('refuses a line field that is out of range or belongs to another organization', function (string $resource, string $dateField) {
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    $theirClass = Classification::create(['name' => 'Theirs']);
    $theirLocation = Location::create(['name' => 'Theirs']);
    app()->forgetInstance('current_company');

    $this->postJson("/api/v1/{$resource}", [
        'contact_id' => $this->customer->id,
        $dateField => '2026-05-20',
        'lines' => [[
            'description' => 'Ceramic mug',
            'service_date' => 'not-a-date',
            'quantity' => '1',
            'unit_price_cents' => 2500,
            'line_discount_pct' => '101',
            'line_discount_cents' => -5,
            'account_id' => $this->income->id,
            'class_id' => $theirClass->id,
            'location_id' => $theirLocation->id,
        ]],
    ], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors([
            'lines.0.service_date', 'lines.0.line_discount_pct', 'lines.0.line_discount_cents', 'lines.0.class_id', 'lines.0.location_id',
        ]);

    // A discount as an amount, with no percentage. The invoice and credit memo
    // forms keep one, so it is a fixed amount off; the sales order form could
    // not, so there it is still refused.
    $amountOnly = $this->postJson("/api/v1/{$resource}", [
        'contact_id' => $this->customer->id,
        $dateField => '2026-05-20',
        'lines' => [['description' => 'Ceramic mug', 'quantity' => '1', 'unit_price_cents' => 2500, 'line_discount_cents' => 250, 'account_id' => $this->income->id]],
    ], $this->h);

    if ($resource === 'sales-orders') {
        $amountOnly->assertStatus(422)
            ->assertJsonValidationErrors(['lines.0.line_discount_cents' => 'A line\'s discount is a percentage: send line_discount_pct. For a fixed amount off, add a Discount item line.']);
    } else {
        $amountOnly->assertCreated()
            ->assertJsonPath('data.lines.0.line_discount_cents', 250)
            ->assertJsonPath('data.lines.0.line_discount_pct', null)
            ->assertJsonPath('data.total_cents', 2250);
    }
})->with([
    'invoices' => ['invoices', 'invoice_date'],
    'credit memos' => ['credit-memos', 'credit_memo_date'],
    'sales orders' => ['sales-orders', 'order_date'],
]);

it('refuses a markup or an invoice discount that is out of range', function () {
    $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'document_discount_pct' => '100.01',
        'document_discount_cents' => -1,
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 20000, 'line_markup_pct' => '-1', 'line_markup_cents' => -1, 'account_id' => $this->income->id]],
    ], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['document_discount_pct', 'document_discount_cents', 'lines.0.line_markup_pct', 'lines.0.line_markup_cents']);
});
