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
use App\Exceptions\Deletion\DeletionBlockedException;
use App\Exceptions\Inventory\StockInUseException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\StockAdjustment;
use App\Models\StockLayer;
use App\Models\StockMovement;
use App\Models\TaxCode;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Inventory\StockValuation;
use App\Services\Inventory\WeightedAverageCostingService;
use App\Services\Posting\BillPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\StockAdjustmentPoster;
use App\Services\Reporting\InventoryReportBuilder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\Inventory\OldVersion;
use Tests\Support\ShowsLocks;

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

/**
 * A posted invoice of several lines, or the same one with another memo.
 *
 * @param  list<array<string, mixed>>  $lines
 */
function stockLedgerSale(array $lines, ?Invoice $invoice = null): Invoice
{
    $posted = $invoice !== null;
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => test()->customer->id,
        'invoice_date' => '2026-03-05',
        'memo' => $posted ? 'Corrected' : null,
        'lines' => array_map(fn (array $line): array => $line + ['item_id' => test()->item->id, 'account_id' => test()->income->id, 'quantity' => '1', 'unit_price_cents' => 5000], $lines),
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

/**
 * Make the movements there are look like an older version wrote them: without
 * the accounts they were posted to.
 */
function stockLedgerFromOldVersion(): void
{
    StockMovement::query()->update(['inventory_account_id' => null, 'cogs_account_id' => null]);
}

function stockLedgerAccount(string $code, string $name, AccountSubtype $subtype = AccountSubtype::Inventory): Account
{
    return Account::create(['code' => $code, 'name' => $name, 'is_active' => true, 'subtype' => $subtype, 'type' => $subtype->type(), 'normal_balance' => $subtype->type()->normalBalance()]);
}

/** Move an amount between two accounts with a journal entry. */
function stockLedgerJournal(Account $debit, Account $credit, int $cents): void
{
    $entry = JournalEntry::create(['entry_no' => 'JE-9'.JournalEntry::query()->max('id'), 'entry_date' => '2026-03-31', 'memo' => 'Correct inventory']);
    $entry->lines()->create(['account_id' => $debit->id, 'debit_cents' => $cents, 'credit_cents' => 0, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => $credit->id, 'debit_cents' => 0, 'credit_cents' => $cents, 'line_order' => 1]);
    app(JournalPoster::class)->post($entry->fresh());
}

/** What integrity:check says about the stock, and that it passes. */
function stockLedgerCheck(): string
{
    expect(Artisan::call('integrity:check', ['company' => test()->company->id, '--no-alert' => true]))->toBe(0);
    app()->instance('current_company', test()->company);

    return Artisan::output();
}

/**
 * The books of an older version that sold at an average nobody paid: 10 bought
 * at $10.00, 5 sold, the bill's memo corrected, and then $qty more sold at
 * the $20.00 each that left behind.
 */
function stockLedgerDistorted(string $qty): void
{
    $bill = stockLedgerBill([[]]);
    stockLedgerInvoice('5');
    $first = StockMovement::query()->where('journal_entry_id', $bill->journal_entry_id)->sole();
    $first->writeReversal();
    StockMovement::create($first->only(['company_id', 'item_id', 'movement_date', 'qty_change', 'unit_cost_cents', 'total_cost_cents', 'source_type', 'source_id', 'journal_entry_id']));

    $sale = stockLedgerInvoice($qty);
    $cents = (int) $qty * 2000;
    StockMovement::query()->where('journal_entry_id', $sale->journal_entry_id)->update(['unit_cost_cents' => 2000, 'total_cost_cents' => -$cents]);
    JournalLine::query()->where('journal_entry_id', $sale->journal_entry_id)->where('memo', 'COGS')->update(['debit_cents' => $cents]);
    JournalLine::query()->where('journal_entry_id', $sale->journal_entry_id)->where('memo', 'Inventory consumed')->update(['credit_cents' => $cents]);
    Account::query()->whereIn('id', [test()->inventory->id, test()->cogs->id])->get()->each->recomputeBalance();
    stockLedgerFromOldVersion();
}

/**
 * The books of an older version that voided a bill whose stock was sold: 10
 * bought at $10.00, 5 sold, the bill voided, and -5 on hand.
 */
function stockLedgerBelowZero(): void
{
    $bill = stockLedgerBill([[]]);
    stockLedgerInvoice('5');
    stockLedgerVoidAnyway($bill);

    expect(stockLedgerState())->toBe([-5.0, -5000]);
}

/** Void a bill like an older version did, whatever is left of its stock. */
function stockLedgerVoidAnyway(Bill $bill): void
{
    app(JournalPoster::class)->void($bill->journalEntry);
    StockMovement::query()->where('journal_entry_id', $bill->journal_entry_id)->sole()->writeReversal();
    $bill->forceFill(['status' => BillStatus::Void, 'voided_at' => now()])->save();
    app(WeightedAverageCostingService::class)->recomputeItemFromMovements(test()->item->fresh());
    stockLedgerFromOldVersion();
}

/** Save the item with other data, as its form and the API do. */
function stockLedgerSaveItem(array $data): Item
{
    return app(SaveItem::class)->handle($data + ['name' => 'Widget', 'income_account_id' => test()->income->id], test()->item->fresh());
}

/** @return array{0: int, 1: int} what the inventory and cost of goods sold accounts hold */
function stockLedgerAccounts(): array
{
    return [stockLedgerBalance(test()->inventory), stockLedgerBalance(test()->cogs)];
}

/**
 * The tables a write reads for update or writes to, in order.
 *
 * @return list<string> such as "lock items" and "insert stock_movements"
 */
function stockLedgerLocks(Closure $write): array
{
    ShowsLocks::inQueryLog();
    $log = [];

    DB::listen(function ($query) use (&$log): void {
        if (preg_match('/^(select|insert|update|delete)\b.*?\b(?:from|into|update)?\s*[`"](\w+)[`"]/is', $query->sql, $verb)
            && preg_match('/\b(?:from|into|update)\s+[`"](\w+)[`"]/i', $query->sql, $table)
            && (strtolower($verb[1]) !== 'select' || str_contains(strtolower($query->sql), 'for update'))) {
            $log[] = (strtolower($verb[1]) === 'select' ? 'lock' : strtolower($verb[1])).' '.$table[1];
        }
    });

    $write();

    return $log;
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
    stockLedgerFromOldVersion();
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

// ─────────────── Several corrections of the same stock, one after another ───────────────

it('is right after a bill is voided and the price of another corrected', function () {
    stockLedgerOrg('weighted_average');

    $first = stockLedgerBill([[]]);
    stockLedgerInvoice('5');
    $typo = stockLedgerBill([['unit_price_cents' => 10000]]);
    stockLedgerBill([[]]);

    app(BillPoster::class)->void($first);
    stockLedgerBill([[]], bill: $typo);

    // Everything there ever was cost $10.00.
    expect(stockLedgerState())->toBe([15.0, 15000])
        ->and(stockLedgerBalance($this->cogs))->toBe(5000);
});

it('leaves nothing behind when several bills are voided', function () {
    stockLedgerOrg('weighted_average');

    stockLedgerBill([[]]);
    $second = stockLedgerBill([['unit_price_cents' => 3000]]);
    stockLedgerInvoice('10');
    $third = stockLedgerBill([['unit_price_cents' => 1500]]);

    app(BillPoster::class)->void($second);
    expect(stockLedgerState())->toBe([10.0, 15000]);

    app(BillPoster::class)->void($third);
    expect(stockLedgerState())->toBe([0.0, 0])
        ->and(stockLedgerBalance($this->cogs))->toBe(10000);
});

it('brings a voided sale\'s stock back at what it cost, not at a price corrected since', function () {
    stockLedgerOrg('weighted_average');

    $typo = stockLedgerBill([['unit_price_cents' => 10000]]);
    $invoice = stockLedgerInvoice('5');
    stockLedgerBill([[]], bill: $typo);
    expect(stockLedgerState())->toBe([5.0, 5000]);

    app(InvoicePoster::class)->void($invoice);

    expect(stockLedgerState())->toBe([10.0, 10000])
        ->and(stockLedgerBalance($this->cogs))->toBe(0)
        ->and($invoice->fresh()->journalEntry->reversedBy->isBalanced())->toBeTrue();
});

it('returns a sale\'s stock to what is left when the bill it came from was voided', function () {
    stockLedgerOrg('weighted_average');

    $first = stockLedgerBill([[]]);
    $invoice = stockLedgerInvoice('5');
    $second = stockLedgerBill([[]]);
    app(BillPoster::class)->void($first);
    app(InvoicePoster::class)->void($invoice);
    expect(stockLedgerState())->toBe([10.0, 10000]);

    // Nothing is sold now, so a new price is all in the stock.
    stockLedgerBill([['unit_price_cents' => 2000]], bill: $second);
    expect(stockLedgerState())->toBe([10.0, 20000])
        ->and(stockLedgerBalance($this->cogs))->toBe(0);
});

it('corrects the cost of an edited sale whose bill was corrected since', function () {
    stockLedgerOrg('weighted_average');

    $typo = stockLedgerBill([['unit_price_cents' => 10000]]);
    $invoice = stockLedgerInvoice('5');
    stockLedgerBill([[]], bill: $typo);

    $invoice = stockLedgerInvoice('3', invoice: $invoice);
    expect(stockLedgerState())->toBe([7.0, 7000])
        ->and(stockLedgerBalance($this->cogs))->toBe(3000);

    // The correction stays on the sale when only its memo changes, and goes with it.
    $invoice = stockLedgerInvoice('3', ['memo' => 'Corrected'], $invoice);
    expect(stockLedgerState())->toBe([7.0, 7000])
        ->and(stockLedgerBalance($this->cogs))->toBe(3000);

    app(InvoicePoster::class)->void($invoice);
    expect(stockLedgerState())->toBe([10.0, 10000])
        ->and(stockLedgerBalance($this->cogs))->toBe(0);
});

// ─────────────────────── Books from an older version ───────────────────────

it('doesn\'t bring back a difference that a journal entry already corrected', function () {
    stockLedgerOrg('weighted_average');
    stockLedgerDistorted('5');
    expect(stockLedgerBalance($this->inventory))->toBe(-5000)
        ->and(stockLedgerCheck())->toContain('holds -50.00 but the stock in it is worth 0.00');

    stockLedgerJournal($this->inventory, $this->cogs, 5000);
    expect(stockLedgerCheck())->not->toContain('Warning');

    // Nothing on hand was worth nothing, so the next purchase costs what it costs.
    stockLedgerBill([[]], ['bill_date' => '2026-04-01']);
    expect(stockLedgerState())->toBe([10.0, 10000])
        ->and($this->item->fresh()->unit_cost_cents_cached)->toBe(1000);

    stockLedgerInvoice('10', ['invoice_date' => '2026-04-02']);
    expect(stockLedgerState())->toBe([0.0, 0])
        ->and(stockLedgerCheck())->not->toContain('Warning');
});

it('values old stock at what was paid for it, not at what was posted', function () {
    stockLedgerOrg('weighted_average');
    stockLedgerDistorted('4');

    // 10 bought at $10.00 and 9 sold: the one left is worth $10.00, though the account holds -$30.00.
    expect(app(StockValuation::class)->byItem($this->company)[$this->item->id])->toBe(['qty' => 1.0, 'value_cents' => 1000])
        ->and(stockLedgerCheck())->toContain('holds -30.00 but the stock in it is worth 10.00, a difference of -40.00');

    // So a recount can take it out, and the difference stays what it was.
    stockLedgerAdjust('-1');
    expect((float) $this->item->fresh()->qty_on_hand_cached)->toBe(0.0)
        ->and(stockLedgerBalance($this->inventory))->toBe(-4000);

    stockLedgerJournal($this->inventory, $this->cogs, 4000);
    expect(stockLedgerCheck())->not->toContain('Warning');
});

it('voids an old sale by reversing what it posted, and nothing else', function () {
    stockLedgerOrg('weighted_average');
    stockLedgerDistorted('5');
    $sale = Invoice::query()->latest('id')->first();

    app(InvoicePoster::class)->void($sale);

    // The $20.00 each it was sold at goes back with it, and with it the difference.
    expect($sale->fresh()->journalEntry->reversedBy->lines()->count())->toBe($sale->journalEntry->lines()->count())
        ->and(stockLedgerState())->toBe([5.0, 5000])
        ->and(stockLedgerBalance($this->cogs))->toBe(5000);
});

it('undoes an old sale whose bill was corrected since at what it posted', function (string $method) {
    stockLedgerOrg($method);

    // 10 bought at $100.00 by mistake and 5 sold, then the price corrected to $10.00.
    [$bill, $sale] = OldVersion::run(function () use ($method): array {
        $bill = stockLedgerBill([['unit_price_cents' => 10000]]);

        // FIFO never let a price change once stock was sold.
        return $method === 'fifo' ? [$bill, stockLedgerInvoice('5')] : [$bill, stockLedgerInvoice('5'), stockLedgerBill([[]], bill: $bill)];
    });
    $cost = $method === 'fifo' ? 10000 : 1000;

    app(InvoicePoster::class)->void($sale);
    expect(stockLedgerAccounts())->toBe([10 * $cost, 0])
        ->and($sale->fresh()->journalEntry->reversedBy->lines()->count())->toBe($sale->journalEntry->lines()->count());

    app(BillPoster::class)->void($bill->fresh());
    expect(stockLedgerAccounts())->toBe([0, 0]);
})->with(['weighted_average', 'fifo']);

it('changes the quantity of an old sale whose bill was corrected since', function () {
    stockLedgerOrg('weighted_average');
    $sale = OldVersion::run(function (): Invoice {
        $bill = stockLedgerBill([['unit_price_cents' => 10000]]);
        $sale = stockLedgerInvoice('5');
        stockLedgerBill([[]], bill: $bill);

        return $sale;
    });
    expect(stockLedgerAccounts())->toBe([-40000, 50000]);

    stockLedgerInvoice('4', invoice: $sale);

    expect(stockLedgerAccounts())->toBe([6000, 4000])
        ->and(stockLedgerState())->toBe([6.0, 6000]);
});

it('gives an old sale\'s correction back when a journal entry had made it already', function () {
    stockLedgerOrg('weighted_average');
    stockLedgerDistorted('5');
    stockLedgerJournal($this->inventory, $this->cogs, 5000);

    // The sale takes back the $100.00 it posted, so the $50.00 correction has to go as well.
    app(InvoicePoster::class)->void(Invoice::query()->latest('id')->first());

    expect(stockLedgerCheck())->toContain('holds 100.00 but the stock in it is worth 50.00, a difference of 50.00', 'Voiding or changing a sale from before 1.6.0');

    stockLedgerJournal($this->cogs, $this->inventory, 5000);
    expect(stockLedgerCheck())->not->toContain('Warning');
});

it('brings an item an older version let go below zero back to zero', function (string $how) {
    stockLedgerOrg('weighted_average');
    stockLedgerBelowZero();

    // 5 sold at $10.00 turn out to have cost $12.00.
    $how === 'bill'
        ? stockLedgerBill([['quantity' => '5', 'unit_price_cents' => 1200]])
        : stockLedgerAdjust('5', 1200);

    expect(stockLedgerState())->toBe([0.0, 0])
        ->and(stockLedgerBalance($this->cogs))->toBe($how === 'bill' ? 6000 : 0);
})->with(['bill', 'recount']);

it('deletes a voided bill though the item is below zero', function () {
    stockLedgerOrg('weighted_average');
    stockLedgerBelowZero();
    $bill = stockLedgerBill([[]], ['bill_date' => '2026-03-10']);
    stockLedgerVoidAnyway($bill);

    // Voided, it holds no stock: deleting it takes none away.
    app(TransactionDeleter::class)->delete($bill->fresh());

    expect(Bill::withTrashed()->whereKey($bill->id)->exists())->toBeFalse()
        ->and(stockLedgerState())->toBe([-5.0, -5000]);
});

it('deletes a voided sale whose stock an older version returned more than once', function (string $method) {
    stockLedgerOrg($method);
    stockLedgerBill([[]]);
    $invoice = stockLedgerInvoice('8');
    $first = StockMovement::query()->where('qty_change', '<', 0)->sole();
    $invoice = stockLedgerInvoice('7', invoice: $invoice);
    $invoice = stockLedgerInvoice('6', invoice: $invoice);
    app(InvoicePoster::class)->void($invoice);

    // Every void and edit undid the first version again.
    foreach (range(1, 2) as $_) {
        StockMovement::create(['movement_date' => '2026-03-06', 'qty_change' => 8, 'unit_cost_cents' => 1000, 'total_cost_cents' => 8000, 'reversal_of_movement_id' => $first->id] + $first->only(['company_id', 'item_id', 'source_type', 'source_id', 'journal_entry_id']));
    }
    stockLedgerFromOldVersion();

    app(TransactionDeleter::class)->delete($invoice->fresh());

    expect(Invoice::withTrashed()->whereKey($invoice->id)->exists())->toBeFalse()
        ->and(stockLedgerState())->toBe([10.0, 10000]);
})->with(['weighted_average', 'fifo']);

it('posts and voids an adjustment of stock that is worth nothing', function (string $method) {
    stockLedgerOrg($method);

    // Free samples in, and one of them broken.
    $samples = stockLedgerAdjust('3');
    $broken = stockLedgerAdjust('-1');
    expect(stockLedgerState())->toBe([2.0, 0])
        ->and($broken->journalEntry->is_posted)->toBeTrue();

    app(StockAdjustmentPoster::class)->void($broken);
    app(StockAdjustmentPoster::class)->void($samples->fresh());
    expect(stockLedgerState())->toBe([0.0, 0]);
})->with(['weighted_average', 'fifo']);

// ─────────────────────────── The accounts of an edit ───────────────────────────

it('keeps the accounts a document was posted to when the item\'s accounts changed', function (string $method, bool $old) {
    stockLedgerOrg($method);
    $bill = stockLedgerBill([[]]);
    $invoice = stockLedgerInvoice('4');
    $receipt = stockLedgerAdjust('1', 1000);
    $before = stockLedgerState();

    // An older version let the inventory account change with stock on hand too.
    $otherStock = stockLedgerAccount('1499', 'Other stock');
    $otherCost = stockLedgerAccount('5099', 'Other cost', AccountSubtype::CostOfGoodsSold);
    $this->item->update(['cogs_account_id' => $otherCost->id]);
    if ($old) {
        $this->item->update(['inventory_asset_account_id' => $otherStock->id]);
        stockLedgerFromOldVersion();
    }

    stockLedgerBill([[]], ['memo' => 'Corrected'], $bill);
    $invoice = stockLedgerInvoice('4', ['memo' => 'Corrected'], $invoice);

    expect(stockLedgerState())->toBe($before)
        ->and(stockLedgerBalance($otherStock))->toBe(0)
        ->and(stockLedgerBalance($otherCost))->toBe(0)
        ->and(stockLedgerBalance($this->cogs))->toBe(3000);

    // Nor does voiding use the new ones.
    app(InvoicePoster::class)->void($invoice);
    app(StockAdjustmentPoster::class)->void($receipt);
    expect(stockLedgerState())->toBe([10.0, 10000])
        ->and(stockLedgerBalance($otherCost))->toBe(0);
})->with(['weighted_average', 'fifo'])->with(['posted now' => false, 'posted by an older version' => true]);

it('keeps the accounts of several items on an old bill and an old sale apart', function () {
    stockLedgerOrg('weighted_average');
    $otherStock = stockLedgerAccount('1499', 'Other stock');
    $otherCost = stockLedgerAccount('5099', 'Other cost', AccountSubtype::CostOfGoodsSold);
    $bolt = stockLedgerItem('Bolt');
    $bolt->update(['inventory_asset_account_id' => $otherStock->id, 'cogs_account_id' => $otherCost->id]);

    $lines = [[], ['item_id' => $bolt->id, 'quantity' => '4']];
    $bill = stockLedgerBill($lines);
    $receipt = app(SaveSalesReceipt::class);
    $sell = fn ($existing = null) => $receipt->handle([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-03-05',
        'memo' => $existing === null ? null : 'Corrected',
        'deposit_to_account_id' => Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->value('id'),
        'lines' => array_map(fn (Item $item): array => ['item_id' => $item->id, 'account_id' => $this->income->id, 'quantity' => $item->is($bolt) ? '1' : '2', 'unit_price_cents' => 900], [$this->item, $bolt]),
    ], $existing);
    $sale = $sell();
    app(SalesReceiptPoster::class)->post($sale->fresh());
    stockLedgerFromOldVersion();

    // The widget is moved to the accounts the bolt already uses.
    $this->item->update(['inventory_asset_account_id' => $otherStock->id, 'cogs_account_id' => $otherCost->id]);
    $moved = stockLedgerAccount('1599', 'Third stock');
    $bolt->update(['inventory_asset_account_id' => $moved->id]);
    $balances = fn (): array => array_map(stockLedgerBalance(...), [$this->inventory, $otherStock, $moved, $this->cogs, $otherCost]);
    $before = $balances();

    stockLedgerBill($lines, ['memo' => 'Corrected'], $bill);
    $sale = $sell($sale->fresh());
    app(SalesReceiptPoster::class)->repost($sale->fresh());

    expect(array_sum($balances()))->toBe(array_sum($before))
        ->and($balances()[2])->toBe(0);
});

it('leaves the accounts of an old sale alone when another item on it uses the new one', function (string $method, array $accounts) {
    stockLedgerOrg($method);
    $other = stockLedgerAccount('1499', 'Other stock');
    $otherCost = stockLedgerAccount('5099', 'Other cost', AccountSubtype::CostOfGoodsSold);
    $gadget = stockLedgerItem('Gadget');
    $changed = array_intersect_key(['inventory_asset_account_id' => $other->id, 'cogs_account_id' => $otherCost->id], array_flip($accounts));
    $gadget->update($changed);

    $sold = [['quantity' => '4'], ['item_id' => $gadget->id, 'quantity' => '1']];
    [$bill, $sale] = OldVersion::run(function () use ($gadget, $sold): array {
        $bill = stockLedgerBill([[], ['item_id' => $gadget->id, 'unit_price_cents' => 300]]);

        return [$bill, stockLedgerSale($sold)];
    });
    $this->item->update($changed);
    $balances = fn (): array => array_map(stockLedgerBalance(...), [$this->inventory, $other, $this->cogs, $otherCost]);
    $before = $balances();

    stockLedgerBill([[], ['item_id' => $gadget->id, 'unit_price_cents' => 300]], ['memo' => 'Corrected'], $bill);
    stockLedgerSale($sold, $sale);

    expect($balances())->toBe($before);
})->with(['weighted_average', 'fifo'])->with([
    'cost of goods sold' => [['cogs_account_id']],
    'inventory' => [['inventory_asset_account_id']],
    'both' => [['inventory_asset_account_id', 'cogs_account_id']],
]);

it('keeps the stock of an old bill in its inventory account when the bill changes', function (string $method, bool $freight) {
    stockLedgerOrg($method);
    $bolt = stockLedgerItem('Bolt');
    $lines = [['quantity' => '4'], ['item_id' => $bolt->id, 'quantity' => '4']];
    $bill = OldVersion::run(fn (): Bill => stockLedgerBill($lines));
    $payable = Account::query()->findOrFail(JournalLine::query()->where('journal_entry_id', $bill->journal_entry_id)->where('credit_cents', '>', 0)->value('account_id'));

    // Another $40.00: the bolts at $20.00 each, or freight charged to the inventory account.
    stockLedgerBill($freight
        ? [...$lines, ['item_id' => null, 'account_id' => $this->inventory->id, 'quantity' => '1', 'unit_price_cents' => 4000]]
        : [$lines[0], ['item_id' => $bolt->id, 'quantity' => '4', 'unit_price_cents' => 2000]], bill: $bill);

    expect([stockLedgerBalance($this->inventory), stockLedgerBalance($payable)])->toBe([12000, -12000])
        ->and(JournalLine::query()->where('account_id', $payable->id)->where('debit_cents', '>', 0)->exists())->toBeFalse();
})->with(['weighted_average', 'fifo'])->with(['a price' => false, 'freight' => true]);

it('finds the account of an old bill\'s item that has another account now', function (string $method) {
    stockLedgerOrg($method);
    $other = stockLedgerAccount('1499', 'Other stock');
    $gizmo = stockLedgerItem('Gizmo');
    $gizmo->update(['inventory_asset_account_id' => $other->id]);

    // Both $40.00: a gizmo in the other account, and a widget in the first, all of them sold.
    $bill = OldVersion::run(function () use ($gizmo): Bill {
        $bill = stockLedgerBill([['item_id' => $gizmo->id, 'quantity' => '4'], ['quantity' => '4']]);
        stockLedgerInvoice('4');

        return $bill;
    });
    stockLedgerSaveItem(['inventory_asset_account_id' => $other->id]);

    stockLedgerBill([['item_id' => $gizmo->id, 'quantity' => '4', 'unit_price_cents' => 1250], ['quantity' => '4']], bill: $bill);

    expect([stockLedgerBalance($this->inventory), stockLedgerBalance($other)])->toBe([0, 5000]);
})->with(['weighted_average', 'fifo']);

it('finds the account of an old bill\'s item beside a line charged to the account it has now', function (string $method) {
    stockLedgerOrg($method);
    $other = stockLedgerAccount('1499', 'Other stock');
    $charge = fn (int $cents): array => ['item_id' => null, 'account_id' => $other->id, 'quantity' => '1', 'unit_price_cents' => $cents];

    $bill = OldVersion::run(function () use ($charge): Bill {
        $bill = stockLedgerBill([['quantity' => '4'], $charge(6000)]);
        stockLedgerInvoice('4');

        return $bill;
    });
    stockLedgerSaveItem(['inventory_asset_account_id' => $other->id]);

    stockLedgerBill([['quantity' => '4'], $charge(7000)], bill: $bill);

    expect([stockLedgerBalance($this->inventory), stockLedgerBalance($other)])->toBe([0, 7000]);
})->with(['weighted_average', 'fifo']);

it('finds the accounts of an old sale of two items that cost the same when one has another account now', function (string $method, bool $widgets) {
    stockLedgerOrg($method);
    $other = stockLedgerAccount('1499', 'Other stock');
    $gizmo = stockLedgerItem('Gizmo');
    $gizmo->update(['inventory_asset_account_id' => $other->id]);
    $sold = fn (string $widgets, string $gizmos = '4'): array => [['item_id' => $gizmo->id, 'quantity' => $gizmos], ['quantity' => $widgets]];

    $sale = OldVersion::run(function () use ($gizmo, $sold): Invoice {
        stockLedgerBill([['item_id' => $gizmo->id, 'quantity' => '4'], ['quantity' => '4']]);

        return stockLedgerSale($sold('4'));
    });
    stockLedgerSaveItem(['inventory_asset_account_id' => $other->id]);

    // Three of either come back, and both items have the other account now.
    stockLedgerSale($widgets ? $sold('1') : $sold('4', '1'), $sale);

    expect([stockLedgerBalance($this->inventory), stockLedgerBalance($other)])->toBe([0, 3000]);
})->with(['weighted_average', 'fifo'])->with(['widgets' => true, 'gizmos' => false]);

it('moves what comes back to the account an item has since it was tracked again', function (string $method) {
    stockLedgerOrg($method);
    $other = stockLedgerAccount('1499', 'Other stock');

    // The older version left an item that stopped being tracked without accounts.
    $sale = OldVersion::run(function (): Invoice {
        stockLedgerBill([['quantity' => '4']]);
        $sale = stockLedgerInvoice('4');
        $this->item->update(['track_inventory' => false, 'inventory_asset_account_id' => null, 'cogs_account_id' => null]);

        return $sale;
    });
    stockLedgerSaveItem(['type' => ItemType::Inventory->value, 'inventory_asset_account_id' => $other->id, 'cogs_account_id' => $this->cogs->id]);

    app(InvoicePoster::class)->void($sale);
    expect([stockLedgerBalance($this->inventory), stockLedgerBalance($other)])->toBe([0, 4000]);

    stockLedgerInvoice('4');
    expect([stockLedgerBalance($this->inventory), stockLedgerBalance($other)])->toBe([0, 0]);
})->with(['weighted_average', 'fifo']);

it('keeps an item\'s accounts when it stops being tracked', function (string $method) {
    stockLedgerOrg($method);
    $own = stockLedgerAccount('1499', 'Own stock');
    $this->item->update(['inventory_asset_account_id' => $own->id]);
    $bill = stockLedgerBill([[]]);
    $invoice = stockLedgerInvoice('10');

    $item = app(SaveItem::class)->handle(['name' => 'Widget', 'type' => ItemType::Service->value, 'income_account_id' => $this->income->id, 'inventory_asset_account_id' => null, 'cogs_account_id' => null], $this->item->fresh());
    expect($item)->track_inventory->toBeFalse()
        ->inventory_asset_account_id->toBe($own->id)
        ->cogs_account_id->toBe($this->cogs->id);

    // As an older version left the item, and with no default to fall back on.
    $this->item->fresh()->update(['inventory_asset_account_id' => null, 'cogs_account_id' => null]);
    $this->company->update(['default_inventory_asset_account_id' => null, 'default_cogs_account_id' => null]);
    app()->instance('current_company', $this->company->fresh());
    stockLedgerFromOldVersion();

    $bill = stockLedgerBill([[]], ['memo' => 'Corrected'], $bill);
    stockLedgerInvoice('10', ['memo' => 'Corrected'], $invoice);

    expect($bill->memo)->toBe('Corrected')
        ->and(stockLedgerBalance($own))->toBe(0)
        ->and(stockLedgerBalance($this->cogs))->toBe(10000);
})->with(['weighted_average', 'fifo']);

// ─────────────────────── Costs that move by very little ───────────────────────

it('follows a cost moved between two items of the same bill', function () {
    stockLedgerOrg('weighted_average');
    $bolt = stockLedgerItem('Bolt');

    $lines = fn (int $widget, int $bolts): array => [
        ['quantity' => '1000', 'unit_price_cents' => 100, 'line_discount_cents' => $widget],
        ['item_id' => $bolt->id, 'quantity' => '1000', 'unit_price_cents' => 101, 'line_discount_cents' => $bolts],
    ];
    $bill = stockLedgerBill($lines(0, 1000));
    stockLedgerInvoice('500');

    // $5.00 from the widgets to the bolts; the bill still comes to the same.
    $bill = stockLedgerBill($lines(500, 500), bill: $bill);

    expect((int) $bill->total_cents)->toBe(200000)
        ->and(stockLedgerState())->toBe([500.0, 49750])
        ->and(app(StockValuation::class)->byItem($this->company)[$bolt->id]['value_cents'])->toBe(100500);
});

it('lets a fee be added to a foreign bill whose stock was sold', function (string $method) {
    stockLedgerOrg($method);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->vendor->update(['currency_code' => 'USD']);
    $stock = ['quantity' => '7', 'unit_price_cents' => 333];
    $bill = stockLedgerBill([$stock], ['fx_rate' => '1.3579']);
    stockLedgerInvoice('2');

    // The bill is converted as a whole, so the fee can move the stock's cost by a cent.
    foreach (range(150, 160) as $fee) {
        $bill = stockLedgerBill([$stock, ['item_id' => null, 'quantity' => '1', 'unit_price_cents' => $fee]], ['fx_rate' => '1.3579'], $bill);
        expect(stockLedgerState()[0])->toBe(5.0);
    }

    stockLedgerInvoice('5');
    expect(stockLedgerState())->toBe([0.0, 0]);

    // A real change of price is still refused under FIFO.
    if ($method === 'fifo') {
        expect(fn () => stockLedgerBill([['unit_price_cents' => 340] + $stock], ['fx_rate' => '1.3579'], $bill))->toThrow(StockInUseException::class);
    }
})->with(['weighted_average', 'fifo']);

it('edits an old foreign bill whose stock was sold', function (string $method) {
    stockLedgerOrg($method);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->vendor->update(['currency_code' => 'USD']);

    $items = array_map(fn (int $n): Item => stockLedgerItem("Part {$n}"), range(1, 10));
    $lines = array_map(fn (Item $item): array => ['item_id' => $item->id, 'quantity' => '1', 'unit_price_cents' => 1009], $items);
    $bill = stockLedgerBill($lines, ['fx_rate' => '1.3721']);

    // Each line was converted by itself: 10.09 × 1.3721 = 13.84.
    StockMovement::query()->update(['unit_cost_cents' => 1384, 'total_cost_cents' => 1384]);
    StockLayer::query()->update(['unit_cost_cents' => 1384, 'value_remaining_cents' => null]);
    foreach ($items as $item) {
        stockLedgerInvoice('1', line: ['item_id' => $item->id]);
    }
    stockLedgerFromOldVersion();
    $before = [StockMovement::query()->count(), stockLedgerBalance($this->inventory)];

    $bill = stockLedgerBill($lines, ['fx_rate' => '1.3721', 'memo' => 'Corrected'], $bill);

    expect($bill->memo)->toBe('Corrected')
        ->and([StockMovement::query()->count(), stockLedgerBalance($this->inventory)])->toBe($before);
})->with(['weighted_average', 'fifo']);

it('edits an old rounded bill after the item\'s account changed', function (string $method) {
    stockLedgerOrg($method);
    $line = ['quantity' => '3', 'unit_price_cents' => 400, 'line_discount_cents' => 200];
    $bill = stockLedgerBill([$line]);
    StockMovement::query()->update(['total_cost_cents' => 999]);
    StockLayer::query()->update(['value_remaining_cents' => null]);
    stockLedgerInvoice('1');
    stockLedgerFromOldVersion();
    $this->item->update(['inventory_asset_account_id' => stockLedgerAccount('1499', 'Other stock')->id]);
    $before = stockLedgerBalance($this->inventory);

    $bill = stockLedgerBill([$line], ['memo' => 'Corrected'], $bill);

    expect($bill->memo)->toBe('Corrected')
        ->and(stockLedgerBalance($this->inventory))->toBe($before);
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

it('says how to bring an item below zero back to zero', function () {
    stockLedgerOrg('weighted_average');
    stockLedgerBelowZero();

    expect(fn () => stockLedgerSaveItem(['type' => ItemType::Service->value]))
        ->toThrow(ValidationException::class, 'This item has -5 in stock, so it must stay an Inventory item. Bring its stock to zero first, with a purchase or a stock adjustment.');
    expect(fn () => stockLedgerSaveItem(['inventory_asset_account_id' => stockLedgerAccount('1499', 'Other stock')->id]))
        ->toThrow(ValidationException::class, 'with a purchase or a stock adjustment, then change the account');

    stockLedgerAdjust('5', 1000);
    expect(stockLedgerSaveItem(['type' => ItemType::Service->value])->track_inventory)->toBeFalse();
});

it('changes an item\'s inventory account once nothing is on hand', function (string $method) {
    stockLedgerOrg($method);
    $other = stockLedgerAccount('1499', 'Other stock');

    // Nothing posted yet.
    expect(stockLedgerSaveItem(['inventory_asset_account_id' => $other->id])->inventory_asset_account_id)->toBe($other->id);
    stockLedgerSaveItem(['inventory_asset_account_id' => $this->inventory->id]);

    stockLedgerBill([[]]);
    $sale = stockLedgerInvoice('4');
    expect(fn () => stockLedgerSaveItem(['inventory_asset_account_id' => $other->id]))
        ->toThrow(ValidationException::class, 'This item still has 6 in stock, and its value would stay in the old inventory account.');

    // An update that leaves the accounts out keeps them, and the cost of goods sold account can change.
    $cost = stockLedgerAccount('5099', 'Other cost', AccountSubtype::CostOfGoodsSold);
    expect(stockLedgerSaveItem(['default_price_cents' => 1500]))
        ->inventory_asset_account_id->toBe($this->inventory->id)
        ->cogs_account_id->toBe($this->cogs->id)
        ->and(stockLedgerSaveItem(['cogs_account_id' => $cost->id])->cogs_account_id)->toBe($cost->id);

    $last = stockLedgerInvoice('6');
    expect(stockLedgerSaveItem(['inventory_asset_account_id' => $other->id])->inventory_asset_account_id)->toBe($other->id);

    // Stock that comes back goes to the account the item has now, on the void's own entry.
    app(InvoicePoster::class)->void($last);
    expect([stockLedgerBalance($this->inventory), stockLedgerBalance($other)])->toBe([0, 6000])
        ->and($last->fresh()->journalEntry->reversedBy->lines()->where('memo', 'Stock value moved between accounts')->count())->toBe(2);

    // And so does what an edit puts back.
    $sale = stockLedgerInvoice('1', invoice: $sale);
    expect([stockLedgerBalance($this->inventory), stockLedgerBalance($other)])->toBe([0, 9000]);

    stockLedgerInvoice('9');
    expect([stockLedgerBalance($this->inventory), stockLedgerBalance($other)])->toBe([0, 0])
        ->and(stockLedgerCheck())->not->toContain('Warning');
})->with(['weighted_average', 'fifo']);

it('voids a bill from before the item had another inventory account', function (string $method) {
    stockLedgerOrg($method);
    $other = stockLedgerAccount('1499', 'Other stock');
    $bill = stockLedgerBill([[]]);
    $sale = stockLedgerInvoice('10');
    stockLedgerSaveItem(['inventory_asset_account_id' => $other->id]);

    app(InvoicePoster::class)->void($sale);
    app(BillPoster::class)->void($bill);

    expect([stockLedgerBalance($other), ...stockLedgerAccounts()])->toBe([0, 0, 0]);
})->with(['weighted_average', 'fifo']);

it('leaves the value an edit moved to the new account there when the document is voided', function (string $method) {
    stockLedgerOrg($method);
    $other = stockLedgerAccount('1499', 'Other stock');
    $bill = stockLedgerBill([[]]);
    $sale = stockLedgerInvoice('10');
    stockLedgerSaveItem(['inventory_asset_account_id' => $other->id]);
    $balances = fn (): array => [stockLedgerBalance($this->inventory), stockLedgerBalance($other)];

    $sale = stockLedgerInvoice('4', invoice: $sale);
    expect($balances())->toBe([0, 6000]);

    app(InvoicePoster::class)->void($sale);
    expect($balances())->toBe([0, 10000]);

    app(BillPoster::class)->void($bill);
    expect($balances())->toBe([0, 0]);
})->with(['weighted_average', 'fifo']);

it('doesn\'t delete a document whose stock has another account by now', function (bool $voided) {
    stockLedgerOrg('weighted_average');
    $other = stockLedgerAccount('1499', 'Other stock');
    stockLedgerBill([[]]);
    $sale = stockLedgerInvoice('10');
    stockLedgerSaveItem(['inventory_asset_account_id' => $other->id]);

    if ($voided) {
        app(InvoicePoster::class)->void($sale);
    }

    expect(fn () => app(TransactionDeleter::class)->delete($sale->fresh()))->toThrow(DeletionBlockedException::class, 'The inventory account of Widget has changed since');
})->with(['posted' => false, 'voided' => true]);

it('lets an item go back to the account an older version posted its stock to', function (string $method) {
    stockLedgerOrg($method);
    $other = stockLedgerAccount('1499', 'Other stock');
    $third = stockLedgerAccount('1599', 'Third stock');
    $sale = OldVersion::run(function () use ($other): Invoice {
        stockLedgerBill([[]]);
        $this->item->update(['inventory_asset_account_id' => $other->id]);

        return stockLedgerInvoice('4');
    });

    expect(fn () => stockLedgerSaveItem(['inventory_asset_account_id' => $third->id]))->toThrow(ValidationException::class, 'This item still has 6 in stock');
    expect(stockLedgerSaveItem(['inventory_asset_account_id' => $this->inventory->id])->inventory_asset_account_id)->toBe($this->inventory->id);

    app(InvoicePoster::class)->void($sale);
    expect(stockLedgerBalance($other))->toBe(0)
        ->and(stockLedgerState())->toBe([10.0, 10000]);
})->with(['weighted_average', 'fifo']);

it('changes the default inventory account once no item has stock in it', function () {
    stockLedgerOrg('weighted_average');
    $other = stockLedgerAccount('1499', 'Other stock');
    $this->item->update(['inventory_asset_account_id' => null]);
    actAsCompanyOwner($this->company);

    $change = fn (Account $to) => Livewire::test('pages::settings.inventory', ['company' => $this->company->fresh()])
        ->set('f_default_inventory_asset_account_id', $to->id)
        ->call('save');
    $default = fn (): int => (int) $this->company->fresh()->default_inventory_asset_account_id;

    stockLedgerBill([[]]);
    $change($other)->assertHasErrors('f_default_inventory_asset_account_id')->assertSee('no inventory account of their own: Widget.');
    expect($default())->toBe($this->inventory->id);

    $sale = stockLedgerInvoice('10');
    $change($other)->assertHasNoErrors();
    expect($default())->toBe($other->id);
    app()->instance('current_company', $this->company->fresh());

    app(InvoicePoster::class)->void($sale);
    expect([stockLedgerBalance($this->inventory), stockLedgerBalance($other)])->toBe([0, 10000]);

    // Once the item has the account itself, the default is free.
    $change($this->inventory)->assertHasErrors('f_default_inventory_asset_account_id');
    stockLedgerSaveItem(['inventory_asset_account_id' => $other->id]);
    $change($this->inventory)->assertHasNoErrors();
    expect($default())->toBe($this->inventory->id);
});

it('leaves the documents from before an item was tracked out of its stock', function (string $method) {
    stockLedgerOrg($method);
    $this->item->update(['track_inventory' => false]);
    $bill = stockLedgerBill([[]]);
    $sale = stockLedgerInvoice('4');
    stockLedgerSaveItem(['type' => ItemType::Inventory->value, 'inventory_asset_account_id' => $this->inventory->id, 'cogs_account_id' => $this->cogs->id]);
    $balances = fn (): array => [...stockLedgerAccounts(), stockLedgerBalance($this->expense)];

    $bill = stockLedgerBill([[]], ['memo' => 'Corrected'], $bill);
    $sale = stockLedgerInvoice('4', ['memo' => 'Corrected'], $sale);
    expect($balances())->toBe([0, 0, 10000])
        ->and(StockMovement::query()->count())->toBe(0);

    // Not a second time either, nor with another quantity.
    stockLedgerBill([['quantity' => '12']], bill: $bill);
    stockLedgerInvoice('5', invoice: $sale);
    expect($balances())->toBe([0, 0, 12000])
        ->and(stockLedgerState())->toBe([0.0, 0]);

    // An item added to the bill now is stock.
    $bolt = stockLedgerItem('Bolt');
    stockLedgerBill([['quantity' => '12'], ['item_id' => $bolt->id, 'quantity' => '2']], bill: $bill->fresh());
    expect($balances())->toBe([2000, 0, 12000])
        ->and((float) $bolt->fresh()->qty_on_hand_cached)->toBe(2.0);
})->with(['weighted_average', 'fifo']);

it('moves stock for a line that was saved but not posted yet', function () {
    stockLedgerOrg('weighted_average');
    $bill = stockLedgerBill([['item_id' => null, 'quantity' => '1']]);

    // The form saves first and posts after, so a refusal leaves the lines without their stock.
    $this->travel(1)->minutes();
    app(SaveBill::class)->handle(['contact_id' => $this->vendor->id, 'bill_date' => '2026-03-01', 'lines' => [['item_id' => $this->item->id, 'account_id' => $this->expense->id, 'quantity' => '10', 'unit_price_cents' => 1000]]], $bill);
    app()->forgetScopedInstances();
    $this->travel(1)->minutes();

    stockLedgerBill([[]], bill: $bill->fresh());

    expect(stockLedgerState())->toBe([10.0, 10000]);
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
        ->and(Artisan::output())->toContain('holds 10.00 but the stock in it is worth 9.99, a difference of 0.01', 'Count the stock first', 'Ledger integrity OK');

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

it('reports what the stock is worth to the cent', function (string $method) {
    stockLedgerOrg($method);
    stockLedgerBill([['quantity' => '3', 'unit_price_cents' => 400, 'line_discount_cents' => 200]]);
    actAsCompanyOwner($this->company);

    Livewire::test('pages::reports.inventory-valuation', ['company' => $this->company])
        ->assertSeeHtml('data-test="valuation-total">10.00')
        ->assertDontSee('9.99');
})->with(['weighted_average', 'fifo']);

it('lists items without going through their movements', function () {
    stockLedgerOrg('weighted_average');
    stockLedgerBill([[]]);
    actAsCompanyOwner($this->company);

    DB::enableQueryLog();
    Livewire::test('pages::inventory.index', ['company' => $this->company])->assertSee('100.00');

    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'stock_movements')))->toBeEmpty();
});

// ─────────────────────── Two saves at the same time ───────────────────────

it('locks the item before it reads what is on hand', function () {
    stockLedgerOrg('weighted_average');
    $bill = stockLedgerBill([[]]);

    $first = fn (array $log): array => array_values(array_unique(array_intersect($log, ['lock items', 'lock stock_movements', 'insert stock_movements', 'update items'])));
    $order = ['lock items', 'lock stock_movements', 'insert stock_movements', 'update items'];

    expect($first(stockLedgerLocks(fn () => stockLedgerInvoice('4'))))->toBe($order)
        ->and($first(stockLedgerLocks(fn () => stockLedgerBill([['unit_price_cents' => 1200]], bill: $bill))))->toBe($order)
        ->and($first(stockLedgerLocks(fn () => app(BillPoster::class)->void(stockLedgerBill([[]])))))->toBe($order);
});

it('works out an item\'s stock once for all the lines of a document', function () {
    stockLedgerOrg('weighted_average');
    stockLedgerBill([[]]);

    $log = stockLedgerLocks(fn () => stockLedgerSale(array_fill(0, 5, [])));

    expect(array_count_values($log)['lock stock_movements'])->toBe(1)
        ->and(stockLedgerState())->toBe([5.0, 5000]);
});

// ─────────────────────────── In the API ───────────────────────────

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
