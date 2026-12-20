<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\MasterData\SaveItem;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\BillStatus;
use App\Enums\Country;
use App\Enums\ItemType;
use App\Enums\StockAdjustmentReason;
use App\Exceptions\Inventory\StockInUseException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalLine;
use App\Models\StockAdjustment;
use App\Models\StockLayer;
use App\Models\StockMovement;
use App\Models\TaxCode;
use App\Services\Inventory\StockValuation;
use App\Services\Posting\BillPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\StockAdjustmentPoster;
use App\Services\Reporting\InventoryReportBuilder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Stock on hand against the ledger, through the same Actions and posters the
 * app and the API use: what the stock is worth is always what the inventory
 * account holds, and on hand never goes below zero.
 */

function stockLedgerOrg(string $method, ?Company $company = null): void
{
    $t = test();
    $t->company = $company ?? Company::factory()->create();
    $t->company->update(['costing_method' => $method]);
    app()->instance('current_company', $t->company);

    $t->vendor = Contact::create(['display_name' => 'Supplier', 'is_vendor' => true]);
    $t->customer = Contact::create(['display_name' => 'Buyer', 'is_customer' => true]);
    $t->inventory = Account::query()->where('subtype', AccountSubtype::Inventory->value)->firstOrFail();
    $t->cogs = Account::query()->where('subtype', AccountSubtype::CostOfGoodsSold->value)->firstOrFail();
    $t->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $t->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $t->item = stockLedgerItem('Widget');
}

