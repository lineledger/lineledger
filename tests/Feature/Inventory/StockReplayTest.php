<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\StockAdjustmentReason;
use App\Exceptions\Deletion\DeletionBlockedException;
use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Inventory\StockInUseException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalLine;
use App\Models\SalesReceipt;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\TaxCode;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Inventory\StockValuation;
use App\Services\Posting\BillPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\StockAdjustmentPoster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Random but repeatable sequences of purchases, sales, edits, voids, deletes
 * and adjustments of two items, through the Actions and posters the app uses.
 * After every step: nothing on hand is below zero, the stock in each inventory
 * account is worth exactly what the account holds, an item with none left is
 * worth nothing, and what is left is worth no more or less than what was paid.
 *
 * STOCK_REPLAY_SEEDS=200 vendor/bin/pest tests/Feature/Inventory/StockReplayTest.php
 * goes through many more sequences than the suite does.
 */
final class StockReplay
{
    /** @var array<string, int> how often each step went through, and how often stock refused it */
    public array $done = [];

    /** @var list<string> */
    public array $log = [];

    /** @param  array<string, Account>  $accounts */
    public function __construct(
        private Randomizer $random,
        private Company $company,
        private Contact $vendor,
        private Contact $customer,
        private array $accounts,
        /** @var list<Item> */
        private array $items,
        private TaxCode $pst,
        private Contact $foreignVendor,
    ) {}

    public function step(): void
    {
        $step = $this->pick([
            'buy', 'buy', 'buy', 'sell', 'sell', 'sell', 'receipt', 'adjustIn', 'adjustOut',
            'editBill', 'editBill', 'rewordBill', 'feeOnBill', 'editSale', 'rewordSale', 'editReceipt',
            'voidBill', 'voidSale', 'voidReceipt', 'voidAdjustment',
            'deleteBill', 'deleteSale', 'deleteAdjustment', 'deleteVoided',
        ]);

        $document = match ($step) {
            'editBill', 'rewordBill', 'feeOnBill', 'voidBill', 'deleteBill' => $this->any(Bill::class),
            'editSale', 'rewordSale', 'voidSale', 'deleteSale' => $this->any(Invoice::class),
            'editReceipt', 'voidReceipt' => $this->any(SalesReceipt::class),
            'voidAdjustment', 'deleteAdjustment' => $this->any(StockAdjustment::class),
            'deleteVoided' => $this->any($this->pick([Bill::class, Invoice::class, SalesReceipt::class, StockAdjustment::class]), voided: true),
            default => null,
        };

        if ($document === null && ! in_array($step, ['buy', 'sell', 'receipt', 'adjustIn', 'adjustOut'], true)) {
            return;
        }

        // A reworded document may never be refused, whatever happened to its stock.
        $mayRefuse = ! in_array($step, ['buy', 'adjustIn', 'rewordBill', 'feeOnBill', 'rewordSale', 'voidSale', 'voidReceipt'], true);

        try {
            // Saved and posted together, so a refusal leaves the document as it was.
            $run = fn () => match ($step) {
                'buy' => $this->bill(),
                'editBill' => $this->bill($document, $this->random->getInt(0, 2) === 0),
                'rewordBill' => $this->bill($document, true, 'Reworded'),
                'feeOnBill' => $this->bill($document, true, fee: true),
                'sell' => $this->sale(),
                'editSale' => $this->sale($document),
                'rewordSale' => $this->sale($document, true),
                'receipt' => $this->salesReceipt(),
                'editReceipt' => $this->salesReceipt($document),
                'adjustIn' => $this->adjust(1),
                'adjustOut' => $this->adjust(-1),
                'voidBill' => app(BillPoster::class)->void($document),
                'voidSale' => app(InvoicePoster::class)->void($document),
                'voidReceipt' => app(SalesReceiptPoster::class)->void($document),
                'voidAdjustment' => app(StockAdjustmentPoster::class)->void($document),
                default => app(TransactionDeleter::class)->delete($document),
            };

            str_starts_with($step, 'delete') ? $run() : DB::transaction($run);

            $outcome = $step;
        } catch (InsufficientStockException|StockInUseException|DeletionBlockedException $e) {
            // A voided document holds no stock, so only later movements keep it.
            if (! $mayRefuse || ($step === 'deleteVoided' && str_contains($e->getMessage(), 'back out of stock'))) {
                throw $e;
            }

            $outcome = $step.' refused';
        }

        $this->done[$outcome] = ($this->done[$outcome] ?? 0) + 1;
        $this->log[] = $outcome.($document ? ' #'.$document->getKey() : '');
    }

    /** Sell whatever is left of every item. */
    public function sellOut(): void
    {
        foreach ($this->items as $item) {
            $onHand = $item->fresh()->qty_on_hand_cached;

            if ((float) $onHand > 0) {
                $this->saveSale([$this->line($item, $onHand, 5000, 'income')]);
            }
        }
    }

