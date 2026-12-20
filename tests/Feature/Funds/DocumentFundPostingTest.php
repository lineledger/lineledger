<?php

use App\Actions\Purchasing\SaveExpense;
use App\Actions\Sales\RefundSalesReceipt;
use App\Actions\Sales\SalesLineBuilder;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\StockAdjustmentReason;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Fund;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\StockAdjustment;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\StockAdjustmentPoster;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
| A line's fund reaches the ledger with its class and location: on the income and
| expense legs (and a tracked item's cost), never on cash or sales tax.
*/

beforeEach(function () {
    $this->company = Company::factory()->create([
        'address_country' => 'CA',
        'organization_type' => 'charity',
        'contribution_method' => 'restricted_fund',
        'charity_registration_number' => '123456789RR0001',
        'features_funds' => true,
    ]);
    app()->instance('current_company', $this->company);

    $account = fn (AccountSubtype $subtype): Account => Account::query()->where('subtype', $subtype->value)->where('is_active', true)->orderBy('code')->firstOrFail();
    $this->bank = $account(AccountSubtype::Bank);
    $this->undeposited = $account(AccountSubtype::UndepositedFunds);
    $this->income = $account(AccountSubtype::Income);
    $this->expense = $account(AccountSubtype::Expense);
    $this->customer = Contact::create(['display_name' => 'Donor', 'is_customer' => true]);
    $this->building = Fund::create(['name' => 'Building Fund', 'fund_type' => 'restricted']);
    $this->youth = Fund::create(['name' => 'Youth Fund', 'fund_type' => 'restricted']);

    /** "fund => amount" of an entry's lines on one account, debits positive. */
    $this->byFund = fn (JournalEntry $entry, Account $account): array => $entry->lines()->where('account_id', $account->id)->get()
        ->mapWithKeys(fn ($line): array => [$line->fund_id ?? 'none' => (int) $line->debit_cents - (int) $line->credit_cents])->all();

    $this->receipt = fn (array $lines, array $data = []) => app(SaveSalesReceipt::class)->handle([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-05-01',
        'deposit_to_account_id' => $this->undeposited->id,
        'lines' => array_map(fn (array $line): array => [
            'account_id' => $this->income->id, 'description' => 'Bake sale', 'quantity' => '1', ...$line,
        ], $lines),
        ...$data,
    ]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('posts a sales receipt\'s lines to their funds, and again when it is edited', function () {
    $receipt = ($this->receipt)([
        ['unit_price_cents' => 25_000, 'fund_id' => $this->building->id],
        ['unit_price_cents' => 5_000, 'fund_id' => $this->building->id],
        ['unit_price_cents' => 1_000, 'fund_id' => null],
    ]);
    $entry = app(SalesReceiptPoster::class)->post($receipt);

    expect(($this->byFund)($entry, $this->income))->toBe([$this->building->id => -30_000, 'none' => -1_000])
        ->and(($this->byFund)($entry, $this->undeposited))->toBe(['none' => 31_000])
        ->and(app(ReportCalculator::class)->periodChange($this->income->fresh(), CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31'), fundId: $this->building->id))->toBe(30_000);

    $receipt->lines()->orderBy('line_order')->first()->update(['fund_id' => $this->youth->id]);
    $entry = app(SalesReceiptPoster::class)->repost($receipt->fresh());

    expect(($this->byFund)($entry, $this->income))->toBe([$this->youth->id => -25_000, $this->building->id => -5_000, 'none' => -1_000])
        ->and($entry->isBalanced())->toBeTrue();
});

it('keeps the fund on the cost of a tracked item sold on the receipt', function () {
    $account = fn (AccountSubtype $subtype): int => Account::query()->where('subtype', $subtype->value)->firstOrFail()->id;
    $item = Item::factory()->tracked()->create([
        'income_account_id' => $this->income->id,
        'inventory_asset_account_id' => $account(AccountSubtype::Inventory),
        'cogs_account_id' => $account(AccountSubtype::CostOfGoodsSold),
    ]);
    $adjustment = StockAdjustment::create(['adjustment_no' => 'ADJ-1', 'adjustment_date' => '2026-04-01', 'reason' => StockAdjustmentReason::OpeningBalance]);
    $adjustment->lines()->create(['item_id' => $item->id, 'qty_change' => '10', 'unit_cost_cents' => 400, 'line_order' => 0]);
    app(StockAdjustmentPoster::class)->post($adjustment->fresh('lines.item'));

    $entry = app(SalesReceiptPoster::class)->post(($this->receipt)([
        ['item_id' => $item->id, 'quantity' => '2', 'unit_price_cents' => 1_000, 'fund_id' => $this->building->id],
    ]));

    $cost = $entry->lines()->whereIn('memo', ['COGS', 'Inventory consumed'])->get();
    expect($cost)->toHaveCount(2)
        ->and($cost->pluck('fund_id')->all())->toBe([$this->building->id, $this->building->id])
        ->and((int) $cost->sum('debit_cents'))->toBe(800);
});

it('takes a refunded sales receipt back out of the same fund', function () {
    $receipt = ($this->receipt)([
        ['unit_price_cents' => 25_000, 'fund_id' => $this->building->id],
        ['unit_price_cents' => 1_000, 'fund_id' => null],
    ]);
    app(SalesReceiptPoster::class)->post($receipt);

    $memo = app(RefundSalesReceipt::class)->handle($receipt->fresh(), ['refund_date' => '2026-05-25'])['credit_memo'];
    expect(($this->byFund)($memo->journalEntry, $this->income))->toBe([$this->building->id => 25_000, 'none' => 1_000]);

    $entry = app(CreditMemoPoster::class)->repost($memo->fresh());
    expect(($this->byFund)($entry, $this->income))->toBe([$this->building->id => 25_000, 'none' => 1_000]);
});

it('leaves a refund out of the fund when the sale itself was posted without it', function () {
    $receipt = ($this->receipt)([['unit_price_cents' => 25_000, 'fund_id' => $this->building->id]]);
    $sale = app(SalesReceiptPoster::class)->post($receipt);
    // As an older release posted it: the fund is on the receipt's line, not in its entry.
    $sale->lines()->update(['fund_id' => null]);

    $memo = app(RefundSalesReceipt::class)->handle($receipt->fresh(), ['refund_date' => '2026-05-25'])['credit_memo'];
    expect($memo->lines->pluck('fund_id')->all())->toBe([$this->building->id])
        ->and(($this->byFund)($memo->journalEntry, $this->income))->toBe(['none' => 25_000]);

    // Once the receipt is posted again with its fund, so is the credit memo.
    app(SalesReceiptPoster::class)->repost($receipt->fresh());
    $entry = app(CreditMemoPoster::class)->repost($memo->fresh());
    expect(($this->byFund)($entry, $this->income))->toBe([$this->building->id => 25_000]);
});

it('keeps the fund of a refund when its credit memo is edited', function (string $how) {
    $receipt = ($this->receipt)([
        ['unit_price_cents' => 25_000, 'fund_id' => $this->building->id],
        ['unit_price_cents' => 1_000, 'description' => 'Raffle', 'fund_id' => $this->youth->id],
        ['unit_price_cents' => 500, 'description' => 'Coffee'],
    ]);
    app(SalesReceiptPoster::class)->post($receipt);
    $memo = app(RefundSalesReceipt::class)->handle($receipt->fresh(), ['refund_date' => '2026-05-25'])['credit_memo'];

    if ($how === 'the form') {
        Livewire::actingAs(actAsCompanyOwner($this->company))
            ->test('pages::credit-memos.form', ['company' => $this->company, 'credit_memo' => $memo->fresh()])
            ->set('memo', 'Returned')
            ->call('postCreditMemo')
            ->assertHasNoErrors();
    } else {
        // Sent back over the API as it was read, with no fund and the lines in another order.
        $lines = collect(app(SalesLineBuilder::class)->copyLines($memo->lines))->reverse()->values()->all();
        $memo = app(SaveCreditMemo::class)->handle(['contact_id' => $memo->contact_id, 'credit_memo_date' => '2026-05-25', 'lines' => $lines], $memo->fresh());
        app(CreditMemoPoster::class)->repost($memo->fresh());
    }

    expect(collect(($this->byFund)($memo->fresh()->journalEntry, $this->income))->sortKeys()->all())
        ->toBe(collect([$this->building->id => 25_000, $this->youth->id => 1_000, 'none' => 500])->sortKeys()->all());
})->with(['the form', 'the API']);

it('posts an expense\'s lines to their funds', function () {
    $line = ['account_id' => $this->expense->id, 'description' => 'Paint', 'tax_cents' => 0];
    $expense = app(SaveExpense::class)->handle([
        'payment_account_id' => $this->bank->id,
        'expense_date' => '2026-05-01',
        'payee_name' => 'Hardware store',
        'lines' => [
            [...$line, 'amount_cents' => 4_000, 'fund_id' => $this->building->id],
            [...$line, 'amount_cents' => 500, 'fund_id' => $this->youth->id],
            [...$line, 'amount_cents' => 100],
        ],
    ]);
    $entry = app(ExpensePoster::class)->post($expense);

    expect(($this->byFund)($entry, $this->expense))->toBe([$this->building->id => 4_000, $this->youth->id => 500, 'none' => 100])
        ->and(($this->byFund)($entry, $this->bank))->toBe(['none' => -4_600]);

    app(ExpensePoster::class)->void($expense->fresh());
    expect(($this->byFund)($entry->fresh()->reversedBy, $this->expense))->toBe([$this->building->id => -4_000, $this->youth->id => -500, 'none' => -100]);
});
