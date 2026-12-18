<?php

use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\ItemType;
use App\Enums\TaxAppliesTo;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\SalesReceipt;
use App\Models\TaxCode;

/*
 * Over /api/v1: a sale another system has already taxed. Invoices, sales
 * receipts and credit memos take a tax amount per line (tax_override_cents,
 * secondary_tax_override_cents), prices that include tax
 * (prices_include_tax) and a line discount as an amount (line_discount_cents
 * with no percentage), and give all three back, so a document read and sent
 * back stays as it was to the cent.
 */

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::Canada, 'BC')->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Shop', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Online Shopper', 'is_customer' => true]);
    $this->sales = Account::query()->where('code', '4000')->firstOrFail();
    $this->undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->pst = TaxCode::query()->where('code', 'PST-BC')->firstOrFail();
    $this->vat = TaxCode::create([
        'code' => 'VAT20', 'name' => 'VAT (20%)', 'rate_basis_points' => 2000, 'agency_id' => $this->pst->agency_id,
        'applies_to' => TaxAppliesTo::Both, 'is_recoverable' => true, 'is_active' => true,
    ]);
    $this->subtotalItem = Item::factory()->create(['name' => 'Subtotal', 'type' => ItemType::Subtotal, 'income_account_id' => null]);
    app()->forgetInstance('current_company');

    // The three documents: path, the fields each needs besides its lines, and its model.
    $this->documents = [
        'invoices' => ['/api/v1/invoices', ['contact_id' => $this->customer->id, 'invoice_date' => '2026-03-10', 'due_date' => '2026-04-09'], Invoice::class],
        'sales receipts' => ['/api/v1/sales-receipts', ['receipt_date' => '2026-03-11', 'deposit_to_account_id' => $this->undeposited->id], SalesReceipt::class],
        'credit memos' => ['/api/v1/credit-memos', ['contact_id' => $this->customer->id, 'credit_memo_date' => '2026-03-12'], CreditMemo::class],
    ];

    // What a client sends back after reading a document: the record as it came.
    $this->comparable = fn (array $document): array => [
        ...collect($document)->except(['lines', 'row_version', 'updated_at'])->all(),
        'lines' => array_map(fn (array $line): array => collect($line)->except('id')->all(), $document['lines']),
    ];

    // The same record as a request body. A Subtotal line reads back with a null
    // account_id, which the line input schemas don't take: it is left out.
    $this->sendable = fn (array $document): array => [
        ...$document,
        'lines' => array_map(fn (array $line): array => $line['account_id'] === null ? collect($line)->except('account_id')->all() : $line, $document['lines']),
    ];

    // [account code, debit, credit] for each leg of a document's posted entry.
    $this->journal = function (string $model, int $id): array {
        $document = $model::withoutGlobalScopes()->findOrFail($id);

        return JournalEntry::withoutGlobalScopes()->findOrFail($document->journal_entry_id)
            ->lines()->with('account')->orderBy('line_order')->orderBy('id')->get()
            ->map(fn ($leg): array => [$leg->account->code, (int) $leg->debit_cents, (int) $leg->credit_cents])
            ->all();
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

dataset('documents that post tax', ['invoices', 'sales receipts', 'credit memos']);

// ---- a tax stated per line -----------------------------------------------------

it('takes the tax a line states for each of its tax codes, returns it, and keeps it through a read then update', function (string $kind) {
    [$path, $header] = $this->documents[$kind];

    $created = $this->postJson($path, [...$header, 'lines' => [
        ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 501, 'secondary_tax_override_cents' => 699],
        ['description' => 'Mug', 'quantity' => '3', 'unit_price_cents' => 1999, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id],
    ]], $this->h)->assertCreated()
        ->assertJsonPath('data.prices_include_tax', false)
        ->assertJsonPath('data.lines.0.tax_override_cents', 501)
        ->assertJsonPath('data.lines.0.secondary_tax_override_cents', 699)
        ->assertJsonPath('data.lines.0.line_tax_cents', 501)
        ->assertJsonPath('data.lines.0.secondary_tax_cents', 699)
        ->assertJsonPath('data.lines.0.line_total_cents', 11200)
        // The second line states nothing: 5% of 59.97.
        ->assertJsonPath('data.lines.1.tax_override_cents', null)
        ->assertJsonPath('data.lines.1.secondary_tax_override_cents', null)
        ->assertJsonPath('data.lines.1.line_tax_cents', 300)
        ->assertJsonPath('data.subtotal_cents', 15997)
        ->assertJsonPath('data.tax_cents', 1500)
        ->assertJsonPath('data.total_cents', 17497)
        ->json('data');

    $read = $this->getJson("{$path}/{$created['id']}", $this->h)->assertOk()->json('data');

    // Sent back exactly as read: nothing moves, and it is reposted in place.
    $sentBack = $this->patchJson("{$path}/{$read['id']}", $read, $this->h)->assertOk()->json('data');

    expect(($this->comparable)($sentBack))->toBe(($this->comparable)($read))
        ->and($sentBack['lines'][0]['tax_override_cents'])->toBe(501);

    // A client that doesn't know the fields sends the line without them, and
    // the tax is worked out from the rates again: 5.00 and 7.00.
    $body = $read;
    $body['lines'] = array_map(fn (array $line): array => collect($line)->except(['tax_override_cents', 'secondary_tax_override_cents'])->all(), $read['lines']);

    $this->patchJson("{$path}/{$read['id']}", $body, $this->h)->assertOk()
        ->assertJsonPath('data.lines.0.tax_override_cents', null)
        ->assertJsonPath('data.lines.0.line_tax_cents', 500)
        ->assertJsonPath('data.lines.0.secondary_tax_cents', 700)
        ->assertJsonPath('data.total_cents', 17497);
})->with('documents that post tax');

