<?php

use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Enums\FundType;
use App\Enums\ItemType;
use App\Enums\PermissionAction;
use App\Enums\SalesReceiptStatus;
use App\Enums\StockAdjustmentReason;
use App\Models\Account;
use App\Models\Classification;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\DeletedTransaction;
use App\Models\Fund;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\SalesReceipt;
use App\Models\StockAdjustment;
use App\Models\TaxCode;
use App\Services\EditLocks\EditLockManager;
use App\Services\Posting\StockAdjustmentPoster;
use App\Support\Access\Grant;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Support\Carbon;

/*
 * /api/v1/sales-receipts: a sale paid on the spot, with no invoice and no
 * receivable (an online order, a counter sale). Not /receipts, which are
 * payments against invoices.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->gst = TaxCode::query()->where('code', 'GST')->firstOrFail();
    $this->method = PaymentMethod::query()->orderBy('id')->firstOrFail();
    app()->forgetInstance('current_company');
});

afterEach(function () {
    Carbon::setTestNow();
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * A one-line, tax-free $50.00 sales receipt into Undeposited Funds.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function apiSalesReceiptBody(array $overrides = []): array
{
    return array_merge([
        'receipt_date' => '2026-05-20',
        'deposit_to_account_id' => test()->uf->id,
        'lines' => [[
            'description' => 'Ceramic mug',
            'quantity' => '1',
            'unit_price_cents' => 5000,
            'account_id' => test()->income->id,
        ]],
    ], $overrides);
}

function apiSalesReceiptModel(int $id): SalesReceipt
{
    return SalesReceipt::withoutGlobalScopes()->findOrFail($id);
}

// ---- create ------------------------------------------------------------------

it('creates and posts a sales receipt: money in, income and tax out, no receivable', function () {
    $response = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody([
        'contact_id' => $this->customer->id,
        'payment_method_id' => $this->method->id,
        'reference' => 'ch_3QXk2eLkdIwHu7ix',
        'memo' => 'Online order #1042',
        'lines' => [[
            'description' => 'Ceramic mug',
            'quantity' => '2',
            'unit_price_cents' => 2400,
            'account_id' => $this->income->id,
            'tax_code_id' => $this->gst->id,
        ]],
    ]), $this->h);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.contact_id', $this->customer->id)
        ->assertJsonPath('data.deposit_to_account_id', $this->uf->id)
        ->assertJsonPath('data.payment_method_id', $this->method->id)
        ->assertJsonPath('data.reference', 'ch_3QXk2eLkdIwHu7ix')
        ->assertJsonPath('data.memo', 'Online order #1042')
        ->assertJsonPath('data.subtotal_cents', 4800)
        ->assertJsonPath('data.tax_cents', 240)
        ->assertJsonPath('data.total_cents', 5040)
        ->assertJsonPath('data.currency_code', null)
        ->assertJsonPath('data.fx_rate', null)
        ->assertJsonPath('data.home_total_cents', null)
        ->assertJsonPath('data.lines.0.line_type', 'standard')
        ->assertJsonPath('data.lines.0.quantity', '2.0000')
        ->assertJsonPath('data.lines.0.amount_cents', 4800)
        ->assertJsonPath('data.lines.0.line_tax_cents', 240)
        ->assertJsonPath('data.lines.0.line_total_cents', 5040);

    expect($response->json('data.sales_receipt_no'))->toStartWith('SR-')
        ->and($response->json('data.posted_at'))->not->toBeNull()
        ->and($response->headers->get('ETag'))->toBe('"'.$response->json('data.row_version').'"');

    $receipt = apiSalesReceiptModel($response->json('data.id'));
    $lines = $receipt->journalEntry->lines;

    expect($receipt->status)->toBe(SalesReceiptStatus::Posted)
        ->and($response->json('data.journal_entry_id'))->toBe($receipt->journal_entry_id)
        ->and($lines)->toHaveCount(3)
        ->and((int) $lines->firstWhere('account_id', $this->uf->id)->debit_cents)->toBe(5040)
        ->and((int) $lines->firstWhere('account_id', $this->income->id)->credit_cents)->toBe(4800)
        ->and((int) $lines->sum('credit_cents'))->toBe(5040);

    // No receivable anywhere: the customer owes nothing.
    $receivables = Account::withoutGlobalScopes()->where('company_id', $this->company->id)
        ->where('subtype', AccountSubtype::AccountsReceivable->value)->pluck('id');
    expect($lines->whereIn('account_id', $receivables))->toBeEmpty()
        ->and($this->customer->fresh()->ar_balance_cents)->toBe(0);
});

it('records a sale with no customer, as a guest checkout has none', function () {
    $response = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $this->h);

    $response->assertCreated()
        ->assertJsonPath('data.contact_id', null)
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.total_cents', 5000);

    $this->getJson('/api/v1/sales-receipts/'.$response->json('data.id'), $this->h)
        ->assertOk()
        ->assertJsonPath('data.contact_id', null);
});

it('takes the number it is given, and refuses one already used', function () {
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['sales_receipt_no' => 'WEB-1042']), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.sales_receipt_no', 'WEB-1042');

    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['sales_receipt_no' => 'WEB-1042']), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('sales_receipt_no');

    expect(SalesReceipt::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(1);
});

it('leaves a draft when post is false, and posts it later', function () {
    $draft = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['post' => false]), $this->h);

    $draft->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.journal_entry_id', null)
        ->assertJsonPath('data.posted_at', null);

    $id = $draft->json('data.id');

    $this->postJson("/api/v1/sales-receipts/{$id}/post", [], $this->h)
        ->assertOk()
        ->assertJsonPath('data.status', 'posted');

    expect(apiSalesReceiptModel($id)->journal_entry_id)->not->toBeNull();
});

it('rolls the receipt back when it cannot be posted', function () {
    app()->instance('current_company', $this->company);
    $this->company->forceFill(['lock_date' => '2026-12-31'])->save();
    app()->forgetInstance('current_company');

    $response = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $this->h);

    $response->assertStatus(422)->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::PeriodLocked));
    expect(SalesReceipt::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);
});

// ---- update ------------------------------------------------------------------

it('updates a draft: the lines replace what was stored, an optional field left out stays and null clears one', function () {
    $draft = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody([
        'post' => false,
        'contact_id' => $this->customer->id,
        'reference' => 'first',
        'memo' => 'First memo',
        'sales_receipt_no' => 'WEB-7',
    ]), $this->h)->assertCreated()->json('data');

    $response = $this->patchJson("/api/v1/sales-receipts/{$draft['id']}", [
        'receipt_date' => '2026-05-21',
        'deposit_to_account_id' => $this->bank->id,
        'reference' => 'second',
        'memo' => null,
        // Ignored on update: a receipt keeps the number it was created with.
        'sales_receipt_no' => 'WEB-8',
        'lines' => [
            ['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 8000, 'account_id' => $this->income->id],
            ['description' => 'Shipping', 'quantity' => '1', 'unit_price_cents' => 1200, 'account_id' => $this->income->id],
        ],
    ], $this->h);

    $response->assertOk()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.sales_receipt_no', 'WEB-7')
        ->assertJsonPath('data.receipt_date', '2026-05-21')
        ->assertJsonPath('data.deposit_to_account_id', $this->bank->id)
        ->assertJsonPath('data.reference', 'second')
        ->assertJsonPath('data.contact_id', $this->customer->id)
        ->assertJsonPath('data.memo', null)
        ->assertJsonPath('data.total_cents', 9200)
        ->assertJsonCount(2, 'data.lines')
        ->assertJsonPath('data.lines.1.description', 'Shipping');

    expect($response->json('data.row_version'))->toBeGreaterThan($draft['row_version']);
});

it('reposts a posted sales receipt in place when it is updated', function () {
    $posted = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $this->h)->assertCreated()->json('data');

    $response = $this->putJson("/api/v1/sales-receipts/{$posted['id']}", apiSalesReceiptBody([
        'lines' => [[
            'description' => 'Ceramic mug',
            'quantity' => '3',
            'unit_price_cents' => 5000,
            'account_id' => $this->income->id,
            'tax_code_id' => $this->gst->id,
        ]],
    ]), $this->h);

    $response->assertOk()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.journal_entry_id', $posted['journal_entry_id'])
        ->assertJsonPath('data.total_cents', 15750);

    $lines = apiSalesReceiptModel($posted['id'])->journalEntry->lines;

    expect((int) $lines->firstWhere('account_id', $this->uf->id)->debit_cents)->toBe(15750)
        ->and((int) $lines->firstWhere('account_id', $this->income->id)->credit_cents)->toBe(15000)
        ->and(JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(1);
});

it('reposts a posted sales receipt through the post action', function () {
    $posted = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $this->h)->assertCreated()->json('data');

    $this->postJson("/api/v1/sales-receipts/{$posted['id']}/post", [], $this->h)
        ->assertOk()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.journal_entry_id', $posted['journal_entry_id']);
});

it('issues stock for a tracked item when it posts, follows an edit, and puts it back when voided', function () {
    app()->instance('current_company', $this->company);
    $inventory = Account::query()->where('subtype', AccountSubtype::Inventory->value)->firstOrFail();
    $cogs = Account::query()->where('subtype', AccountSubtype::CostOfGoodsSold->value)->firstOrFail();
    $widget = Item::factory()->tracked()->create([
        'income_account_id' => $this->income->id,
        'inventory_asset_account_id' => $inventory->id,
        'cogs_account_id' => $cogs->id,
        'default_price_cents' => 1000,
    ]);

    // 100 on hand at 5.00 each.
    $opening = StockAdjustment::create(['adjustment_no' => 'ADJ-OPEN', 'adjustment_date' => '2026-05-01', 'reason' => StockAdjustmentReason::OpeningBalance]);
    $opening->lines()->create(['item_id' => $widget->id, 'qty_change' => '100', 'unit_cost_cents' => 500, 'line_order' => 0]);
    app(StockAdjustmentPoster::class)->post($opening->fresh('lines.item'));
    app()->forgetInstance('current_company');

    $onHand = fn (): float => (float) Item::withoutGlobalScopes()->findOrFail($widget->id)->qty_on_hand_cached;
    $leg = fn (int $receiptId, Account $account, string $side): int => (int) apiSalesReceiptModel($receiptId)->journalEntry->lines->where('account_id', $account->id)->sum($side);
    $body = fn (string $quantity): array => apiSalesReceiptBody(['lines' => [['item_id' => $widget->id, 'quantity' => $quantity]]]);

    // Post: 20 sold at the item's 10.00, costing 5.00 each.
    $posted = $this->postJson('/api/v1/sales-receipts', $body('20'), $this->h)->assertCreated()->json('data');

    expect($posted['total_cents'])->toBe(20000)
        ->and($posted['lines'][0]['account_id'])->toBe($this->income->id)
        ->and($onHand())->toBe(80.0)
        ->and($leg($posted['id'], $this->uf, 'debit_cents'))->toBe(20000)
        ->and($leg($posted['id'], $this->income, 'credit_cents'))->toBe(20000)
        ->and($leg($posted['id'], $cogs, 'debit_cents'))->toBe(10000)
        ->and($leg($posted['id'], $inventory, 'credit_cents'))->toBe(10000);

    // Repost: 35 sold instead. The first issue is put back and 35 go out.
    $this->putJson("/api/v1/sales-receipts/{$posted['id']}", $body('35'), $this->h)
        ->assertOk()
        ->assertJsonPath('data.journal_entry_id', $posted['journal_entry_id'])
        ->assertJsonPath('data.total_cents', 35000);

    expect($onHand())->toBe(65.0)
        ->and($leg($posted['id'], $cogs, 'debit_cents'))->toBe(17500)
        ->and($leg($posted['id'], $inventory, 'credit_cents'))->toBe(17500);

    // More than is on hand: refused, and nothing moves.
    $this->putJson("/api/v1/sales-receipts/{$posted['id']}", $body('500'), $this->h)
        ->assertStatus(422)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::InsufficientStock));

    expect($onHand())->toBe(65.0)
        ->and(apiSalesReceiptModel($posted['id'])->total_cents)->toBe(35000);

    // Void: the stock is back and every account the sale touched is where it started.
    $this->postJson("/api/v1/sales-receipts/{$posted['id']}/void", [], $this->h)->assertOk()->assertJsonPath('data.status', 'void');

    $balance = fn (Account $account): int => (int) Account::withoutGlobalScopes()->findOrFail($account->id)->balance_cents;

    expect($onHand())->toBe(100.0)
        ->and($balance($this->uf))->toBe(0)
        ->and($balance($this->income))->toBe(0)
        ->and($balance($cogs))->toBe(0)
        ->and($balance($inventory))->toBe(50000);
});

// ---- void and delete -----------------------------------------------------------

it('voids a posted sales receipt with a reversing entry, once', function () {
    $posted = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $this->h)->assertCreated()->json('data');

    $this->postJson("/api/v1/sales-receipts/{$posted['id']}/void", [], $this->h)
        ->assertOk()
        ->assertJsonPath('data.status', 'void');

    $receipt = apiSalesReceiptModel($posted['id']);
    expect($receipt->status)->toBe(SalesReceiptStatus::Void)
        ->and($receipt->voided_at)->not->toBeNull()
        ->and(JournalEntry::withoutGlobalScopes()->where('reverses_entry_id', $receipt->journal_entry_id)->exists())->toBeTrue()
        ->and($this->uf->fresh()->balance_cents)->toBe(0);

    assertApiProblem(
        $this->postJson("/api/v1/sales-receipts/{$posted['id']}/void", [], $this->h),
        ProblemType::AlreadyVoided, 409, 'Sales receipt is already voided.',
    );
    assertApiProblem(
        $this->patchJson("/api/v1/sales-receipts/{$posted['id']}", apiSalesReceiptBody(), $this->h),
        ProblemType::InvalidState, 409, 'A voided sales receipt cannot be edited.',
    );
    assertApiProblem(
        $this->postJson("/api/v1/sales-receipts/{$posted['id']}/post", [], $this->h),
        ProblemType::InvalidState, 409, 'A voided sales receipt cannot be posted.',
    );
});

it('has nothing to void on a draft', function () {
    $draft = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['post' => false]), $this->h)->assertCreated()->json('data');

    assertApiProblem(
        $this->postJson("/api/v1/sales-receipts/{$draft['id']}/void", [], $this->h),
        ProblemType::InvalidState, 409, 'A draft has nothing to reverse; delete it instead.',
    );
});

it('still voids a posted sales receipt on a plain DELETE, pointing at POST …/void', function () {
    $posted = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $this->h)->assertCreated()->json('data');

    $this->deleteJson("/api/v1/sales-receipts/{$posted['id']}", [], $this->h)
        ->assertOk()
        ->assertJsonPath('data.status', 'void')
        ->assertHeader('Deprecation', 'true')
        ->assertHeader('Link', '<'.url("/api/v1/sales-receipts/{$posted['id']}").'/void>; rel="successor-version"');
});

it('deletes a draft, and lists it in the deletions feed', function () {
    $draft = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['post' => false, 'sales_receipt_no' => 'WEB-9']), $this->h)->assertCreated()->json('data');

    $this->deleteJson("/api/v1/sales-receipts/{$draft['id']}", [], $this->h)->assertNoContent();
    $this->getJson("/api/v1/sales-receipts/{$draft['id']}", $this->h)->assertNotFound();

    $gone = collect($this->getJson('/api/v1/deletions', $this->h)->assertOk()->json('data'))->firstWhere('resource', 'sales-receipts');

    expect($gone['id'])->toBe($draft['id'])
        ->and($gone['document_number'])->toBe('WEB-9');
});

it('deletes a posted sales receipt for good with ?permanent=true, entry and all', function () {
    $posted = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $this->h)->assertCreated()->json('data');

    $this->deleteJson("/api/v1/sales-receipts/{$posted['id']}?permanent=true", ['reason' => 'Test order'], $this->h)->assertNoContent();

    $record = DeletedTransaction::withoutGlobalScopes()->sole();

    expect(SalesReceipt::withoutGlobalScopes()->withTrashed()->whereKey($posted['id'])->exists())->toBeFalse()
        ->and(JournalEntry::withoutGlobalScopes()->whereKey($posted['journal_entry_id'])->exists())->toBeFalse()
        ->and($this->uf->fresh()->balance_cents)->toBe(0)
        ->and($record->deleted_via)->toBe('api')
        ->and($record->reason)->toBe('Test order')
        ->and($record->deleted_by_user_id)->toBe($this->owner->id);

    $deletions = collect($this->getJson('/api/v1/deletions', $this->h)->assertOk()->json('data'));

    expect($deletions->firstWhere('resource', 'sales-receipts')['id'] ?? null)->toBe($posted['id'])
        ->and($deletions->firstWhere('resource', 'journal-entries')['id'] ?? null)->toBe($posted['journal_entry_id']);
});

it('refuses to delete a sales receipt a deposit holds, naming the deposit', function () {
    $posted = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $this->h)->assertCreated()->json('data');
    $deposit = $this->postJson('/api/v1/deposits', [
        'bank_account_id' => $this->bank->id,
        'deposit_date' => '2026-05-22',
        'lines' => [['sales_receipt_id' => $posted['id']]],
    ], $this->h)->assertCreated()->json('data');

    $response = $this->deleteJson("/api/v1/sales-receipts/{$posted['id']}?permanent=true", [], $this->h);

    $response->assertStatus(409)->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::DeletionBlocked));
    expect($response->json('blockers.0.message'))->toContain($deposit['deposit_no'])
        ->and(apiSalesReceiptModel($posted['id'])->status)->toBe(SalesReceiptStatus::Posted);
});

// ---- list --------------------------------------------------------------------

it('lists sales receipts, filtered by status, date and search, and sorted', function () {
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['receipt_date' => '2026-05-10', 'reference' => 'ch_first', 'sales_receipt_no' => 'WEB-1']), $this->h)->assertCreated();
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['receipt_date' => '2026-05-20', 'reference' => 'ch_second', 'sales_receipt_no' => 'WEB-2', 'post' => false]), $this->h)->assertCreated();
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['receipt_date' => '2026-05-30', 'memo' => 'Counter sale', 'sales_receipt_no' => 'WEB-3']), $this->h)->assertCreated();

    $numbers = fn (string $query): array => array_column($this->getJson("/api/v1/sales-receipts?{$query}", $this->h)->assertOk()->json('data'), 'sales_receipt_no');

    $all = $this->getJson('/api/v1/sales-receipts', $this->h)->assertOk()->assertJsonStructure(['data', 'links', 'meta']);

    expect($all->json('meta.total'))->toBe(3)
        ->and(array_column($all->json('data'), 'sales_receipt_no'))->toBe(['WEB-3', 'WEB-2', 'WEB-1'])
        ->and($numbers('status=draft'))->toBe(['WEB-2'])
        ->and($numbers('from=2026-05-15&to=2026-05-25'))->toBe(['WEB-2'])
        ->and($numbers('search=ch_first'))->toBe(['WEB-1'])
        ->and($numbers('search=Counter'))->toBe(['WEB-3'])
        ->and($numbers('search=WEB-2'))->toBe(['WEB-2'])
        ->and($numbers('sort=receipt_date&direction=asc'))->toBe(['WEB-1', 'WEB-2', 'WEB-3'])
        ->and($numbers('sort=sales_receipt_no&direction=desc'))->toBe(['WEB-3', 'WEB-2', 'WEB-1']);
});

it('never shows another organization its sales receipts', function () {
    $other = Company::factory()->create();
    ['plaintext' => $otherPlain] = CompanyApiKey::mint($other, 'Other');
    $otherHeader = ['Authorization' => "Bearer {$otherPlain}"];

    $id = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $this->h)->assertCreated()->json('data.id');
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');

    $this->getJson("/api/v1/sales-receipts/{$id}", $otherHeader)->assertNotFound();
    $this->postJson("/api/v1/sales-receipts/{$id}/void", [], $otherHeader)->assertNotFound();
    $this->getJson('/api/v1/sales-receipts', $otherHeader)->assertOk()->assertJsonPath('meta.total', 0);

    expect(apiSalesReceiptModel($id)->status)->toBe(SalesReceiptStatus::Posted);
});

// ---- lines ---------------------------------------------------------------------

it('saves and returns everything a line can carry, and keeps it all when the receipt is read and sent back', function () {
    app()->instance('current_company', $this->company);
    $class = Classification::create(['name' => 'Online store']);
    $location = Location::create(['name' => 'Warehouse']);
    $fund = Fund::create(['name' => 'Building Fund', 'fund_type' => FundType::Restricted, 'is_default' => false, 'is_active' => true]);
    $subtotal = Item::factory()->create(['type' => ItemType::Subtotal, 'income_account_id' => null]);
    $discount = Item::factory()->create(['type' => ItemType::Discount, 'income_account_id' => $this->income->id]);
    app()->forgetInstance('current_company');

    $created = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody([
        'contact_id' => $this->customer->id,
        'payment_method_id' => $this->method->id,
        'reference' => 'ch_roundtrip',
        'memo' => 'Order #7',
        'lines' => [
            [
                'description' => 'Ceramic mug',
                'service_date' => '2026-05-19',
                'quantity' => '2',
                'unit_price_cents' => 2400,
                'line_discount_pct' => '10',
                'account_id' => $this->income->id,
                'tax_code_id' => $this->gst->id,
                'class_id' => $class->id,
                'location_id' => $location->id,
                'fund_id' => $fund->id,
            ],
            ['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 8000, 'account_id' => $this->income->id],
            // A Subtotal line comes back with no account, and a Discount line with a negative price.
            ['item_id' => $subtotal->id],
            ['item_id' => $discount->id, 'rate_pct' => '5'],
            ['item_id' => $discount->id, 'unit_price_cents' => 250],
        ],
    ]), $this->h)->assertCreated();

    $created
        ->assertJsonPath('data.lines.0.service_date', '2026-05-19')
        ->assertJsonPath('data.lines.0.line_discount_pct', '10.0000')
        ->assertJsonPath('data.lines.0.line_discount_cents', 480)
        ->assertJsonPath('data.lines.0.line_subtotal_cents', 4320)
        ->assertJsonPath('data.lines.0.line_tax_cents', 216)
        ->assertJsonPath('data.lines.0.class_id', $class->id)
        ->assertJsonPath('data.lines.0.location_id', $location->id)
        ->assertJsonPath('data.lines.0.fund_id', $fund->id)
        ->assertJsonPath('data.lines.1.line_discount_pct', null)
        ->assertJsonPath('data.lines.1.line_discount_cents', 0)
        ->assertJsonPath('data.lines.1.service_date', null)
        ->assertJsonPath('data.lines.1.class_id', null)
        ->assertJsonPath('data.lines.2.line_type', 'subtotal')
        ->assertJsonPath('data.lines.2.account_id', null)
        ->assertJsonPath('data.lines.2.amount_cents', 12320)
        ->assertJsonPath('data.lines.3.line_type', 'discount')
        ->assertJsonPath('data.lines.3.rate_pct', '5.0000')
        ->assertJsonPath('data.lines.3.unit_price_cents', -616)
        ->assertJsonPath('data.lines.4.rate_pct', null)
        ->assertJsonPath('data.lines.4.unit_price_cents', -250)
        ->assertJsonPath('data.subtotal_cents', 11454)
        ->assertJsonPath('data.total_cents', 11670);

    // The class and location reach the ledger; the discount is already out of the income.
    $income = apiSalesReceiptModel($created->json('data.id'))->journalEntry->lines->where('account_id', $this->income->id);
    expect((int) $income->firstWhere('class_id', $class->id)->credit_cents)->toBe(4320)
        ->and($income->firstWhere('class_id', $class->id)->location_id)->toBe($location->id);

    // Read it, send it back exactly as it came, and nothing has moved.
    $read = $this->getJson('/api/v1/sales-receipts/'.$created->json('data.id'), $this->h)->assertOk()->json('data');
    $sentBack = $this->putJson("/api/v1/sales-receipts/{$read['id']}", $read, $this->h)->assertOk()->json('data');

    $withoutIds = fn (array $receipt): array => [
        ...collect($receipt)->except(['lines', 'row_version', 'updated_at'])->all(),
        'lines' => array_map(fn (array $line): array => collect($line)->except('id')->all(), $receipt['lines']),
    ];

    expect($withoutIds($sentBack))->toBe($withoutIds($read));
});

it('takes a line\'s discount as a percentage, or as an amount when no percentage is sent', function () {
    $line = ['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 8000, 'account_id' => $this->income->id];

    // The amount beside the percentage is what a read returns; the percentage is what counts.
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['lines' => [[...$line, 'line_discount_pct' => 25, 'line_discount_cents' => 1]]]), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.lines.0.line_discount_pct', '25.0000')
        ->assertJsonPath('data.lines.0.line_discount_cents', 2000)
        ->assertJsonPath('data.total_cents', 6000);

    // An amount alone is a fixed amount off, as an online shop's coupon is.
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['lines' => [[...$line, 'line_discount_cents' => 500]]]), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.lines.0.line_discount_pct', null)
        ->assertJsonPath('data.lines.0.line_discount_cents', 500)
        ->assertJsonPath('data.total_cents', 7500);

    // No discount at all reads back as 0 and null, and goes back in the same way.
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['lines' => [[...$line, 'line_discount_cents' => 0, 'line_discount_pct' => null]]]), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.total_cents', 8000);
});

it('takes subtotal and discount item lines, and refuses a payment item', function () {
    app()->instance('current_company', $this->company);
    $subtotal = Item::factory()->create(['type' => ItemType::Subtotal, 'income_account_id' => null]);
    $discount = Item::factory()->create(['type' => ItemType::Discount, 'income_account_id' => $this->income->id, 'default_rate_pct' => '10']);
    $payment = Item::factory()->create(['type' => ItemType::Payment, 'income_account_id' => null, 'deposit_account_id' => $this->uf->id]);
    app()->forgetInstance('current_company');

    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody([
        'lines' => [
            ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id],
            ['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id],
            ['item_id' => $subtotal->id],
            ['item_id' => $discount->id],
        ],
    ]), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.lines.2.line_type', 'subtotal')
        ->assertJsonPath('data.lines.2.amount_cents', 10000)
        ->assertJsonPath('data.lines.3.line_type', 'discount')
        ->assertJsonPath('data.lines.3.rate_pct', '10.0000')
        ->assertJsonPath('data.lines.3.amount_cents', -1000)
        ->assertJsonPath('data.total_cents', 9000);

    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody([
        'lines' => [
            ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id],
            ['item_id' => $payment->id, 'unit_price_cents' => 1000],
        ],
    ]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('lines.1.item_id');
});

it('keeps the lines in the order they were sent, whatever each one leaves out', function () {
    app()->instance('current_company', $this->company);
    $discount = Item::factory()->create(['type' => ItemType::Discount, 'income_account_id' => $this->income->id, 'default_rate_pct' => '50']);
    app()->forgetInstance('current_company');

    // The first line has no description and the discount line nothing but its
    // item: the 50% must still come off the teapot above it, not off the mug.
    $response = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody([
        'lines' => [
            ['quantity' => '1', 'unit_price_cents' => 1000, 'account_id' => $this->income->id],
            ['description' => 'Teapot', 'quantity' => '1', 'unit_price_cents' => 8000, 'account_id' => $this->income->id],
            ['item_id' => $discount->id],
            ['quantity' => '1', 'unit_price_cents' => 300, 'account_id' => $this->income->id, 'description' => 'Shipping'],
        ],
    ]), $this->h)->assertCreated();

    expect(array_column($response->json('data.lines'), 'amount_cents'))->toBe([1000, 8000, -4000, 300])
        ->and(array_column($response->json('data.lines'), 'description'))->toBe([null, 'Teapot', null, 'Shipping'])
        ->and($response->json('data.total_cents'))->toBe(5300);
});

it('keeps the order of the body when the lines arrive as a JSON object', function () {
    skipOpenApiValidation('The spec says lines is an array; a JSON object is accepted all the same, and this pins the order it is saved in.');

    app()->instance('current_company', $this->company);
    $discount = Item::factory()->create(['type' => ItemType::Discount, 'income_account_id' => $this->income->id]);
    app()->forgetInstance('current_company');

    $line = fn (int $cents): array => ['description' => "Line {$cents}", 'quantity' => '1', 'unit_price_cents' => $cents, 'account_id' => $this->income->id];

    // Keys 3, 1, 2: sorting them would save the lines as 2000, 3000, 1000.
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['lines' => ['3' => $line(1000), '1' => $line(2000), '2' => $line(3000)]]), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.lines.0.unit_price_cents', 1000)
        ->assertJsonPath('data.lines.1.unit_price_cents', 2000)
        ->assertJsonPath('data.lines.2.unit_price_cents', 3000);

    // The 50% comes off the line written above it, in what is saved as in what was checked.
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['lines' => ['5' => $line(10000), '1' => ['item_id' => $discount->id, 'rate_pct' => '50']]]), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.lines.0.amount_cents', 10000)
        ->assertJsonPath('data.lines.1.amount_cents', -5000)
        ->assertJsonPath('data.total_cents', 5000);
});

it('refuses figures that can\'t be worked out or stored, naming the field', function () {
    $line = ['description' => 'Bullion', 'account_id' => $this->income->id];

    // 1,000 × 9,999,999,999.99 no longer fits the integers the line is worked out in.
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['lines' => [[...$line, 'quantity' => '1000', 'unit_price_cents' => 999999999999]]]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.quantity' => 'The quantity times the unit price comes to more than 9,999,999,999.99, the most one line can be.']);

    // Half of 9,999,999,999.99 is more than the column a line's discount is stored in holds.
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['lines' => [[...$line, 'quantity' => '1', 'unit_price_cents' => 999999999999, 'line_discount_pct' => '50']]]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.line_discount_pct' => 'This discount comes to more than 21,474,836.47, the most a line\'s discount can be. For a larger amount off, add a Discount item line.']);

    expect(SalesReceipt::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);

    // The largest line there can be still posts.
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['lines' => [[...$line, 'quantity' => '1', 'unit_price_cents' => 999999999999, 'line_discount_pct' => '0.2']]]), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.lines.0.line_discount_cents', 2000000000)
        ->assertJsonPath('data.total_cents', 997999999999);
});

it('takes a negative line for a coupon, down to a total of 0.00 but not below it', function () {
    $sale = fn (int $couponCents) => $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody([
        'lines' => [
            ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id],
            ['description' => 'Coupon SPRING', 'quantity' => '1', 'unit_price_cents' => -$couponCents, 'account_id' => $this->income->id],
        ],
    ]), $this->h);

    $sale(1500)->assertCreated()->assertJsonPath('data.total_cents', 3500);

    $sale(5000)->assertCreated()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.total_cents', 0)
        ->assertJsonPath('data.refunded_cents', 0);

    $sale(5001)->assertStatus(422)
        ->assertJsonPath('errors.lines.0', 'The sales receipt total can\'t be below zero.');
});

it('takes a gift card off after tax, as a line on the account that owes for gift cards', function () {
    app()->instance('current_company', $this->company);
    $giftCards = Account::query()->where('subtype', AccountSubtype::CurrentLiability->value)->orderBy('code')->firstOrFail();
    app()->forgetInstance('current_company');

    $lines = fn (int $cardCents): array => [
        ['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 10000, 'account_id' => $this->income->id, 'tax_code_id' => $this->gst->id, 'tax_override_cents' => 500],
        ['description' => 'Gift card', 'quantity' => '1', 'unit_price_cents' => -$cardCents, 'account_id' => $giftCards->id],
    ];

    // The card covers the tax too, so the lines are below zero before it.
    $id = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['lines' => $lines(10500)]), $this->h)
        ->assertCreated()
        ->assertJsonPath('data.subtotal_cents', -500)
        ->assertJsonPath('data.tax_cents', 500)
        ->assertJsonPath('data.total_cents', 0)
        ->json('data.id');

    $this->putJson("/api/v1/sales-receipts/{$id}", apiSalesReceiptBody(['lines' => $lines(4000)]), $this->h)
        ->assertOk()->assertJsonPath('data.total_cents', 6500);
    $this->putJson("/api/v1/sales-receipts/{$id}", apiSalesReceiptBody(['lines' => $lines(10500)]), $this->h)
        ->assertOk()->assertJsonPath('data.total_cents', 0);

    $this->putJson("/api/v1/sales-receipts/{$id}", apiSalesReceiptBody(['lines' => $lines(10501)]), $this->h)
        ->assertStatus(422)->assertJsonPath('errors.lines.0', 'The sales receipt total can\'t be below zero.');

    $this->postJson("/api/v1/sales-receipts/{$id}/refund", ['refund_date' => '2026-05-21', 'contact_id' => $this->customer->id], $this->h)
        ->assertStatus(422)->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::PostingRejected));
    $this->postJson('/api/v1/deposits', ['bank_account_id' => $this->bank->id, 'deposit_date' => '2026-05-21', 'lines' => [['sales_receipt_id' => $id]]], $this->h)
        ->assertStatus(422);
});

// ---- refusals ------------------------------------------------------------------

it('refuses a body missing what every sales receipt needs', function () {
    $this->postJson('/api/v1/sales-receipts', [], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['receipt_date', 'deposit_to_account_id', 'lines']);

    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['lines' => [['description' => 'No amount']]]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.quantity', 'lines.0.unit_price_cents', 'lines.0.account_id']);
});

it('refuses a field the organization does not have or the receipt cannot take', function (string $field, Closure $value) {
    app()->instance('current_company', $this->company);
    $vendor = Contact::create(['display_name' => 'Supplier', 'is_vendor' => true]);
    app()->forgetInstance('current_company');

    $resolved = $value($this, $vendor);

    $body = str_starts_with($field, 'lines.0.')
        ? apiSalesReceiptBody(['lines' => [[...apiSalesReceiptBody()['lines'][0], substr($field, 8) => $resolved]]])
        : apiSalesReceiptBody([$field => $resolved]);

    $this->postJson('/api/v1/sales-receipts', $body, $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);

    expect(SalesReceipt::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(0);
})->with([
    'a contact who is not a customer' => ['contact_id', fn ($test, Contact $vendor) => $vendor->id],
    'a customer that does not exist' => ['contact_id', fn () => 999999],
    'a deposit account that takes no payments' => ['deposit_to_account_id', fn ($test) => $test->income->id],
    'a payment method that does not exist' => ['payment_method_id', fn () => 999999],
    'a reference longer than 100 characters' => ['reference', fn () => str_repeat('x', 101)],
    'a number longer than 40 characters' => ['sales_receipt_no', fn () => str_repeat('9', 41)],
    'a date that is not a date' => ['receipt_date', fn () => 'yesterday-ish'],
    'a currency the organization has not turned on' => ['currency_code', fn () => 'EUR'],
    'an exchange rate of zero' => ['fx_rate', fn () => 0],
    'a quantity of zero' => ['lines.0.quantity', fn () => '0'],
    'an account that does not exist' => ['lines.0.account_id', fn () => 999999],
    'an item that does not exist' => ['lines.0.item_id', fn () => 999999],
    'a tax code that does not exist' => ['lines.0.tax_code_id', fn () => 999999],
    'a second tax code that does not exist' => ['lines.0.secondary_tax_code_id', fn () => 999999],
    'a class that does not exist' => ['lines.0.class_id', fn () => 999999],
    'a location that does not exist' => ['lines.0.location_id', fn () => 999999],
    'a fund that does not exist' => ['lines.0.fund_id', fn () => 999999],
    'a line discount above 100 percent' => ['lines.0.line_discount_pct', fn () => '100.5'],
    'a line discount with five decimal places' => ['lines.0.line_discount_pct', fn () => '10.12345'],
    'a negative line discount' => ['lines.0.line_discount_cents', fn () => -1],
    'a service date that is not a date' => ['lines.0.service_date', fn () => 'soon'],
]);

it('refuses records that belong to another organization', function () {
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    $theirs = [
        'contact_id' => Contact::create(['display_name' => 'Theirs', 'is_customer' => true])->id,
        'deposit_to_account_id' => Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail()->id,
        'payment_method_id' => PaymentMethod::query()->firstOrFail()->id,
    ];
    $theirLine = [
        'account_id' => Account::query()->where('subtype', AccountSubtype::Income->value)->firstOrFail()->id,
        'tax_code_id' => TaxCode::query()->firstOrFail()->id,
        'class_id' => Classification::create(['name' => 'Theirs'])->id,
        'location_id' => Location::create(['name' => 'Theirs'])->id,
        'fund_id' => Fund::create(['name' => 'Theirs', 'fund_type' => FundType::Restricted, 'is_default' => false, 'is_active' => true])->id,
        'item_id' => Item::factory()->create()->id,
    ];
    app()->forgetInstance('current_company');

    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody([
        ...$theirs,
        'lines' => [[...apiSalesReceiptBody()['lines'][0], ...$theirLine]],
    ]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors([
            'contact_id', 'deposit_to_account_id', 'payment_method_id',
            'lines.0.account_id', 'lines.0.tax_code_id', 'lines.0.class_id', 'lines.0.location_id', 'lines.0.fund_id', 'lines.0.item_id',
        ]);
});

it('answers zero-total when a draft with nothing on it is posted', function () {
    app()->instance('current_company', $this->company);
    $draft = app(SaveSalesReceipt::class)->handle([
        'receipt_date' => '2026-05-20',
        'deposit_to_account_id' => $this->uf->id,
        'lines' => [['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 0]],
    ]);
    app()->forgetInstance('current_company');

    assertApiProblem(
        $this->postJson("/api/v1/sales-receipts/{$draft->id}/post", [], $this->h),
        ProblemType::ZeroTotal, 422, 'There is nothing to post: add at least one line with an item, a description or an amount.',
    );
});

// ---- scopes and roles ------------------------------------------------------------

it('gives a key only what its scopes cover', function (array $abilities, int $read, int $write) {
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Scoped', null, $abilities);
    $h = ['Authorization' => "Bearer {$plain}"];

    $this->getJson('/api/v1/sales-receipts', $h)->assertStatus($read);
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $h)->assertStatus($write);
})->with([
    'sales-receipts:write' => [['sales-receipts:write'], 200, 201],
    'sales-receipts:read' => [['sales-receipts:read'], 200, 403],
    'sales:write, the whole domain' => [['sales:write'], 200, 201],
    'sales:read' => [['sales:read'], 200, 403],
    'receipts:write, which is another resource' => [['receipts:write'], 403, 403],
    'invoices:write' => [['invoices:write'], 403, 403],
    'banking:write, another domain' => [['banking:write'], 403, 403],
]);

it('names the scope a key is missing', function () {
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Receipts only', null, ['receipts:write']);

    assertApiProblem(
        $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), ['Authorization' => "Bearer {$plain}"]),
        ProblemType::InsufficientScope, 403, 'This API key is not permitted to perform the "sales-receipts:write" action.',
    );
});

it('caps a key at what its creator may do with sales receipts', function () {
    $view = PermissionAction::View;
    $create = PermissionAction::Create;
    $modify = PermissionAction::Modify;

    $keyFor = function (Grant $grant): array {
        $member = grantedMember($this->company, [Activity::SalesReceipts->value => $grant]);
        ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Member key', $member->id);

        return ['Authorization' => "Bearer {$plain}"];
    };

    $posted = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $this->h)->assertCreated()->json('data');
    $path = "/api/v1/sales-receipts/{$posted['id']}";

    // Nothing granted on sales receipts: not even a read. Invoices don't count.
    $none = grantedMember($this->company, [Activity::Invoices->value => Grant::full()]);
    ['plaintext' => $nonePlain] = CompanyApiKey::mint($this->company, 'No sales receipts', $none->id);
    $this->getJson('/api/v1/sales-receipts', ['Authorization' => "Bearer {$nonePlain}"])
        ->assertForbidden()
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::InsufficientPermission));

    // View only.
    $viewer = $keyFor(Grant::partial($view));
    $this->getJson($path, $viewer)->assertOk();
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $viewer)->assertForbidden();
    $this->patchJson($path, apiSalesReceiptBody(), $viewer)->assertForbidden();
    $this->postJson("{$path}/void", [], $viewer)->assertForbidden();

    // View and Create: may add, not change or void.
    $creator = $keyFor(Grant::partial($view, $create));
    $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $creator)->assertCreated();
    $this->patchJson($path, apiSalesReceiptBody(), $creator)->assertForbidden();
    $this->postJson("{$path}/post", [], $creator)->assertForbidden();

    // View and Modify: may change and repost, not void or delete.
    $editor = $keyFor(Grant::partial($view, $modify));
    $this->patchJson($path, apiSalesReceiptBody(['memo' => 'Edited']), $editor)->assertOk();
    $this->postJson("{$path}/post", [], $editor)->assertOk();
    $this->postJson("{$path}/void", [], $editor)->assertForbidden();
    $this->deleteJson($path, [], $editor)->assertForbidden();

    // Full: may void.
    $this->postJson("{$path}/void", [], $keyFor(Grant::full()))->assertOk()->assertJsonPath('data.status', 'void');
});

// ---- edit locks, retries, versions ---------------------------------------------------

it('answers 423 while someone is editing the sales receipt in the web app, and changes nothing', function () {
    $draft = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['post' => false]), $this->h)->assertCreated()->json('data');
    $jane = editLockMember($this->company, CompanyRole::Accountant);
    app()->forgetInstance('current_company');

    app(EditLockManager::class)->acquire(apiSalesReceiptModel($draft['id']), $jane);

    $patch = $this->patchJson("/api/v1/sales-receipts/{$draft['id']}", apiSalesReceiptBody(['memo' => 'From the API']), $this->h);
    assertApiProblem($patch, ProblemType::RecordBeingEdited, 423, 'This sales receipt is being edited by someone else in LineLedger. Try again shortly.');

    expect((int) $patch->headers->get('Retry-After'))->toBeGreaterThanOrEqual(1);

    $this->postJson("/api/v1/sales-receipts/{$draft['id']}/post", [], $this->h)->assertStatus(423);
    $this->deleteJson("/api/v1/sales-receipts/{$draft['id']}", [], $this->h)->assertStatus(423);
    $this->getJson("/api/v1/sales-receipts/{$draft['id']}", $this->h)->assertOk()->assertJsonPath('data.memo', null);

    expect(apiSalesReceiptModel($draft['id'])->status)->toBe(SalesReceiptStatus::Draft);
});

it('creates once and replays the stored response to a retry with the same Idempotency-Key', function () {
    $headers = $this->h + ['Idempotency-Key' => 'woo-order-1042'];

    $first = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $headers)->assertCreated();
    $retry = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(), $headers)->assertCreated();

    expect(SalesReceipt::withoutGlobalScopes()->where('company_id', $this->company->id)->count())->toBe(1)
        ->and($retry->getContent())->toBe($first->getContent())
        ->and($retry->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($first->headers->has('Idempotent-Replayed'))->toBeFalse();

    $different = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['memo' => 'Another order']), $headers);
    $different->assertStatus(422)->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::IdempotencyKeyReused));

    // An action is safe to retry too: the second void is the first one's answer, not a 409.
    $id = $first->json('data.id');
    $void = $this->h + ['Idempotency-Key' => 'woo-order-1042-void'];
    $this->postJson("/api/v1/sales-receipts/{$id}/void", [], $void)->assertOk();
    $this->postJson("/api/v1/sales-receipts/{$id}/void", [], $void)->assertOk()->assertHeader('Idempotent-Replayed', 'true');
});

it('runs a write whose If-Match names the current version, and refuses a stale one with 412', function () {
    $draft = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['post' => false]), $this->h)->assertCreated()->json('data');
    $read = "\"{$draft['row_version']}\"";

    $first = $this->patchJson("/api/v1/sales-receipts/{$draft['id']}", apiSalesReceiptBody(['memo' => 'First']), $this->h + ['If-Match' => $read])->assertOk();
    $now = "\"{$first->json('data.row_version')}\"";

    expect($first->headers->get('ETag'))->toBe($now)->not->toBe($read);

    $this->patchJson("/api/v1/sales-receipts/{$draft['id']}", apiSalesReceiptBody(['memo' => 'Second']), $this->h + ['If-Match' => $read])
        ->assertStatus(412)
        ->assertHeader('ETag', $now)
        ->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::PreconditionFailed));
    $this->postJson("/api/v1/sales-receipts/{$draft['id']}/post", [], $this->h + ['If-Match' => $read])->assertStatus(412);
    $this->deleteJson("/api/v1/sales-receipts/{$draft['id']}", [], $this->h + ['If-Match' => $read])->assertStatus(412);

    $this->getJson("/api/v1/sales-receipts/{$draft['id']}", $this->h)
        ->assertOk()
        ->assertHeader('ETag', $now)
        ->assertJsonPath('data.memo', 'First')
        ->assertJsonPath('data.status', 'draft');
});

it('moves row_version when only a line changes, on post and on void', function () {
    $draft = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['post' => false]), $this->h)->assertCreated()->json('data');

    $changed = apiSalesReceiptBody(['post' => false]);
    $changed['lines'][0]['description'] = 'Ceramic mug, blue';

    $patched = $this->patchJson("/api/v1/sales-receipts/{$draft['id']}", $changed, $this->h)->assertOk();
    expect($patched->json('data.row_version'))->toBeGreaterThan($draft['row_version']);

    $posted = $this->postJson("/api/v1/sales-receipts/{$draft['id']}/post", [], $this->h)->assertOk();
    expect($posted->json('data.row_version'))->toBeGreaterThan($patched->json('data.row_version'));

    $voided = $this->postJson("/api/v1/sales-receipts/{$draft['id']}/void", [], $this->h)->assertOk();
    expect($voided->json('data.row_version'))->toBeGreaterThan($posted->json('data.row_version'));
});

it('lists only the sales receipts changed since, oldest change first, paged by cursor', function () {
    Carbon::setTestNow('2026-05-20 09:00:00');
    $old = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['post' => false]), $this->h)->assertCreated()->json('data');
    Carbon::setTestNow('2026-05-20 10:00:00');
    $a = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['post' => false]), $this->h)->assertCreated()->json('data');
    Carbon::setTestNow('2026-05-20 11:00:00');
    $b = $this->postJson('/api/v1/sales-receipts', apiSalesReceiptBody(['post' => false]), $this->h)->assertCreated()->json('data');
    Carbon::setTestNow('2026-05-20 12:00:00');
    $this->patchJson("/api/v1/sales-receipts/{$old['id']}", apiSalesReceiptBody(['memo' => 'Edited at noon']), $this->h)->assertOk();

    $first = $this->getJson('/api/v1/sales-receipts?updated_since=2026-05-20T10:00:00Z&per_page=2', $this->h)->assertOk();

    expect(array_column($first->json('data'), 'id'))->toBe([$a['id'], $b['id']])
        ->and($first->json('meta.next_cursor'))->toBeString();

    $second = $this->getJson('/api/v1/sales-receipts?updated_since=2026-05-20T10:00:00Z&per_page=2&cursor='.$first->json('meta.next_cursor'), $this->h)->assertOk();

    expect(array_column($second->json('data'), 'id'))->toBe([$old['id']])
        ->and($second->json('data.0.memo'))->toBe('Edited at noon')
        ->and($second->json('meta.next_cursor'))->toBeNull();
});
