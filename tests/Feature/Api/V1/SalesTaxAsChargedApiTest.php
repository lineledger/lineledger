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
use App\Support\Api\ProblemType;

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
    $this->postJson($path, [...$header, 'lines' => [[...$line, 'tax_code_id' => $this->gst->id], ['item_id' => $this->subtotalItem->id, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 25]]], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.1.tax_override_cents']);

    $this->postJson($path, [...$header, 'lines' => [[...$line, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 1_000_000_000_000, 'secondary_tax_override_cents' => 'five']]], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.tax_override_cents', 'lines.0.secondary_tax_override_cents']);

    expect($model::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);
})->with('documents that post tax');

it('takes a stated tax of zero on a line with no tax code as nothing stated', function (string $kind) {
    [$path, $header] = $this->documents[$kind];

    // A connector that always sends the shop's per-line tax: 0 for an untaxed
    // line, and 0 for the second tax of a line that has only one.
    $created = $this->postJson($path, [...$header, 'lines' => [
        ['description' => 'Gift card', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->sales->id, 'tax_override_cents' => 0, 'secondary_tax_override_cents' => 0],
        ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 501, 'secondary_tax_override_cents' => 0],
        ['item_id' => $this->subtotalItem->id, 'tax_override_cents' => 0, 'secondary_tax_override_cents' => 0],
    ]], $this->h)->assertCreated()
        ->assertJsonPath('data.lines.0.tax_override_cents', null)
        ->assertJsonPath('data.lines.0.secondary_tax_override_cents', null)
        ->assertJsonPath('data.lines.0.line_total_cents', 5000)
        ->assertJsonPath('data.lines.1.tax_override_cents', 501)
        ->assertJsonPath('data.lines.1.secondary_tax_override_cents', null)
        ->assertJsonPath('data.lines.2.tax_override_cents', null)
        ->assertJsonPath('data.total_cents', 15501)
        ->json('data');

    // Against a tax code, zero is a stated tax: the shop charged none on this line.
    $this->postJson($path, [...$header, 'lines' => [
        ['description' => 'Book', 'quantity' => '1', 'unit_price_cents' => 2000, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 0],
    ]], $this->h)->assertCreated()
        ->assertJsonPath('data.lines.0.tax_override_cents', 0)
        ->assertJsonPath('data.lines.0.line_tax_cents', 0)
        ->assertJsonPath('data.total_cents', 2000);

    // And the first document goes back as it was read.
    $read = $this->getJson("{$path}/{$created['id']}", $this->h)->assertOk()->json('data');
    $sentBack = $this->patchJson("{$path}/{$read['id']}", $read, $this->h)->assertOk()->json('data');

    expect(($this->comparable)($sentBack))->toBe(($this->comparable)($read));
})->with('documents that post tax');