it('posts an invoice at the tax its lines state', function () {
    $id = $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-03-10',
        'lines' => [
            ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 501, 'secondary_tax_override_cents' => 699],
            ['description' => 'Coupon', 'quantity' => '1', 'unit_price_cents' => -1000, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => -51],
        ],
    ], $this->h)->assertCreated()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.total_cents', 10149)
        ->json('data.id');

    expect(($this->journal)(Invoice::class, $id))->toBe([
        ['1100', 10149, 0],
        ['4000', 0, 9000],
        ['2200', 0, 450],
        ['2210', 0, 699],
    ]);

    // Posting it again (a repost) reads the same stored tax.
    $this->postJson("/api/v1/invoices/{$id}/post", [], $this->h)->assertOk()->assertJsonPath('data.total_cents', 10149);

    expect(($this->journal)(Invoice::class, $id))->toBe([
        ['1100', 10149, 0],
        ['4000', 0, 9000],
        ['2200', 0, 450],
        ['2210', 0, 699],
    ]);
});

it('refuses a stated tax that has no tax code, the wrong sign, or is out of range', function (string $kind) {
    [$path, $header, $model] = $this->documents[$kind];
    $line = ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'account_id' => $this->sales->id];

    $this->postJson($path, [...$header, 'lines' => [[...$line, 'tax_override_cents' => 500]]], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.tax_override_cents' => 'A tax amount needs its tax code on the same line: without one there is no tax agency to post it to.']);

    $this->postJson($path, [...$header, 'lines' => [[...$line, 'tax_code_id' => $this->gst->id, 'secondary_tax_override_cents' => 700]]], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.secondary_tax_override_cents']);

    $this->postJson($path, [...$header, 'lines' => [[...$line, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => -500]]], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.tax_override_cents' => 'This line\'s amount is positive, so its tax can\'t be negative.']);

    // A Subtotal line has no tax code of its own, whatever is sent with it.
    $this->postJson($path, [...$header, 'lines' => [[...$line, 'tax_code_id' => $this->gst->id], ['item_id' => $this->subtotalItem->id, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 0]]], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.1.tax_override_cents']);

    $this->postJson($path, [...$header, 'lines' => [[...$line, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 1_000_000_000_000, 'secondary_tax_override_cents' => 'five']]], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.tax_override_cents', 'lines.0.secondary_tax_override_cents']);

    expect($model::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);
})->with('documents that post tax');

// ---- prices that include tax ---------------------------------------------------

it('records a sale priced with tax included, and keeps the setting through a read then update', function (string $kind) {
    [$path, $header] = $this->documents[$kind];

    $created = $this->postJson($path, [...$header, 'prices_include_tax' => true, 'lines' => [
        // 3 × 10.00 including 20%: 30.00, of which 5.00 is tax.
        ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'account_id' => $this->sales->id, 'tax_code_id' => $this->vat->id],
        // Two taxes, and the shop's own figure for the first.
        ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 11200, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 501],
        ['item_id' => $this->subtotalItem->id],
    ]], $this->h)->assertCreated()
        ->assertJsonPath('data.prices_include_tax', true)
        // The price and the printed amount are gross; the net is what posts.
        ->assertJsonPath('data.lines.0.unit_price_cents', 1000)
        ->assertJsonPath('data.lines.0.amount_cents', 3000)
        ->assertJsonPath('data.lines.0.line_subtotal_cents', 2500)
        ->assertJsonPath('data.lines.0.line_tax_cents', 500)
        ->assertJsonPath('data.lines.0.line_total_cents', 3000)
        ->assertJsonPath('data.lines.1.amount_cents', 11200)
        ->assertJsonPath('data.lines.1.line_subtotal_cents', 9999)
        ->assertJsonPath('data.lines.1.line_tax_cents', 501)
        ->assertJsonPath('data.lines.1.secondary_tax_cents', 700)
        // A Subtotal adds up the gross amounts above it.
        ->assertJsonPath('data.lines.2.amount_cents', 14200)
        ->assertJsonPath('data.subtotal_cents', 12499)
        ->assertJsonPath('data.tax_cents', 1701)
        ->assertJsonPath('data.total_cents', 14200)
        ->json('data');

    $read = $this->getJson("{$path}/{$created['id']}", $this->h)->assertOk()->json('data');
    $body = ($this->sendable)($read);
    $sentBack = $this->patchJson("{$path}/{$read['id']}", $body, $this->h)->assertOk()->json('data');

    expect(($this->comparable)($sentBack))->toBe(($this->comparable)($read));

    // A client that predates the field leaves it out: the document keeps it,
    // and with it every amount.
    $withoutFlag = collect($body)->except('prices_include_tax')->all();

    $this->patchJson("{$path}/{$read['id']}", $withoutFlag, $this->h)->assertOk()
        ->assertJsonPath('data.prices_include_tax', true)
        ->assertJsonPath('data.total_cents', 14200);

    $this->patchJson("{$path}/{$read['id']}", [...$withoutFlag, 'prices_include_tax' => null], $this->h)->assertOk()
        ->assertJsonPath('data.prices_include_tax', true)
        ->assertJsonPath('data.total_cents', 14200);

    // Turned off, the same prices are net and tax goes on top; the stated tax stays.
    $this->patchJson("{$path}/{$read['id']}", [...$body, 'prices_include_tax' => false], $this->h)->assertOk()
        ->assertJsonPath('data.prices_include_tax', false)
        ->assertJsonPath('data.lines.0.amount_cents', 3000)
        ->assertJsonPath('data.lines.0.line_total_cents', 3600)
        ->assertJsonPath('data.lines.1.line_tax_cents', 501)
        ->assertJsonPath('data.lines.2.amount_cents', 14200)
        ->assertJsonPath('data.total_cents', 16085);
})->with('documents that post tax');