    public function problem(): ?string
    {
        $values = app(StockValuation::class)->byItem($this->company);
        $worth = [];

        foreach ($this->items as $item) {
            $stock = $values[$item->id] ?? ['qty' => 0.0, 'value_cents' => 0];
            $item = $item->fresh();
            $worth[$item->inventory_asset_account_id] = ($worth[$item->inventory_asset_account_id] ?? 0) + $stock['value_cents'];

            if ($stock['qty'] < 0 || $stock['value_cents'] < 0 || (float) $item->qty_on_hand_cached !== $stock['qty']) {
                return "{$item->name} on hand: ".json_encode($stock)." cached {$item->qty_on_hand_cached}";
            }

            // Between the lowest and the highest price paid, give or take the rounding of each sale.
            $paid = StockMovement::query()->inEffect('item_id', $item->id)->where('qty_change', '>', 0)->get()
                ->map(fn (StockMovement $m): float => $m->total_cost_cents / (float) $m->qty_change);

            if (($stock['qty'] === 0.0 && $stock['value_cents'] !== 0)
                || $stock['value_cents'] < $stock['qty'] * $paid->min() - 15
                || $stock['value_cents'] > $stock['qty'] * $paid->max() + 15) {
                return "{$item->name} carries ".json_encode($stock)." though it cost between {$paid->min()} and {$paid->max()} each";
            }
        }

        foreach ($worth as $accountId => $cents) {
            $ledger = JournalLine::query()->where('account_id', $accountId)->where('is_posted', true)
                ->get()->sum(fn (JournalLine $line): int => $line->debit_cents - $line->credit_cents);

            if ($cents !== $ledger) {
                return "the stock in account {$accountId} is worth {$cents} but the ledger holds {$ledger}: ".json_encode($values);
            }
        }

        $twice = StockMovement::query()->whereNotNull('reversal_of_movement_id')->pluck('reversal_of_movement_id')->duplicates();

        return $twice->isEmpty() ? null : 'movements reversed twice: '.$twice->implode(', ');
    }

    private function bill(?Bill $bill = null, bool $sameLines = false, ?string $memo = null, bool $fee = false): void
    {
        $posted = $bill !== null;

        $lines = $posted && $sameLines
            ? $bill->lines->map(fn ($line): array => [...$line->only(['item_id', 'account_id', 'quantity', 'unit_price_cents', 'line_discount_cents', 'tax_code_id'])])->all()
            : collect(range(1, $this->random->getInt(1, 3)))->map(function (): array {
                $qty = $this->pick(['1', '3', '7', '10', '24', '2.5', '12.75']);
                // One in ten is typed ten times too high.
                $price = $this->random->getInt(500, 2900) * ($this->random->getInt(1, 10) === 1 ? 10 : 1);

                return $this->line($this->pick($this->items), $qty, $price, 'expense') + [
                    'line_discount_cents' => $this->random->getInt(0, 12),
                    'tax_code_id' => $this->random->getInt(0, 2) === 0 ? $this->pst->id : null,
                ];
            })->all();

        if ($fee) {
            $lines[] = ['item_id' => null, 'account_id' => $this->accounts['expense']->id, 'quantity' => '1', 'unit_price_cents' => $this->random->getInt(1, 900)];
        }

        // One bill in three is in US dollars.
        $header = match (true) {
            $posted => ['contact_id' => $bill->contact_id] + ($bill->fx_rate === null ? [] : ['fx_rate' => (string) $bill->fx_rate]),
            $this->random->getInt(1, 3) === 1 => ['contact_id' => $this->foreignVendor->id, 'fx_rate' => '1.'.$this->random->getInt(2100, 4999)],
            default => ['contact_id' => $this->vendor->id],
        };

        $bill = app(SaveBill::class)->handle($header + ['bill_date' => '2026-03-0'.$this->random->getInt(1, 9), 'memo' => $memo, 'lines' => $lines], $bill);

        $posted ? app(BillPoster::class)->repost($bill->fresh()) : app(BillPoster::class)->post($bill->fresh());
    }