it('refuses a stated tax on a tax code that has no tax agency', function (string $kind) {
    [$path, $header, $model] = $this->documents[$kind];

    app()->instance('current_company', $this->company);
    $noAgency = TaxCode::create(['code' => 'WOO', 'name' => 'Shop tax', 'rate_basis_points' => 0, 'agency_id' => null, 'applies_to' => TaxAppliesTo::Both, 'is_recoverable' => true, 'is_active' => true]);
    app()->forgetInstance('current_company');

    $line = ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 10000, 'account_id' => $this->sales->id];

    // With no agency there is no payable account: the 5.00 would have posted to income.
    $this->postJson($path, [...$header, 'lines' => [[...$line, 'tax_code_id' => $noAgency->id, 'tax_override_cents' => 500]]], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.tax_override_cents' => 'Tax code WOO has no tax agency, so a tax amount on it has nowhere to post. Give the tax code a tax agency first.']);

    $this->postJson($path, [...$header, 'lines' => [[...$line, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $noAgency->id, 'secondary_tax_override_cents' => 700]]], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.secondary_tax_override_cents']);

    expect($model::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);

    // A stated zero posts nothing, so it is fine.
    $this->postJson($path, [...$header, 'lines' => [[...$line, 'tax_code_id' => $noAgency->id, 'tax_override_cents' => 0]]], $this->h)
        ->assertCreated()
        ->assertJsonPath('data.tax_cents', 0)
        ->assertJsonPath('data.total_cents', 10000);
})->with('documents that post tax');

it('refuses to post computed tax on a tax code that has no tax agency, and posts it once the code has one', function (string $kind) {
    [$path, $header, $model] = $this->documents[$kind];

    // As an older release let one be saved.
    app()->instance('current_company', $this->company);
    $noAgency = TaxCode::create(['code' => 'LEVY', 'name' => 'Local levy', 'rate_basis_points' => 300, 'agency_id' => null, 'applies_to' => TaxAppliesTo::Both, 'is_recoverable' => true, 'is_active' => true]);
    app()->forgetInstance('current_company');

    $body = [...$header, 'lines' => [['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 10000, 'account_id' => $this->sales->id, 'tax_code_id' => $noAgency->id]]];
    $message = 'Tax code LEVY has no tax agency, so the tax on this document has nowhere to post. Choose its agency in Settings → Lists → Tax codes, then try again.';

    assertApiProblem($this->postJson($path, $body, $this->h), ProblemType::PostingRejected, 422, $message);
    expect($model::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);

    // A draft posts nothing, so it can wait for the agency.
    $id = $this->postJson($path, [...$body, 'post' => false], $this->h)->assertCreated()->json('data.id');
    assertApiProblem($this->postJson("{$path}/{$id}/post", [], $this->h), ProblemType::PostingRejected, 422, $message);

    $this->patchJson("/api/v1/tax-codes/{$noAgency->id}", ['code' => 'LEVY', 'name' => 'Local levy', 'rate_basis_points' => 300, 'applies_to' => 'both', 'agency_id' => $this->pst->agency_id], $this->h)->assertOk();
    $this->postJson("{$path}/{$id}/post", [], $this->h)->assertOk();

    expect(collect(($this->journal)($model, $id))->map(fn (array $leg): array => [$leg[0], $leg[1] + $leg[2]])->all())
        ->toContain(['4000', 10000], ['2210', 300]);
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

    // Sent back exactly as read, the Subtotal line's null account_id included.
    $read = $this->getJson("{$path}/{$created['id']}", $this->h)->assertOk()->json('data');
    $sentBack = $this->patchJson("{$path}/{$read['id']}", $read, $this->h)->assertOk()->json('data');

    expect(($this->comparable)($sentBack))->toBe(($this->comparable)($read));

    // A client that predates the field leaves it out: the document keeps it,
    // and with it every amount.
    $withoutFlag = collect($read)->except('prices_include_tax')->all();

    $this->patchJson("{$path}/{$read['id']}", $withoutFlag, $this->h)->assertOk()
        ->assertJsonPath('data.prices_include_tax', true)
        ->assertJsonPath('data.total_cents', 14200);

    $this->patchJson("{$path}/{$read['id']}", [...$withoutFlag, 'prices_include_tax' => null], $this->h)->assertOk()
        ->assertJsonPath('data.prices_include_tax', true)
        ->assertJsonPath('data.total_cents', 14200);

    // Turned off, the same prices are net and tax goes on top; the stated tax stays.
    $this->patchJson("{$path}/{$read['id']}", [...$read, 'prices_include_tax' => false], $this->h)->assertOk()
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
        // 10% of the 120.00 the customer was shown, 12.00, is 10.00 and its tax.
        ->assertJsonPath('data.tax_cents', 1800)
        ->assertJsonPath('data.document_discount_cents', 1000)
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

it('records a sales receipt at the same amounts through POST /batch as sent alone', function () {
    $order = [
        'receipt_date' => '2026-03-11',
        'deposit_to_account_id' => $this->undeposited->id,
        'reference' => 'ch_batched',
        'prices_include_tax' => true,
        'lines' => [
            ['description' => 'Ceramic mug', 'quantity' => '2', 'unit_price_cents' => 1499, 'line_discount_cents' => 300, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 121, 'secondary_tax_override_cents' => 168],
            ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 999, 'account_id' => $this->sales->id, 'tax_code_id' => $this->vat->id],
        ],
    ];

    // The same lines with neither the setting nor a stated tax, on both sides
    // of it in the batch: an operation may not pick either up from another.
    $plain = ['prices_include_tax' => false, 'lines' => array_map(fn (array $line): array => collect($line)->except(['tax_override_cents', 'secondary_tax_override_cents'])->all(), $order['lines'])] + $order;

    $alone = $this->postJson('/api/v1/sales-receipts', $order, $this->h)->assertCreated()->json('data');
    $plainAlone = $this->postJson('/api/v1/sales-receipts', $plain, $this->h)->assertCreated()->json('data');

    $operation = fn (array $body): array => ['method' => 'POST', 'path' => '/sales-receipts', 'body' => $body];
    $batch = $this->postJson('/api/v1/batch', ['operations' => [$operation($plain), $operation($order), $operation($plain)]], $this->h)
        ->assertOk()
        ->assertJsonPath('data.*.status', [201, 201, 201])
        ->json('data.*.body.data');

    // Everything but what belongs to one document: its id, number, entry and times.
    $amounts = fn (array $document): array => collect(($this->comparable)($document))->except(['id', 'sales_receipt_no', 'journal_entry_id', 'created_at', 'posted_at'])->all();

    expect($amounts($batch[1]))->toBe($amounts($alone))
        ->and($amounts($batch[0]))->toBe($amounts($plainAlone))
        ->and($amounts($batch[2]))->toBe($amounts($plainAlone))
        // The prices added up, 26.98 + 29.97, with the mugs' tax as stated and
        // the tea's taken out of its price.
        ->and($batch[1]['total_cents'])->toBe(5695)
        ->and(array_column($batch[1]['lines'], 'line_tax_cents'))->toBe([121, 499])
        ->and(array_column($batch[1]['lines'], 'secondary_tax_cents'))->toBe([168, 0])
        // Plain prices, tax on top: more than the shop charged.
        ->and($batch[0]['total_cents'])->toBeGreaterThan(5695);

    // And it posts the same entry, leg for leg.
    $journal = fn (array $document): array => ($this->journal)(SalesReceipt::class, $document['id']);

    expect($journal($batch[1]))->toBe($journal($alone))
        ->and($journal($alone))->toBe([
            ['1200', 5695, 0],
            ['4000', 0, 4907],
            ['2200', 0, 121],
            ['2210', 0, 667],
        ])
        ->and($journal($batch[0]))->toBe($journal($plainAlone))
        ->and($journal($batch[2]))->toBe($journal($plainAlone));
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

// ---- a sales receipt a deposit holds ---------------------------------------------

it('refuses a stated tax, an amount discount or the inclusive setting on a held sales receipt when it changes the total', function () {
    // 100.00 + 5% on top = 105.00 into Undeposited Funds, then onto a deposit.
    $body = [
        'receipt_date' => '2026-03-11',
        'deposit_to_account_id' => $this->undeposited->id,
        'lines' => [['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id]],
    ];
    $sale = $this->postJson('/api/v1/sales-receipts', $body, $this->h)->assertCreated()->assertJsonPath('data.total_cents', 10500)->json('data');

    app()->instance('current_company', $this->company);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    $deposit = $this->postJson('/api/v1/deposits', ['bank_account_id' => $bank->id, 'deposit_date' => '2026-03-12', 'lines' => [['sales_receipt_id' => $sale['id']]]], $this->h)
        ->assertCreated()->json('data');

    $reason = "This sales receipt is on deposit {$deposit['deposit_no']}, so its total and the account it was received into can't change. Remove it from the deposit, or delete the deposit, first.";
    $line = $body['lines'][0];

    // Each of these would leave the deposit banking 105.00 for a receipt of another size.
    foreach ([
        'a stated tax, 105.01' => [...$body, 'lines' => [[...$line, 'tax_override_cents' => 501]]],
        'an amount discount, 101.85' => [...$body, 'lines' => [[...$line, 'line_discount_cents' => 300]]],
        'prices that include tax, 100.00' => [...$body, 'prices_include_tax' => true],
    ] as $change) {
        assertApiProblem($this->putJson("/api/v1/sales-receipts/{$sale['id']}", $change, $this->h), ProblemType::PostingRejected, 422, $reason);
    }

    // Nothing was written by the refused requests.
    $this->getJson("/api/v1/sales-receipts/{$sale['id']}", $this->h)->assertOk()
        ->assertJsonPath('data.total_cents', 10500)
        ->assertJsonPath('data.prices_include_tax', false)
        ->assertJsonPath('data.deposit_id', $deposit['id'])
        ->assertJsonPath('data.lines.0.tax_override_cents', null)
        ->assertJsonPath('data.lines.0.line_discount_cents', 0)
        ->assertJsonPath('data.lines.0.line_tax_cents', 500);

    // A stated tax equal to the computed one changes nothing the deposit banked.
    $this->putJson("/api/v1/sales-receipts/{$sale['id']}", [...$body, 'lines' => [[...$line, 'tax_override_cents' => 500]]], $this->h)->assertOk()
        ->assertJsonPath('data.total_cents', 10500)
        ->assertJsonPath('data.lines.0.tax_override_cents', 500);
});

it('takes those changes on a held sales receipt when the total stays what the deposit banked', function () {
    app()->instance('current_company', $this->company);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    // Prices include tax: 3 × 10.00 with 20% inside it, and a 100.00 kettle with 25.00 off, untaxed.
    $body = [
        'receipt_date' => '2026-03-11',
        'deposit_to_account_id' => $this->undeposited->id,
        'prices_include_tax' => true,
        'lines' => [
            ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 1000, 'account_id' => $this->sales->id, 'tax_code_id' => $this->vat->id],
            ['description' => 'Kettle', 'quantity' => '1', 'unit_price_cents' => 10000, 'line_discount_cents' => 2500, 'account_id' => $this->sales->id],
        ],
    ];
    $sale = $this->postJson('/api/v1/sales-receipts', $body, $this->h)->assertCreated()->assertJsonPath('data.total_cents', 10500)->json('data');
    $deposit = $this->postJson('/api/v1/deposits', ['bank_account_id' => $bank->id, 'deposit_date' => '2026-03-12', 'lines' => [['sales_receipt_id' => $sale['id']]]], $this->h)
        ->assertCreated()->json('data');

    // A stated tax on a gross price moves a cent between income and tax, not the total.
    $stated = $body;
    $stated['lines'][0]['tax_override_cents'] = 499;

    $this->putJson("/api/v1/sales-receipts/{$sale['id']}", $stated, $this->h)->assertOk()
        ->assertJsonPath('data.total_cents', 10500)
        ->assertJsonPath('data.deposit_id', $deposit['id'])
        ->assertJsonPath('data.lines.0.line_tax_cents', 499)
        ->assertJsonPath('data.lines.0.line_subtotal_cents', 2501);

    // The amount discount swapped for the percentage that comes to the same 25.00.
    $percentage = $stated;
    unset($percentage['lines'][1]['line_discount_cents']);
    $percentage['lines'][1]['line_discount_pct'] = '25';

    $this->putJson("/api/v1/sales-receipts/{$sale['id']}", $percentage, $this->h)->assertOk()
        ->assertJsonPath('data.total_cents', 10500)
        ->assertJsonPath('data.lines.1.line_discount_pct', '25.0000')
        ->assertJsonPath('data.lines.1.line_discount_cents', 2500);

    // The entry it reposted still puts 105.00 into Undeposited Funds for the deposit to clear.
    expect(($this->journal)(SalesReceipt::class, $sale['id'])[0])->toBe(['1200', 10500, 0]);

    // Turning the setting off puts 6.00 of tax on top of the tea: refused.
    assertApiProblem(
        $this->putJson("/api/v1/sales-receipts/{$sale['id']}", [...$percentage, 'prices_include_tax' => false], $this->h),
        ProblemType::PostingRejected,
        422,
        "This sales receipt is on deposit {$deposit['deposit_no']}, so its total and the account it was received into can't change. Remove it from the deposit, or delete the deposit, first.",
    );

    // On a receipt with no taxed line the setting changes no amount, so it may change.
    $untaxed = [
        'receipt_date' => '2026-03-11',
        'deposit_to_account_id' => $this->undeposited->id,
        'lines' => [['description' => 'Shipping', 'quantity' => '1', 'unit_price_cents' => 850, 'account_id' => $this->sales->id]],
    ];
    $plain = $this->postJson('/api/v1/sales-receipts', $untaxed, $this->h)->assertCreated()->json('data');
    $this->postJson('/api/v1/deposits', ['bank_account_id' => $bank->id, 'deposit_date' => '2026-03-12', 'lines' => [['sales_receipt_id' => $plain['id']]]], $this->h)->assertCreated();

    $this->putJson("/api/v1/sales-receipts/{$plain['id']}", [...$untaxed, 'prices_include_tax' => true], $this->h)->assertOk()
        ->assertJsonPath('data.prices_include_tax', true)
        ->assertJsonPath('data.total_cents', 850);
});

// ---- the largest line -----------------------------------------------------------

it('splits the largest line the API takes exactly, and refuses one cent more as it does with tax on top', function (string $kind) {
    [$path, $header] = $this->documents[$kind];
    $line = ['description' => 'Largest', 'quantity' => '1', 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id];

    // 9,999,999,999.99 including 5% + 7%: the amount check passes it and the
    // split still adds back up to it.
    $created = $this->postJson($path, [...$header, 'post' => false, 'prices_include_tax' => true, 'lines' => [[...$line, 'unit_price_cents' => 999_999_999_999]]], $this->h)
        ->assertCreated()
        ->assertJsonPath('data.total_cents', 999_999_999_999)
        ->assertJsonPath('data.lines.0.line_total_cents', 999_999_999_999)
        ->assertJsonPath('data.lines.0.line_subtotal_cents', 892_857_142_856)
        ->assertJsonPath('data.lines.0.line_tax_cents', 44_642_857_143)
        ->assertJsonPath('data.lines.0.secondary_tax_cents', 62_500_000_000)
        ->json('data');

    expect($created['lines'][0]['line_subtotal_cents'] + $created['lines'][0]['line_tax_cents'] + $created['lines'][0]['secondary_tax_cents'])->toBe(999_999_999_999);

    // A stated tax can be as large as the largest line, and no larger.
    $this->postJson($path, [...$header, 'post' => false, 'prices_include_tax' => true, 'lines' => [[...$line, 'unit_price_cents' => 999_999_999_999, 'tax_override_cents' => 999_999_999_999, 'secondary_tax_override_cents' => 0]]], $this->h)
        ->assertCreated()
        ->assertJsonPath('data.lines.0.line_subtotal_cents', 0)
        ->assertJsonPath('data.lines.0.line_total_cents', 999_999_999_999);

    // Past the largest line, both ways of pricing are refused on the same field.
    foreach ([true, false] as $inclusive) {
        $this->postJson($path, [...$header, 'post' => false, 'prices_include_tax' => $inclusive, 'lines' => [[...$line, 'quantity' => '2', 'unit_price_cents' => 500_000_000_000]]], $this->h)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['lines.0.quantity' => 'The quantity times the unit price comes to more than 9,999,999,999.99, the most one line can be.']);
    }
})->with('documents that post tax');

it('holds an invoice\'s own discount to its limit on the gross amounts it is taken from', function () {
    // 25,000,000.00 including 20%: the discount is a percentage of that, and
    // its column holds at most 21,474,836.47.
    $body = fn (string $pct): array => [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-03-10',
        'post' => false,
        'prices_include_tax' => true,
        'document_discount_pct' => $pct,
        'lines' => [['description' => 'Fit-out', 'quantity' => '1', 'unit_price_cents' => 2_500_000_000, 'account_id' => $this->sales->id, 'tax_code_id' => $this->vat->id]],
    ];

    $this->postJson('/api/v1/invoices', $body('90'), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['document_discount_pct']);

    $this->postJson('/api/v1/invoices', $body('80'), $this->h)->assertCreated()
        ->assertJsonPath('data.subtotal_cents', 2_083_333_333)
        ->assertJsonPath('data.tax_cents', 83_333_333)
        ->assertJsonPath('data.document_discount_cents', 1_666_666_666)
        ->assertJsonPath('data.total_cents', 500_000_000);
});

it('reads a credit memo with Discount item lines and sends it back unchanged, whichever way its prices are meant', function (bool $pricesIncludeTax) {
    app()->instance('current_company', $this->company);
    $percentOff = Item::factory()->create(['name' => 'Promo', 'type' => ItemType::Discount, 'income_account_id' => $this->sales->id, 'default_rate_pct' => '10', 'default_price_cents' => 0]);
    $amountOff = Item::factory()->create(['name' => 'Voucher', 'type' => ItemType::Discount, 'income_account_id' => $this->sales->id, 'default_rate_pct' => null, 'default_price_cents' => 150]);
    app()->forgetInstance('current_company');

    $created = $this->postJson('/api/v1/credit-memos', [
        'contact_id' => $this->customer->id,
        'credit_memo_date' => '2026-03-12',
        'prices_include_tax' => $pricesIncludeTax,
        'lines' => [
            ['description' => 'Mug', 'quantity' => '2', 'unit_price_cents' => 1499, 'line_discount_cents' => 300, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 121, 'secondary_tax_override_cents' => 168],
            ['description' => 'Tea', 'quantity' => '3', 'unit_price_cents' => 999, 'account_id' => $this->sales->id, 'tax_code_id' => $this->vat->id],
            ['item_id' => $this->subtotalItem->id],
            // 10% of the subtotal above, with the tax the shop took back on it.
            ['item_id' => $percentOff->id, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => -26],
            // A fixed 1.50 off, from the item's default amount.
            ['item_id' => $amountOff->id, 'tax_code_id' => $this->gst->id],
        ],
    ], $this->h)->assertCreated()
        ->assertJsonPath('data.prices_include_tax', $pricesIncludeTax)
        ->assertJsonPath('data.lines.3.line_type', 'discount')
        ->assertJsonPath('data.lines.3.rate_pct', '10.0000')
        ->assertJsonPath('data.lines.3.tax_override_cents', -26)
        ->assertJsonPath('data.lines.4.unit_price_cents', -150)
        ->json('data');

    // A Discount line comes back with a negative price and a Subtotal with a
    // null account; both go back exactly as read.
    $read = $this->getJson("/api/v1/credit-memos/{$created['id']}", $this->h)->assertOk()->json('data');

    expect($read['lines'][3]['unit_price_cents'])->toBeLessThan(0)
        ->and($read['lines'][2]['account_id'])->toBeNull();

    $sentBack = $this->putJson("/api/v1/credit-memos/{$read['id']}", $read, $this->h)->assertOk()->json('data');

    expect(($this->comparable)($sentBack))->toBe(($this->comparable)($read))
        ->and($sentBack['total_cents'])->toBe($created['total_cents']);

    // And a second time, from what the first update returned.
    $again = $this->putJson("/api/v1/credit-memos/{$read['id']}", $sentBack, $this->h)->assertOk()->json('data');

    expect(($this->comparable)($again))->toBe(($this->comparable)($read));
})->with(['prices that include tax' => [true], 'tax on top' => [false]]);

// ---- a copy over the API ----------------------------------------------------------

it('takes a copied Discount item line with its negative price on a credit memo, but not a negative price on a plain line', function () {
    app()->instance('current_company', $this->company);
    $discount = Item::factory()->create(['name' => 'Promo', 'type' => ItemType::Discount, 'income_account_id' => $this->sales->id, 'default_rate_pct' => '10', 'default_price_cents' => 0]);
    app()->forgetInstance('current_company');

    $receipt = $this->postJson('/api/v1/sales-receipts', [
        'receipt_date' => '2026-03-11',
        'deposit_to_account_id' => $this->undeposited->id,
        'prices_include_tax' => true,
        'lines' => [
            ['description' => 'Mug', 'quantity' => '2', 'unit_price_cents' => 1499, 'line_discount_cents' => 300, 'account_id' => $this->sales->id, 'tax_code_id' => $this->gst->id, 'secondary_tax_code_id' => $this->pst->id, 'tax_override_cents' => 121, 'secondary_tax_override_cents' => 168],
            ['item_id' => $discount->id, 'tax_code_id' => $this->gst->id],
        ],
    ], $this->h)->assertCreated()->json('data');

    // The receipt's lines as read (a percentage Discount comes back with the
    // negative amount it worked out to), sent as a credit memo.
    $lines = array_map(fn (array $line): array => collect($line)->except(['id', 'fund_id'])->all(), $receipt['lines']);

    $this->postJson('/api/v1/credit-memos', ['contact_id' => $this->customer->id, 'credit_memo_date' => '2026-03-12', 'prices_include_tax' => true, 'lines' => $lines], $this->h)
        ->assertCreated()
        ->assertJsonPath('data.total_cents', $receipt['total_cents'])
        ->assertJsonPath('data.tax_cents', $receipt['tax_cents'])
        ->assertJsonPath('data.subtotal_cents', $receipt['subtotal_cents'])
        ->assertJsonPath('data.lines.0.tax_override_cents', 121)
        ->assertJsonPath('data.lines.1.unit_price_cents', $receipt['lines'][1]['unit_price_cents']);

    // A coupon or gift card kept as its own negative-price line on a receipt
    // has no credit memo equivalent over the API: the price rule refuses it.
    $this->postJson('/api/v1/credit-memos', [
        'contact_id' => $this->customer->id,
        'credit_memo_date' => '2026-03-12',
        'lines' => [
            ['description' => 'Mug', 'quantity' => '2', 'unit_price_cents' => 1499, 'account_id' => $this->sales->id],
            ['description' => 'Gift card redeemed', 'quantity' => '1', 'unit_price_cents' => -500, 'account_id' => $this->sales->id],
        ],
    ], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.1.unit_price_cents']);
});