it('posts a tax-inclusive sales receipt: the money received is the prices added up', function () {
    $id = $this->postJson('/api/v1/sales-receipts', [
        'receipt_date' => '2026-03-11',
        'deposit_to_account_id' => $this->undeposited->id,
        'reference' => 'ch_inclusive',
        'prices_include_tax' => true,
        'lines' => [
            ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 999, 'account_id' => $this->sales->id, 'tax_code_id' => $this->vat->id],
            ['description' => 'Mug', 'quantity' => '2', 'unit_price_cents' => 1499, 'line_discount_cents' => 300, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id],
        ],
    ], $this->h)->assertCreated()
        ->assertJsonPath('data.status', 'posted')
        // 29.97 + (29.98 − 3.00).
        ->assertJsonPath('data.total_cents', 5695)
        ->assertJsonPath('data.lines.0.line_subtotal_cents', 2498)
        ->assertJsonPath('data.lines.0.line_tax_cents', 499)
        ->assertJsonPath('data.lines.1.line_discount_cents', 300)
        ->assertJsonPath('data.lines.1.line_discount_pct', null)
        ->assertJsonPath('data.lines.1.amount_cents', 2698)
        ->assertJsonPath('data.lines.1.line_subtotal_cents', 2409)
        ->json('data.id');

    expect(($this->journal)(SalesReceipt::class, $id))->toBe([
        ['1200', 5695, 0],
        ['4000', 0, 4907],
        ['2210', 0, 668],
        ['2200', 0, 120],
    ]);
});