    private function sale(?Invoice $invoice = null, bool $sameLines = false): void
    {
        $lines = $sameLines
            ? $invoice->lines->map(fn ($line): array => $line->only(['item_id', 'account_id', 'quantity', 'unit_price_cents']))->all()
            : collect(range(1, $this->random->getInt(1, 2)))->map(fn (): array => $this->line($this->pick($this->items), $this->quantitySold(), 5000, 'income'))->all();

        $this->saveSale($lines, $invoice);
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function saveSale(array $lines, ?Invoice $invoice = null): void
    {
        $posted = $invoice !== null;
        $invoice = app(SaveInvoice::class)->handle(['contact_id' => $this->customer->id, 'invoice_date' => '2026-03-1'.$this->random->getInt(0, 9), 'lines' => $lines], $invoice);

        $posted ? app(InvoicePoster::class)->repost($invoice->fresh()) : app(InvoicePoster::class)->post($invoice->fresh());
    }

    private function salesReceipt(?SalesReceipt $receipt = null): void
    {
        $posted = $receipt !== null;
        $receipt = app(SaveSalesReceipt::class)->handle([
            'contact_id' => $this->customer->id,
            'receipt_date' => '2026-03-15',
            'deposit_to_account_id' => $this->accounts['undeposited']->id,
            'lines' => [$this->line($this->pick($this->items), $this->quantitySold(), 5000, 'income')],
        ], $receipt);

        $posted ? app(SalesReceiptPoster::class)->repost($receipt->fresh()) : app(SalesReceiptPoster::class)->post($receipt->fresh());
    }

    private function adjust(int $sign): void
    {
        $adjustment = StockAdjustment::create([
            'adjustment_no' => 'ADJ-'.(StockAdjustment::query()->max('id') + 1),
            'adjustment_date' => '2026-03-20',
            'reason' => StockAdjustmentReason::Recount,
        ]);

        $item = $this->pick($this->items);

        // Sometimes out and back in of the same item at once.
        foreach ($this->random->getInt(0, 3) === 0 ? [$sign, -$sign] : [$sign] as $i => $direction) {
            $adjustment->lines()->create([
                'item_id' => $item->id,
                'qty_change' => $direction * ($direction > 0 ? $this->random->getInt(5, 15) : $this->random->getInt(1, 4)),
                'unit_cost_cents' => $direction > 0 ? $this->pick([0, 700, $this->random->getInt(500, 2900)]) : 0,
                'line_order' => $i,
            ]);
        }

        app(StockAdjustmentPoster::class)->post($adjustment->fresh('lines.item'));
    }

    private function quantitySold(): string
    {
        return $this->pick(['1', '2', '3', '5', '7', '11', '2.5', '0.3333']);
    }

    /** @return array<string, mixed> */
    private function line(Item $item, string $qty, int $price, string $account): array
    {
        return ['item_id' => $item->id, 'account_id' => $this->accounts[$account]->id, 'quantity' => $qty, 'unit_price_cents' => $price];
    }

    /** @param  class-string<Model>  $class */
    private function any(string $class, bool $voided = false): ?Model
    {
        /** @var Collection<int, int> $ids */
        $ids = $class::query()->whereNotNull('journal_entry_id')->whereNull('voided_at', not: $voided)->orderBy('id')->pluck('id');

        return $ids->isEmpty() ? null : $class::query()->with('lines')->find($this->pick($ids->all()));
    }

    private function pick(array $from): mixed
    {
        return $from[$this->random->getInt(0, count($from) - 1)];
    }
}

it('keeps stock and ledger equal through any sequence of edits, voids and deletes', function (string $method, int $seed) {
    $company = Company::factory()->forCountry(Country::Canada, 'BC')->create(['costing_method' => $method]);
    app()->instance('current_company', $company);

    $account = fn (AccountSubtype $subtype): Account => Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail();
    $accounts = [
        'inventory' => $account(AccountSubtype::Inventory),
        'cogs' => $account(AccountSubtype::CostOfGoodsSold),
        'income' => $account(AccountSubtype::Income),
        'expense' => $account(AccountSubtype::Expense),
        'undeposited' => $account(AccountSubtype::UndepositedFunds),
    ];

    app(EnableCompanyCurrency::class)->handle($company, 'USD');
    $otherStock = Account::create(['code' => '1499', 'name' => 'Other stock', 'is_active' => true, 'subtype' => AccountSubtype::Inventory, 'type' => AccountSubtype::Inventory->type(), 'normal_balance' => AccountSubtype::Inventory->type()->normalBalance()]);

    $replay = new StockReplay(
        new Randomizer(new Mt19937($seed)),
        $company,
        Contact::create(['display_name' => 'Supplier', 'is_vendor' => true]),
        Contact::create(['display_name' => 'Buyer', 'is_customer' => true]),
        $accounts,
        array_map(fn (string $name): Item => Item::factory()->tracked()->create([
            'name' => $name,
            'income_account_id' => $accounts['income']->id,
            'inventory_asset_account_id' => $name === 'Gizmo' ? $otherStock->id : $accounts['inventory']->id,
            'cogs_account_id' => $accounts['cogs']->id,
        ]), ['Widget', 'Gadget', 'Gizmo']),
        TaxCode::query()->where('code', 'PST-BC')->firstOrFail(),
        Contact::create(['display_name' => 'US supplier', 'is_vendor' => true, 'currency_code' => 'USD']),
    );

    foreach (range(1, 90) as $_) {
        $replay->step();
        $problem = $replay->problem();

        expect($problem)->toBeNull("{$problem}\n".implode("\n", $replay->log));
    }

    $replay->sellOut();

    expect($replay->problem())->toBeNull()
        ->and((int) $accounts['inventory']->fresh()->balance_cents)->toBe(0)
        ->and((int) $otherStock->fresh()->balance_cents)->toBe(0)
        ->and(Artisan::call('integrity:check', ['company' => $company->id, '--no-alert' => true]))->toBe(0)
        ->and(Artisan::output())->not->toContain('Warning');
})->with(['weighted_average', 'fifo'])->with(range(1, (int) (getenv('STOCK_REPLAY_SEEDS') ?: 10)));
