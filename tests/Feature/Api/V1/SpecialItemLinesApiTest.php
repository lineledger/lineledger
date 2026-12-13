<?php

use App\Enums\AccountSubtype;
use App\Enums\ItemType;
use App\Enums\ReceiptStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\Item;

beforeEach(function () {
    $this->company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->first();
    $this->customer = Contact::factory()->customer()->create();
    $this->bundle = Item::factory()->create(['type' => ItemType::Bundle, 'income_account_id' => $this->income->id]);
    $this->bundle->components()->create(['component_item_id' => Item::factory()->create(['income_account_id' => $this->income->id])->id, 'quantity' => '2', 'line_order' => 0]);
    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('creates subtotal, discount and payment items over the API', function () {
    $this->postJson('/api/v1/items', ['name' => 'Subtotal', 'type' => 'subtotal'], $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.type', 'subtotal')
        ->assertJsonPath('data.income_account_id', null);

    $this->postJson('/api/v1/items', ['name' => '10% off', 'type' => 'discount', 'income_account_id' => $this->income->id, 'default_rate_pct' => 10], $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.default_rate_pct', '10.0000');

    $this->postJson('/api/v1/items', ['name' => 'Deposit', 'type' => 'payment'], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('deposit_account_id');

    $this->postJson('/api/v1/items', ['name' => 'Deposit', 'type' => 'payment', 'deposit_account_id' => $this->uf->id], $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.deposit_account_id', $this->uf->id);
});

it('keeps a bundle a bundle, with its components, when an update leaves the type out', function () {
    $this->putJson("/api/v1/items/{$this->bundle->id}", ['name' => 'Renamed', 'income_account_id' => $this->income->id], $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.type', 'bundle');

    expect($this->bundle->fresh()->components()->count())->toBe(1);
});

it('takes subtotal and percentage discount lines on an invoice and reports them back', function () {
    app()->instance('current_company', $this->company);
    $subtotal = Item::factory()->create(['type' => ItemType::Subtotal, 'income_account_id' => null]);
    $discount = Item::factory()->create(['type' => ItemType::Discount, 'income_account_id' => $this->income->id, 'default_rate_pct' => '25', 'default_price_cents' => 0]);
    app()->forgetInstance('current_company');

    $response = $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-06-01',
        'lines' => [
            ['account_id' => $this->income->id, 'quantity' => 1, 'unit_price_cents' => 6000],
            ['account_id' => $this->income->id, 'quantity' => 2, 'unit_price_cents' => 2000],
            ['item_id' => $subtotal->id],
            ['item_id' => $discount->id],
        ],
    ], $this->h)->assertStatus(201);

    $response->assertJsonPath('data.total_cents', 7500)
        ->assertJsonPath('data.lines.2.line_type', 'subtotal')
        ->assertJsonPath('data.lines.2.amount_cents', 10000)
        ->assertJsonPath('data.lines.3.line_type', 'discount')
        ->assertJsonPath('data.lines.3.rate_pct', '25.0000')
        ->assertJsonPath('data.lines.3.amount_cents', -2500);
});

it('refuses an invoice whose discount leaves nothing to bill', function () {
    app()->instance('current_company', $this->company);
    $discount = Item::factory()->create(['type' => ItemType::Discount, 'income_account_id' => $this->income->id, 'default_price_cents' => 5000]);
    app()->forgetInstance('current_company');

    $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-06-01',
        'lines' => [
            ['account_id' => $this->income->id, 'quantity' => 1, 'unit_price_cents' => 3000],
            ['item_id' => $discount->id],
        ],
    ], $this->h)->assertStatus(422)->assertJsonValidationErrors('lines');
});

it('refuses a subtotal item on a bill', function () {
    app()->instance('current_company', $this->company);
    $subtotal = Item::factory()->create(['type' => ItemType::Subtotal, 'income_account_id' => null]);
    $vendor = Contact::factory()->create(['is_vendor' => true]);
    $expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->first();
    app()->forgetInstance('current_company');

    $this->postJson('/api/v1/bills', [
        'contact_id' => $vendor->id,
        'bill_date' => '2026-06-01',
        'lines' => [
            ['account_id' => $expense->id, 'quantity' => 1, 'unit_price_cents' => 3000],
            ['account_id' => $expense->id, 'quantity' => 1, 'unit_price_cents' => 0, 'item_id' => $subtotal->id],
        ],
    ], $this->h)->assertStatus(422)->assertJsonValidationErrors('lines.1.item_id');
});

it('records a payment line as a payment the receipts API can read but not change', function () {
    app()->instance('current_company', $this->company);
    $deposit = Item::factory()->create(['type' => ItemType::Payment, 'income_account_id' => null, 'deposit_account_id' => $this->uf->id, 'default_price_cents' => 0]);
    app()->forgetInstance('current_company');

    $invoiceId = $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-06-01',
        'lines' => [
            ['account_id' => $this->income->id, 'description' => 'Work', 'quantity' => 1, 'unit_price_cents' => 10000],
            ['item_id' => $deposit->id, 'unit_price_cents' => 2500],
        ],
    ], $this->h)->assertStatus(201)->json('data.id');

    $this->postJson("/api/v1/invoices/{$invoiceId}/post", [], $this->h)->assertSuccessful();

    app()->instance('current_company', $this->company);
    $receipt = CustomerReceipt::query()->where('paid_on_invoice_id', $invoiceId)->firstOrFail();
    app()->forgetInstance('current_company');

    $this->getJson("/api/v1/invoices/{$invoiceId}", $this->h)
        ->assertJsonPath('data.amount_paid_cents', 2500)
        ->assertJsonPath('data.lines.1.line_type', 'payment');

    $this->postJson("/api/v1/receipts/{$receipt->id}/void", [], $this->h)
        ->assertStatus(422)
        ->assertJsonFragment(['detail' => 'This payment was received on invoice '.Invoice::withoutGlobalScopes()->find($invoiceId)->invoice_no.'. Change or remove it there.']);

    // DELETE on a posted payment voids it, so it meets the same guard.
    $this->deleteJson("/api/v1/receipts/{$receipt->id}", [], $this->h)->assertStatus(422);

    expect($receipt->fresh()->status)->toBe(ReceiptStatus::Posted);
});