it('takes an invoice\'s own discount off the gross amounts when prices include tax', function () {
    $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-03-10',
        'prices_include_tax' => true,
        'document_discount_pct' => '10',
        'lines' => [['description' => 'Tea', 'quantity' => '4', 'unit_price_cents' => 3000, 'account_id' => $this->sales->id, 'tax_code_id' => $this->vat->id]],
    ], $this->h)->assertCreated()
        ->assertJsonPath('data.subtotal_cents', 10000)
        ->assertJsonPath('data.tax_cents', 2000)
        // 10% of the 120.00 the customer was shown.
        ->assertJsonPath('data.document_discount_cents', 1200)
        ->assertJsonPath('data.total_cents', 10800);
});

it('refuses a prices_include_tax that is not a boolean', function (string $kind) {
    [$path, $header] = $this->documents[$kind];

    $this->postJson($path, [...$header, 'prices_include_tax' => 'yes', 'lines' => [['description' => 'Tea', 'quantity' => '1', 'unit_price_cents' => 1000, 'account_id' => $this->sales->id]]], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['prices_include_tax']);
})->with('documents that post tax');

// ---- a discount that is an amount ----------------------------------------------

it('takes a line discount as an amount, returns it, and keeps it through a read then update', function (string $kind) {
    [$path, $header, $model] = $this->documents[$kind];

    $created = $this->postJson($path, [...$header, 'lines' => [
        // A 12.34 coupon on this line: no percentage gives that to the cent.
        ['description' => 'Kettle', 'quantity' => '3', 'unit_price_cents' => 1999, 'line_discount_cents' => 1234, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id],
        // Both sent: the percentage is what is used.
        ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 8000, 'line_discount_cents' => 1, 'line_discount_pct' => '25', 'account_id' => $this->sales->id],
    ]], $this->h)->assertCreated()
        ->assertJsonPath('data.lines.0.line_discount_cents', 1234)
        ->assertJsonPath('data.lines.0.line_discount_pct', null)
        ->assertJsonPath('data.lines.0.line_subtotal_cents', 4763)
        ->assertJsonPath('data.lines.0.line_tax_cents', 238)
        ->assertJsonPath('data.lines.1.line_discount_cents', 2000)
        ->assertJsonPath('data.lines.1.line_discount_pct', '25.0000')
        ->assertJsonPath('data.total_cents', 11001)
        ->json('data');

    $read = $this->getJson("{$path}/{$created['id']}", $this->h)->assertOk()->json('data');
    $sentBack = $this->patchJson("{$path}/{$read['id']}", $read, $this->h)->assertOk()->json('data');

    expect(($this->comparable)($sentBack))->toBe(($this->comparable)($read))
        ->and($sentBack['lines'][0]['line_discount_cents'])->toBe(1234)
        ->and($sentBack['total_cents'])->toBe(11001);

    // The discount is in the entry it posted: income is net of it.
    $income = collect(($this->journal)($model, $read['id']))->firstWhere(0, '4000');

    expect($income[1] + $income[2])->toBe(10763);
})->with('documents that post tax');