function stockLedgerItem(string $name): Item
{
    return Item::factory()->tracked()->create([
        'name' => $name,
        'income_account_id' => test()->income->id,
        'inventory_asset_account_id' => test()->inventory->id,
        'cogs_account_id' => test()->cogs->id,
    ]);
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $header
 */
function stockLedgerBill(array $lines, array $header = [], ?Bill $bill = null): Bill
{
    $posted = $bill?->journal_entry_id !== null;

    $bill = app(SaveBill::class)->handle($header + [
        'contact_id' => test()->vendor->id,
        'bill_date' => '2026-03-01',
        'lines' => array_map(fn (array $line): array => $line + [
            'item_id' => test()->item->id,
            'account_id' => test()->expense->id,
            'quantity' => '10',
            'unit_price_cents' => 1000,
        ], $lines),
    ], $bill);

    $posted ? app(BillPoster::class)->repost($bill->fresh()) : app(BillPoster::class)->post($bill->fresh());

    return $bill->fresh();
}

/**
 * @param  array<string, mixed>  $header
 * @param  array<string, mixed>  $line
 */
function stockLedgerInvoice(string $qty, array $header = [], ?Invoice $invoice = null, array $line = []): Invoice
{
    $posted = $invoice?->journal_entry_id !== null;

    $invoice = app(SaveInvoice::class)->handle($header + [
        'contact_id' => test()->customer->id,
        'invoice_date' => '2026-03-05',
        'lines' => [$line + [
            'item_id' => test()->item->id,
            'account_id' => test()->income->id,
            'quantity' => $qty,
            'unit_price_cents' => 5000,
        ]],
    ], $invoice);

    $posted ? app(InvoicePoster::class)->repost($invoice->fresh()) : app(InvoicePoster::class)->post($invoice->fresh());

    return $invoice->fresh();
}

function stockLedgerAdjust(string $qty, int $unitCents = 0): StockAdjustment
{
    $adjustment = StockAdjustment::create([
        'adjustment_no' => app(StockAdjustmentPoster::class)->nextAdjustmentNumber(test()->company),
        'adjustment_date' => '2026-03-03',
        'reason' => StockAdjustmentReason::Recount,
    ]);
    $adjustment->lines()->create(['item_id' => test()->item->id, 'qty_change' => $qty, 'unit_cost_cents' => $unitCents, 'line_order' => 0]);
    app(StockAdjustmentPoster::class)->post($adjustment->fresh('lines.item'));

    return $adjustment->fresh();
}

function stockLedgerBalance(Account $account): int
{
    return (int) JournalLine::query()->where('account_id', $account->id)->where('is_posted', true)
        ->get()->sum(fn (JournalLine $line): int => $line->debit_cents - $line->credit_cents);
}

/**
 * On hand, what it is worth, and the proof that the ledger says the same.
 *
 * @return array{0: float, 1: int}
 */
function stockLedgerState(): array
{
    $values = app(StockValuation::class)->byItem(test()->company);

    expect(array_sum(array_column($values, 'value_cents')))->toBe(stockLedgerBalance(test()->inventory), 'the stock is not worth what the inventory account holds');

    $item = test()->item->fresh();
    $own = $values[$item->id] ?? ['qty' => 0.0, 'value_cents' => 0];
    expect((float) $item->qty_on_hand_cached)->toBe($own['qty']);

    return [$own['qty'], $own['value_cents']];
}

afterEach(fn () => app()->forgetInstance('current_company'));

// ───────────────────────── What a receipt is worth ─────────────────────────

it('values a bill\'s stock at exactly what the bill cost', function (string $method) {
    stockLedgerOrg($method);

    // 3 for $10.00: $3.33 each, but worth $10.00.
    stockLedgerBill([['quantity' => '3', 'unit_price_cents' => 400, 'line_discount_cents' => 200]]);

    expect(stockLedgerState())->toBe([3.0, 1000])
        ->and(app(InventoryReportBuilder::class)->valuationSummary($this->company)['total_value_cents'])->toBe(1000);

    stockLedgerInvoice('2');
    stockLedgerInvoice('1');

    expect(stockLedgerState())->toBe([0.0, 0])
        ->and(stockLedgerBalance($this->cogs))->toBe(1000);
})->with(['weighted_average', 'fifo']);

it('counts tax that can\'t be claimed back in the cost of the stock', function (string $method) {
    stockLedgerOrg($method, Company::factory()->forCountry(Country::Canada, 'BC')->create());
    $pst = TaxCode::query()->where('code', 'PST-BC')->firstOrFail();

    // 1,000 at $0.50 plus 7% PST: 53.5 cents each.
    stockLedgerBill([['quantity' => '1000', 'unit_price_cents' => 50, 'tax_code_id' => $pst->id]]);

    expect(stockLedgerState())->toBe([1000.0, 53500]);

    stockLedgerInvoice('999');
    stockLedgerInvoice('1');

    expect(stockLedgerState())->toBe([0.0, 0]);
})->with(['weighted_average', 'fifo']);

it('splits a foreign bill\'s converted cost among its stock to the cent', function (string $method) {
    stockLedgerOrg($method);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $bolt = stockLedgerItem('Bolt');
    $this->vendor->update(['currency_code' => 'USD']);

    stockLedgerBill([
        ['quantity' => '7', 'unit_price_cents' => 333],
        ['item_id' => $bolt->id, 'quantity' => '3', 'unit_price_cents' => 101],
        ['quantity' => '1', 'unit_price_cents' => 1],
    ], ['fx_rate' => '1.3579']);

    stockLedgerState();
    stockLedgerInvoice('8');
    stockLedgerInvoice('3', line: ['item_id' => $bolt->id]);

    expect(stockLedgerState())->toBe([0.0, 0]);
})->with(['weighted_average', 'fifo']);

// ──────────────────── Editing a bill whose stock was sold ────────────────────

it('edits a bill without touching its stock when the stock doesn\'t change', function (string $method) {
    stockLedgerOrg($method);

    $bill = stockLedgerBill([['quantity' => '3', 'unit_price_cents' => 400, 'line_discount_cents' => 200], ['item_id' => null, 'quantity' => '1', 'unit_price_cents' => 2500]]);
    stockLedgerInvoice('2');
    $movement = StockMovement::query()->where('qty_change', '>', 0)->sole();
    $before = stockLedgerState();

    // A memo, the date, and a line that isn't stock.
    $bill = stockLedgerBill(
        [['quantity' => '3', 'unit_price_cents' => 400, 'line_discount_cents' => 200], ['item_id' => null, 'quantity' => '1', 'unit_price_cents' => 3000]],
        ['memo' => 'Corrected memo', 'bill_date' => '2026-03-02'],
        $bill,
    );

    expect(stockLedgerState())->toBe($before)
        ->and((int) $bill->total_cents)->toBe(4000)
        ->and(StockMovement::query()->count())->toBe(2);

    // The receipt follows its line, which the save wrote anew, and its date.
    $movement->refresh();
    expect($movement->source_line_id)->toBe($bill->lines()->whereNotNull('item_id')->value('id'))
        ->and($movement->movement_date->toDateString())->toBe('2026-03-02');
})->with(['weighted_average', 'fifo']);

it('refuses to change what a FIFO bill brought in once some of it was sold', function () {
    stockLedgerOrg('fifo');

    $bill = stockLedgerBill([[]]);
    stockLedgerInvoice('4');

    expect(fn () => stockLedgerBill([['unit_price_cents' => 1200]], bill: $bill))->toThrow(StockInUseException::class, 'Widget: 4 of 10');
    expect(fn () => stockLedgerBill([['quantity' => '12']], bill: $bill->fresh()))->toThrow(StockInUseException::class);
});

it('still changes a FIFO bill nothing was sold from', function () {
    stockLedgerOrg('fifo');

    $sold = stockLedgerBill([[]]);
    $other = stockLedgerBill([['unit_price_cents' => 2000]]);
    stockLedgerInvoice('10');

    stockLedgerBill([['quantity' => '6', 'unit_price_cents' => 2100]], bill: $other);

    expect(stockLedgerState())->toBe([6.0, 12600])
        ->and(fn () => app(BillPoster::class)->void($sold->fresh()))->toThrow(StockInUseException::class);
});

it('revalues what is left and books the rest to cost of goods sold when a sold bill is repriced', function () {
    stockLedgerOrg('weighted_average');

    $bill = stockLedgerBill([[]]);
    stockLedgerInvoice('5');

    $bill = stockLedgerBill([['unit_price_cents' => 1200]], bill: $bill);

    // Every unit cost $12.00: 5 left at $60.00, and 5 sold at $60.00.
    expect(stockLedgerState())->toBe([5.0, 6000])
        ->and($this->item->fresh()->unit_cost_cents_cached)->toBe(1200)
        ->and(stockLedgerBalance($this->cogs))->toBe(6000)
        ->and((int) $bill->journalEntry->lines()->where('account_id', $this->cogs->id)->value('debit_cents'))->toBe(1000);

    // Again, after more was sold, and then a memo.
    stockLedgerInvoice('2');
    $bill = stockLedgerBill([['unit_price_cents' => 900]], bill: $bill);
    expect(stockLedgerState())->toBe([3.0, 2700])
        ->and(stockLedgerBalance($this->cogs))->toBe(6300);

    $movements = StockMovement::query()->count();
    stockLedgerBill([['unit_price_cents' => 900]], ['memo' => 'Priced per their email'], $bill);
    expect(stockLedgerState())->toBe([3.0, 2700])
        ->and(stockLedgerBalance($this->cogs))->toBe(6300)
        ->and(StockMovement::query()->count())->toBe($movements);

    stockLedgerInvoice('3');
    expect(stockLedgerState())->toBe([0.0, 0])
        ->and(stockLedgerBalance($this->cogs))->toBe(9000);
});

it('reprices only its own units when they were sold together with others', function () {
    stockLedgerOrg('weighted_average');

    $bill = stockLedgerBill([[]]);
    stockLedgerBill([['unit_price_cents' => 2000]]);
    stockLedgerInvoice('10'); // at $15.00: 5 of each

    stockLedgerBill([['unit_price_cents' => 1200]], bill: $bill);

    // 5 at $12.00 and 5 at $20.00 are left.
    expect(stockLedgerState())->toBe([10.0, 16000])
        ->and(stockLedgerBalance($this->cogs))->toBe(16000);
});

it('lets a weighted-average bill bring in less, but not less than was sold', function () {
    stockLedgerOrg('weighted_average');

    $bill = stockLedgerBill([[]]);
    stockLedgerInvoice('5');

    $bill = stockLedgerBill([['quantity' => '8']], bill: $bill);
    expect(stockLedgerState())->toBe([3.0, 3000]);

    expect(fn () => stockLedgerBill([['quantity' => '4']], bill: $bill))->toThrow(StockInUseException::class, 'take 4 of Widget back out of stock, but the quantity on hand is 3');
});

it('leaves the stock of a bill an older version rounded alone when only its memo changes', function (string $method) {
    stockLedgerOrg($method);

    $bill = stockLedgerBill([['quantity' => '3', 'unit_price_cents' => 400, 'line_discount_cents' => 200]]);

    // As it used to be stored: 3 × $3.33.
    StockMovement::query()->update(['total_cost_cents' => 999]);
    StockLayer::query()->update(['value_remaining_cents' => null]);
    stockLedgerInvoice('1');
    $count = StockMovement::query()->count();

    $bill = stockLedgerBill([['quantity' => '3', 'unit_price_cents' => 400, 'line_discount_cents' => 200]], ['memo' => 'Corrected'], $bill);

    expect(StockMovement::query()->count())->toBe($count)
        ->and((int) StockMovement::query()->where('qty_change', '>', 0)->sole()->total_cost_cents)->toBe(999)
        ->and($bill->memo)->toBe('Corrected');
})->with(['weighted_average', 'fifo']);

// ───────────────────────────── Voiding a bill ─────────────────────────────

it('refuses to void a bill whose stock is no longer on hand', function (string $method) {
    stockLedgerOrg($method);

    $bill = stockLedgerBill([[]]);
    stockLedgerInvoice('10');

    expect(fn () => app(BillPoster::class)->void($bill))->toThrow(StockInUseException::class)
        ->and($bill->fresh()->status)->toBe(BillStatus::Posted)
        ->and(stockLedgerState())->toBe([0.0, 0]);
})->with(['weighted_average', 'fifo']);

it('voids the sale and then the bill', function (string $method) {
    stockLedgerOrg($method);

    $bill = stockLedgerBill([[]]);
    $invoice = stockLedgerInvoice('10');

    app(InvoicePoster::class)->void($invoice);
    app(BillPoster::class)->void($bill->fresh());

    expect(stockLedgerState())->toBe([0.0, 0])
        ->and(stockLedgerBalance($this->cogs))->toBe(0);
})->with(['weighted_average', 'fifo']);

it('voids a weighted-average bill while enough is on hand, and leaves the rest at its own cost', function () {
    stockLedgerOrg('weighted_average');

    $bill = stockLedgerBill([[]]);
    stockLedgerBill([['unit_price_cents' => 2000]]);
    stockLedgerInvoice('5'); // at $15.00

    app(BillPoster::class)->void($bill);

    // Only the $20.00 stock was ever bought: 5 left, 5 sold.
    expect(stockLedgerState())->toBe([5.0, 10000])
        ->and(stockLedgerBalance($this->cogs))->toBe(10000)
        ->and($bill->fresh()->journalEntry->reversedBy->isBalanced())->toBeTrue();

    // And the next receipt averages against what is really there.
    stockLedgerBill([['quantity' => '5', 'unit_price_cents' => 1000]]);
    expect($this->item->fresh()->unit_cost_cents_cached)->toBe(1500);
});

it('leaves no value behind when voiding a bill takes the last units', function () {
    stockLedgerOrg('weighted_average');

    $bill = stockLedgerBill([[]]);
    stockLedgerBill([['unit_price_cents' => 2000]]);
    stockLedgerInvoice('10');

    app(BillPoster::class)->void($bill);

    expect(stockLedgerState())->toBe([0.0, 0])
        ->and(stockLedgerBalance($this->cogs))->toBe(20000);
});

it('voids a bill that was repriced after a sale', function () {
    stockLedgerOrg('weighted_average');

    stockLedgerBill([['quantity' => '20', 'unit_price_cents' => 3000]]);
    $bill = stockLedgerBill([[]]);
    stockLedgerInvoice('6');
    $bill = stockLedgerBill([['unit_price_cents' => 1200]], bill: $bill);

    app(BillPoster::class)->void($bill);

    expect(stockLedgerState())->toBe([14.0, 42000])
        ->and(stockLedgerBalance($this->cogs))->toBe(18000);
});

it('voids a stock adjustment only while its stock is on hand', function (string $method) {
    stockLedgerOrg($method);

    $adjustment = stockLedgerAdjust('10', 700);
    $invoice = stockLedgerInvoice('3');

    expect(fn () => app(StockAdjustmentPoster::class)->void($adjustment))->toThrow(StockInUseException::class);

    app(InvoicePoster::class)->void($invoice);
    app(StockAdjustmentPoster::class)->void($adjustment->fresh());

    expect(stockLedgerState())->toBe([0.0, 0]);
})->with(['weighted_average', 'fifo']);

// ──────────────────────────── Editing a sale ────────────────────────────

it('returns an edited sale\'s stock once when it is voided', function (string $method) {
    stockLedgerOrg($method);
    stockLedgerBill([['quantity' => '100', 'unit_price_cents' => 500]]);

    $invoice = stockLedgerInvoice('20');
    $invoice = stockLedgerInvoice('25', invoice: $invoice);
    $invoice = stockLedgerInvoice('30', invoice: $invoice);
    expect(stockLedgerState())->toBe([70.0, 35000]);

    app(InvoicePoster::class)->void($invoice);

    expect(stockLedgerState())->toBe([100.0, 50000])
        ->and((float) StockMovement::query()->sum('qty_change'))->toBe(100.0);
})->with(['weighted_average', 'fifo']);

it('returns an edited sales receipt\'s stock once when it is voided', function (string $method) {
    stockLedgerOrg($method);
    stockLedgerBill([['quantity' => '100', 'unit_price_cents' => 500]]);

    $undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $save = fn (string $qty, $receipt = null) => app(SaveSalesReceipt::class)->handle([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-03-05',
        'deposit_to_account_id' => $undeposited->id,
        'lines' => [['item_id' => $this->item->id, 'account_id' => $this->income->id, 'quantity' => $qty, 'unit_price_cents' => 900]],
    ], $receipt);

    $receipt = $save('20');
    app(SalesReceiptPoster::class)->post($receipt->fresh());
    $receipt = $save('30', $receipt->fresh());
    app(SalesReceiptPoster::class)->repost($receipt->fresh());
    expect(stockLedgerState())->toBe([70.0, 35000]);

    app(SalesReceiptPoster::class)->void($receipt->fresh());

    expect(stockLedgerState())->toBe([100.0, 50000]);
})->with(['weighted_average', 'fifo']);

it('keeps the cost a sale went out at when an edit doesn\'t change what was sold', function (string $method) {
    stockLedgerOrg($method);
    stockLedgerBill([[]]);
    $invoice = stockLedgerInvoice('5');
    stockLedgerBill([['unit_price_cents' => 3000]]);

    stockLedgerInvoice('5', ['memo' => 'Corrected memo'], $invoice);

    expect(stockLedgerBalance($this->cogs))->toBe(5000)
        ->and(stockLedgerState())->toBe([15.0, 35000]);
})->with(['weighted_average', 'fifo']);

// ─────────────────────── Items with stock on hand ───────────────────────

it('keeps an item with stock on hand an Inventory item', function () {
    stockLedgerOrg('weighted_average');
    stockLedgerBill([[]]);

    $service = ['name' => 'Widget', 'type' => ItemType::Service->value, 'income_account_id' => $this->income->id];

    expect(fn () => app(SaveItem::class)->handle($service, $this->item->fresh()))
        ->toThrow(ValidationException::class, 'This item still has 10 in stock');

    stockLedgerInvoice('10');
    app(SaveItem::class)->handle($service, $this->item->fresh());

    expect($this->item->fresh()->track_inventory)->toBeFalse();
});

it('keeps an item\'s inventory account while it has stock', function () {
    stockLedgerOrg('weighted_average');
    stockLedgerBill([[]]);
    $other = Account::create(['name' => 'Other stock', 'is_active' => true, 'subtype' => AccountSubtype::Inventory, 'type' => AccountSubtype::Inventory->type(), 'normal_balance' => AccountSubtype::Inventory->type()->normalBalance(), 'code' => '1499']);

    $save = fn (array $data) => app(SaveItem::class)->handle($data + ['name' => 'Widget', 'income_account_id' => $this->income->id], $this->item->fresh());

    expect(fn () => $save(['inventory_asset_account_id' => $other->id]))->toThrow(ValidationException::class, 'another inventory account');

    // An update that leaves the accounts out keeps them.
    expect($save(['default_price_cents' => 1500]))
        ->inventory_asset_account_id->toBe($this->inventory->id)
        ->cogs_account_id->toBe($this->cogs->id);

    stockLedgerInvoice('10');
    expect($save(['inventory_asset_account_id' => $other->id])->inventory_asset_account_id)->toBe($other->id);
});

it('still edits an old bill and an old sale of an item that is no longer tracked', function (string $method) {
    stockLedgerOrg($method);
    $bill = stockLedgerBill([[]]);
    $invoice = stockLedgerInvoice('10');
    app(SaveItem::class)->handle(['name' => 'Widget', 'type' => ItemType::Service->value, 'income_account_id' => $this->income->id], $this->item->fresh());

    $bill = stockLedgerBill([[]], ['memo' => 'Corrected'], $bill);
    stockLedgerInvoice('10', ['memo' => 'Corrected'], $invoice);

    expect(stockLedgerState())->toBe([0.0, 0])
        ->and(stockLedgerBalance($this->cogs))->toBe(10000)
        ->and($bill->memo)->toBe('Corrected');
})->with(['weighted_average', 'fifo']);

// ───────────────────────────── integrity:check ─────────────────────────────

it('warns, without failing, when stock is not worth what its account holds', function (string $method) {
    stockLedgerOrg($method);
    stockLedgerBill([['quantity' => '3', 'unit_price_cents' => 400, 'line_discount_cents' => 200]]);

    $this->artisan('integrity:check', ['company' => $this->company->id, '--no-alert' => true])
        ->doesntExpectOutputToContain('Warning')
        ->assertSuccessful();

    // As an older version left it: 3 × $3.33.
    app()->instance('current_company', $this->company);
    StockMovement::query()->update(['total_cost_cents' => 999]);
    StockLayer::query()->update(['value_remaining_cents' => null]);

    expect(Artisan::call('integrity:check', ['company' => $this->company->id, '--fix' => true, '--no-alert' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('holds 10.00 but the stock in it is worth 9.99, a difference of 0.01', 'Ledger integrity OK');

    // Reported, never repaired.
    app()->instance('current_company', $this->company);
    expect((int) StockMovement::query()->sole()->total_cost_cents)->toBe(999);
})->with(['weighted_average', 'fifo']);

// ─────────────────────────── In the app and the API ───────────────────────────

it('says why on the item form, the adjustments list and the bill', function () {
    stockLedgerOrg('weighted_average');
    $this->item->update(['type' => ItemType::Inventory]);
    $bill = stockLedgerBill([[]]);
    $adjustment = stockLedgerAdjust('10', 700);
    stockLedgerInvoice('15');
    actAsCompanyOwner($this->company);

    Livewire::test('pages::settings.lists.items', ['company' => $this->company])
        ->call('openEdit', $this->item->id)
        ->set('f_type', ItemType::Service->value)
        ->call('save')
        ->assertHasErrors(['f_type'])
        ->assertSee('This item still has 5 in stock');

    Livewire::test('pages::inventory.adjustments', ['company' => $this->company])->call('void', $adjustment->id)->assertOk();
    Livewire::test('pages::bills.show', ['company' => $this->company, 'bill' => $bill])->call('void')->assertNoRedirect();

    expect($adjustment->fresh()->voided_at)->toBeNull()
        ->and($bill->fresh()->status)->toBe(BillStatus::Posted);
});

it('shows what the stock is worth to the cent', function (string $method) {
    stockLedgerOrg($method);
    stockLedgerBill([['quantity' => '3', 'unit_price_cents' => 400, 'line_discount_cents' => 200]]);
    actAsCompanyOwner($this->company);

    Livewire::test('pages::inventory.index', ['company' => $this->company])
        ->assertSee('3.33')
        ->assertSee('10.00')
        ->assertDontSee('9.99');

    Livewire::test('pages::reports.inventory-valuation', ['company' => $this->company])
        ->assertSeeHtml('data-test="valuation-total">10.00')
        ->assertDontSee('9.99');
})->with(['weighted_average', 'fifo']);

it('answers the API with insufficient-stock when a sold bill is voided or repriced', function () {
    stockLedgerOrg('fifo');
    $bill = stockLedgerBill([[]]);
    stockLedgerInvoice('4');
    ['plaintext' => $key] = CompanyApiKey::mint($this->company, 'Test');
    $headers = ['Authorization' => "Bearer {$key}"];

    $this->postJson("/api/v1/bills/{$bill->id}/void", [], $headers)
        ->assertStatus(422)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'insufficient-stock'));

    $payload = fn (int $cents): array => [
        'contact_id' => $this->vendor->id,
        'bill_date' => '2026-03-01',
        'memo' => 'From the API',
        'lines' => [['item_id' => $this->item->id, 'account_id' => $this->expense->id, 'quantity' => 10, 'unit_price_cents' => $cents]],
    ];

    $this->putJson("/api/v1/bills/{$bill->id}", $payload(1100), $headers)->assertStatus(422);
    $this->putJson("/api/v1/bills/{$bill->id}", $payload(1000), $headers)->assertOk()->assertJsonPath('data.memo', 'From the API');

    app()->instance('current_company', $this->company);
    expect(stockLedgerState())->toBe([6.0, 6000]);
});