it('still refuses an amount discount on a sales order, whose form cannot keep one', function () {
    $this->postJson('/api/v1/sales-orders', [
        'contact_id' => $this->customer->id,
        'order_date' => '2026-03-10',
        'lines' => [['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 2500, 'line_discount_cents' => 250, 'account_id' => $this->sales->id]],
    ], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.line_discount_cents' => 'A line\'s discount is a percentage: send line_discount_pct. For a fixed amount off, add a Discount item line.']);
});

// ---- the order an online shop sends ---------------------------------------------

it('records an online order to the cent: a coupon, two taxes as charged and tax-inclusive prices', function () {
    // The order, as the shop charged it: 2 mugs at 14.99 less a 3.00 coupon,
    // and 8.50 shipping, all including GST 5% and PST 7%. The shop's own tax
    // lines: 1.20 + 1.69 on the mugs, 0.38 + 0.53 on shipping.
    $this->postJson('/api/v1/sales-receipts', [
        'sales_receipt_no' => 'WEB-2001',
        'receipt_date' => '2026-03-11',
        'deposit_to_account_id' => $this->undeposited->id,
        'reference' => 'ch_3QXk2eLkdIwHu7ix',
        'prices_include_tax' => true,
        'lines' => [
            ['description' => 'Ceramic mug', 'quantity' => '2', 'unit_price_cents' => 1499, 'line_discount_cents' => 300, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 120, 'secondary_tax_override_cents' => 169],
            ['description' => 'Shipping', 'quantity' => '1', 'unit_price_cents' => 850, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 38, 'secondary_tax_override_cents' => 53],
        ],
    ], $this->h)->assertCreated()
        // What the card was charged: (29.98 − 3.00) + 8.50.
        ->assertJsonPath('data.total_cents', 3548)
        ->assertJsonPath('data.tax_cents', 380)
        ->assertJsonPath('data.subtotal_cents', 3168)
        ->assertJsonPath('data.lines.0.line_total_cents', 2698)
        ->assertJsonPath('data.lines.0.line_subtotal_cents', 2409)
        ->assertJsonPath('data.lines.1.line_total_cents', 850)
        ->assertJsonPath('data.lines.1.line_subtotal_cents', 759);
});

it('says in the invoice-lines search when a line\'s price includes tax', function () {
    foreach ([true, false] as $inclusive) {
        $this->postJson('/api/v1/invoices', [
            'contact_id' => $this->customer->id,
            'invoice_date' => '2026-03-10',
            'prices_include_tax' => $inclusive,
            'lines' => [['description' => 'Loose tea', 'quantity' => '3', 'unit_price_cents' => 1050, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id]],
        ], $this->h)->assertCreated();
    }

    $matches = $this->getJson('/api/v1/invoice-lines?description=loose+tea', $this->h)->assertOk()->json('data');

    // Newest invoice first: the one with tax on top, then the inclusive one,
    // whose 10.50 price is gross and whose amount before tax is 30.00.
    expect(array_map(fn (array $match): array => [$match['invoice']['prices_include_tax'], $match['unit_price_cents'], $match['line_subtotal_cents']], $matches))
        ->toBe([[false, 1050, 3150], [true, 1050, 3000]]);
});
