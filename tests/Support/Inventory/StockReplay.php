<?php

namespace Tests\Support\Inventory;

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\MasterData\SaveItem;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\CostingMethod;
use App\Enums\Country;
use App\Enums\StockAdjustmentReason;
use App\Exceptions\Deletion\DeletionBlockedException;
use App\Exceptions\Inventory\InsufficientStockException;
use App\Exceptions\Inventory\StockInUseException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillLine;
use App\Models\Classification;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalLine;
use App\Models\SalesReceipt;
use App\Models\StockAdjustment;
use App\Models\StockLayer;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Random but repeatable books: purchases, sales, edits, voids, deletes and
 * adjustments of a few items, through the Actions and posters the app uses. The
 * books can start out in the older version ({@see OldVersion}) and go on in
 * this one.
 *
 * STOCK_REPLAY_SEEDS=200 vendor/bin/pest tests/Feature/Inventory/StockReplayTest.php
 * goes through many more of them than the suite does.
 */
final class StockReplay
{
    private const NEW_DOCUMENTS = ['buy', 'sell', 'receipt', 'adjustIn', 'adjustOut'];

    /** @var array<string, int> how often each step went through, and how often stock refused it */
    public array $done = [];

    /** @var list<string> */
    public array $log = [];

    /** @var array<int, int> what each old sale was posted at less what it came to at the upgrade, by movement id */
    private array $offBy = [];

    private int $offByOtherwise = 0;

    /** Whether the older version put a sale's units back on their FIFO layers twice, so that a layer has more left than wasn't sold. */
    private bool $layersBroken = false;

    /** @param  array<string, Account>  $accounts */
    private function __construct(
        private Randomizer $random,
        private Company $company,
        private Contact $vendor,
        private Contact $customer,
        private array $accounts,
        /** @var list<Item> */
        private array $items,
        private TaxCode $pst,
        private Contact $foreignVendor,
        private Classification $class,
    ) {}

    public static function start(string $method, int $seed): self
    {
        $company = Company::factory()->forCountry(Country::Canada, 'BC')->create(['costing_method' => $method]);
        app()->instance('current_company', $company);

        $account = fn (AccountSubtype $subtype): Account => Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail();
        $another = fn (string $code, AccountSubtype $subtype): Account => Account::create(['code' => $code, 'name' => "Other {$code}", 'is_active' => true, 'subtype' => $subtype, 'type' => $subtype->type(), 'normal_balance' => $subtype->type()->normalBalance()]);

        $accounts = [
            'inventory' => $account(AccountSubtype::Inventory),
            'cogs' => $account(AccountSubtype::CostOfGoodsSold),
            'income' => $account(AccountSubtype::Income),
            'expense' => $account(AccountSubtype::Expense),
            'undeposited' => $account(AccountSubtype::UndepositedFunds),
            'otherInventory' => $another('1499', AccountSubtype::Inventory),
            'otherCogs' => $another('5999', AccountSubtype::CostOfGoodsSold),
        ];

        app(EnableCompanyCurrency::class)->handle($company, 'USD');

        return new self(
            new Randomizer(new Mt19937($seed)),
            $company,
            Contact::create(['display_name' => 'Supplier', 'is_vendor' => true]),
            Contact::create(['display_name' => 'Buyer', 'is_customer' => true]),
            $accounts,
            array_map(fn (string $name): Item => Item::factory()->tracked()->create([
                'name' => $name,
                'income_account_id' => $accounts['income']->id,
                'inventory_asset_account_id' => $name === 'Gizmo' ? $accounts['otherInventory']->id : $accounts['inventory']->id,
                'cogs_account_id' => $accounts['cogs']->id,
            ]), ['Widget', 'Gadget', 'Gizmo']),
            TaxCode::query()->where('code', 'PST-BC')->firstOrFail(),
            Contact::create(['display_name' => 'US supplier', 'is_vendor' => true, 'currency_code' => 'USD']),
            Classification::create(['name' => 'Retail', 'is_active' => true]),
        );
    }

    /** One of the things that can happen to the books in this version. */
    public function step(): void
    {
        $this->take($this->pick([
            ...self::NEW_DOCUMENTS, 'buy', 'buy', 'sell', 'sell',
            'editBill', 'editBill', 'rewordBill', 'feeOnBill', 'repriceBill', 'editSale', 'rewordSale', 'editReceipt',
            'voidBill', 'voidSale', 'voidReceipt', 'voidAdjustment',
            'deleteBill', 'deleteSale', 'deleteAdjustment', 'deleteVoided', 'changeAccounts',
        ]));
    }

    /** One of the things that could happen in the older version, on items that weren't all tracked from the start. */
    public function oldStep(): void
    {
        $this->take($this->pick([
            ...self::NEW_DOCUMENTS, 'buy', 'buy', 'sell', 'sell',
            'editBill', 'editBill', 'rewordBill', 'feeOnBill', 'repriceBill', 'editSale', 'rewordSale', 'editReceipt',
            'voidBill', 'voidSale', 'voidReceipt', 'voidAdjustment',
            'oldChangeAccounts', 'oldChangeAccounts', 'oldStartTracking', 'oldStopTracking',
        ]), old: true);
    }

    public function take(string $step, bool $old = false, ?Model $document = null): void
    {
        $document ??= match ($step) {
            'editBill', 'rewordBill', 'feeOnBill', 'repriceBill', 'voidBill', 'deleteBill' => $this->any(Bill::class),
            'editSale', 'rewordSale', 'voidSale', 'deleteSale' => $this->any(Invoice::class),
            'editReceipt', 'voidReceipt' => $this->any(SalesReceipt::class),
            'voidAdjustment', 'deleteAdjustment' => $this->any(StockAdjustment::class),
            'deleteVoided' => $this->any($this->pick([Bill::class, Invoice::class, SalesReceipt::class, StockAdjustment::class]), voided: true),
            default => null,
        };

        if ($document === null && ! in_array($step, [...self::NEW_DOCUMENTS, 'changeAccounts', 'oldChangeAccounts', 'oldStartTracking', 'oldStopTracking'], true)) {
            return;
        }

        // A reworded document may never be refused, whatever happened to its stock.
        $mayRefuse = $old || ! in_array($step, ['buy', 'rewordBill', 'feeOnBill', 'rewordSale', 'rewordReceipt', 'voidSale', 'voidReceipt'], true);

        try {
            // Saved and posted together, so a refusal leaves the document as it was.
            $run = fn () => match ($step) {
                'buy' => $this->bill(stockCharge: $old),
                'editBill' => $this->bill($document, $this->random->getInt(0, 2) === 0),
                'rewordBill' => $this->bill($document, true, 'Reworded'),
                'feeOnBill' => $this->bill($document, true, fee: true),
                'repriceBill' => $this->bill($document, true, reprice: true),
                'sell' => $this->sale(),
                'editSale' => $this->sale($document),
                'rewordSale' => $this->sale($document, true),
                'receipt' => $this->salesReceipt(),
                'editReceipt' => $this->salesReceipt($document),
                'rewordReceipt' => $this->salesReceipt($document, true),
                'adjustIn' => $this->adjust(1, worthless: ! $old),
                'adjustOut' => $this->adjust(-1, worthless: ! $old),
                'voidBill' => app(BillPoster::class)->void($document),
                'voidSale' => app(InvoicePoster::class)->void($document),
                'voidReceipt' => app(SalesReceiptPoster::class)->void($document),
                'voidAdjustment' => app(StockAdjustmentPoster::class)->void($document),
                'changeAccounts' => $this->changeAccounts(),
                'oldChangeAccounts' => $this->pick($this->items)->fresh()->update($this->otherAccounts()),
                'oldStartTracking' => $this->pick($this->items)->fresh()->update(['track_inventory' => true]),
                // It also took the item's accounts away.
                'oldStopTracking' => $this->pick([null, ...Item::query()->where('qty_on_hand_cached', 0)->orderBy('id')->get()->all()])
                    ?->update(['track_inventory' => false, 'inventory_asset_account_id' => null, 'cogs_account_id' => null]),
                default => app(TransactionDeleter::class)->delete($document),
            };

            str_starts_with($step, 'delete') ? $run() : DB::transaction($run);

            $outcome = $step;
        } catch (InsufficientStockException|StockInUseException|DeletionBlockedException|RuntimeException $e) {
            // The older version had no exception of its own for stock sold already.
            if ($e::class === RuntimeException::class && ! ($old && str_contains($e->getMessage(), 'partially consumed'))) {
                throw $e;
            }

            // A voided document holds no stock, so only later movements keep it.
            if (! $mayRefuse || ($step === 'deleteVoided' && str_contains($e->getMessage(), 'back out of stock'))) {
                throw $e;
            }

            $outcome = $step.' refused';
        }

        $this->done[$outcome] = ($this->done[$outcome] ?? 0) + 1;
        $this->log[] = $outcome.($document ? ' #'.$document->getKey() : '');
    }

    /** Make the books as the older version would have, up to the upgrade. */
    public function startInOldVersion(int $steps): void
    {
        // Two of the items are only tracked later on, if at all.
        Item::query()->whereIn('name', ['Gadget', 'Gizmo'])->update(['track_inventory' => $this->random->getInt(0, 1) === 1]);

        OldVersion::run(function () use ($steps): void {
            foreach (range(1, $steps) as $_) {
                $this->oldStep();
            }
        });

        $this->log[] = '-- upgraded --';

        foreach ($this->company->costing_method === CostingMethod::WeightedAverage ? $this->items : [] as $item) {
            $pool = app(StockValuation::class)->poolBeforeUpgrade((int) $item->id);

            foreach (StockMovement::query()->inEffect('item_id', (int) $item->id)->where('qty_change', '<', 0)->get() as $sale) {
                $this->offBy[(int) $sale->id] = $sale->total_cost_cents + $pool->costOfSale((int) $sale->id);
            }
        }

        $sold = StockMovement::query()->inEffect('company_id', (int) $this->company->id)->get()->flatMap(fn (StockMovement $m): array => $m->consumed_layers ?? [])
            ->groupBy('layer_id')->map(fn (Collection $rows): float => (float) $rows->sum('qty'));
        $left = StockLayer::query()->with('stockMovement')->get()->keyBy('id');

        $this->layersBroken = $sold->diffKeys($left)->isNotEmpty()
            || $left->contains(fn (StockLayer $layer): bool => abs((float) $layer->stockMovement->qty_change - ($sold[$layer->id] ?? 0.0) - (float) $layer->qty_remaining) > 0.0001);

        $this->offByOtherwise = $this->ledger('inventory') + $this->ledger('otherInventory') - $this->worth() - array_sum($this->offBy) - $this->chargedToStock();
    }

    /**
     * Correct a memo on every posted document. Nothing else may change, and
     * none may be refused.
     */
    public function rewordEverything(): ?string
    {
        foreach ($this->posted() as [$step, $document]) {
            $before = $this->books($document);
            $this->take('reword'.$step, document: $document);
            $after = $this->books($document);

            if ($before !== $after) {
                return "a new memo on {$step} #{$document->getKey()} changed ".json_encode($before).' to '.json_encode($after);
            }
        }

        return null;
    }

    /**
     * Void each old sale on its own, and put it back: nothing happened since
     * the upgrade, so that takes back what the sale posted and nothing else.
     * Except for an item sold below zero, whose missing units come from the
     * ones the void returns, and get their cost from them.
     */
    public function voidsExplained(): ?string
    {
        foreach ($this->posted() as [$step, $document]) {
            if ($step === 'Bill' || $document->lines->contains(fn (Model $line): bool => (float) $line->item->qty_on_hand_cached < 0)) {
                continue;
            }

            $sums = null;

            DB::transaction(function () use ($step, $document, &$sums): void {
                DB::beginTransaction();
                $this->take('void'.$step, document: $document);
                $lines = fn (int $entryId): array => JournalLine::query()->where('journal_entry_id', $entryId)->get()
                    ->map(fn (JournalLine $l): string => $l->account_id.':'.abs($l->debit_cents - $l->credit_cents))->sort()->values()->all();
                $entry = $document->journalEntry()->firstOrFail();
                $sums = [$lines((int) $entry->id), $lines((int) $entry->reversed_by_entry_id)];
                DB::rollBack();
            });

            if ($sums[0] !== $sums[1]) {
                return "voiding {$step} #{$document->getKey()} posted ".json_encode($sums[1]).' for '.json_encode($sums[0]);
            }
        }

        return null;
    }

    /** Void every document that is left: the sales first, so that no purchase is refused. */
    public function voidEverything(): void
    {
        $adjustments = fn () => StockAdjustment::query()->whereNotNull('journal_entry_id')->whereNull('voided_at')->orderByDesc('id')->get();
        $left = fn (): int => count($this->posted()) + $adjustments()->count();

        // Again while a round voids something: a void refused for taking stock below zero can go once another is voided.
        do {
            $before = $left();

            foreach ($this->posted() as [$step, $document]) {
                if ($step !== 'Bill') {
                    $this->take('void'.$step, document: $document);
                }
            }

            // Newest first: one can have taken out what an earlier one brought in.
            foreach ($adjustments() as $adjustment) {
                $this->take('voidAdjustment', document: $adjustment);
            }

            foreach ($this->posted() as [$step, $document]) {
                $this->take('void'.$step, document: $document);
            }
        } while ($left() > 0 && $left() < $before);
    }

    /** @return array<string, int> what is left in the ledger, by account, cost of goods sold taken together */
    public function left(): array
    {
        return [
            'inventory' => $this->ledger('inventory'),
            'otherInventory' => $this->ledger('otherInventory'),
            'costOfGoodsSold' => $this->ledger('cogs') + $this->ledger('otherCogs'),
        ];
    }

    /**
     * What an old sale was off by stays in the ledger until the sale is undone,
     * and only that: every other cent in the inventory accounts is stock on
     * hand, give or take what the older version rounded on its receipts.
     */
    public function oldProblem(): ?string
    {
        if ($this->layersBroken) {
            return null;
        }

        $inEffect = array_flip(StockMovement::query()->inEffect('company_id', (int) $this->company->id)->pluck('id')->all());
        $expected = $this->worth() + $this->offByOtherwise + array_sum(array_intersect_key($this->offBy, $inEffect)) + $this->chargedToStock();
        $ledger = $this->ledger('inventory') + $this->ledger('otherInventory');
        $rounding = StockMovement::query()->whereNull('inventory_account_id')->where('qty_change', '>', 0)->get()->sum(fn (StockMovement $m): float => 1 + (float) $m->qty_change / 2);

        return abs($ledger - $expected) <= $rounding ? null : "the ledger holds {$ledger} instead of {$expected}, give or take {$rounding}";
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

    /**
     * What is wrong with books of this version: nothing on hand is below zero,
     * the stock in each inventory account is worth exactly what the account
     * holds, an item with none left is worth nothing, and what is left is
     * worth no more or less than what was paid.
     */
    public function problem(): ?string
    {
        $values = app(StockValuation::class)->byItem($this->company);
        $worth = [$this->accounts['inventory']->id => 0, $this->accounts['otherInventory']->id => 0];

        foreach ($this->items as $item) {
            $stock = $values[$item->id] ?? ['qty' => 0.0, 'value_cents' => 0];
            $item = $item->fresh();
            $worth[$item->inventory_asset_account_id] += $stock['value_cents'];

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
            $ledger = $this->ledger($accountId === $this->accounts['inventory']->id ? 'inventory' : 'otherInventory');

            if ($cents !== $ledger) {
                return "the stock in account {$accountId} is worth {$cents} but the ledger holds {$ledger}: ".json_encode($values);
            }
        }

        $twice = StockMovement::query()->whereNotNull('reversal_of_movement_id')->pluck('reversal_of_movement_id')->duplicates();

        return $twice->isEmpty() ? null : 'movements reversed twice: '.$twice->implode(', ');
    }

    private function bill(?Bill $bill = null, bool $sameLines = false, ?string $memo = null, bool $fee = false, bool $reprice = false, bool $stockCharge = false): void
    {
        $posted = $bill !== null;

        $lines = $posted && $sameLines
            ? $bill->lines->map(fn ($line): array => [...$line->only(['item_id', 'account_id', 'quantity', 'unit_price_cents', 'line_discount_cents', 'tax_code_id', 'class_id'])])->all()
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

        if ($reprice) {
            $lines[$this->random->getInt(0, count($lines) - 1)]['unit_price_cents'] = $this->random->getInt(500, 2900);
        }

        // One bill in three is in US dollars.
        $header = match (true) {
            $posted => ['contact_id' => $bill->contact_id] + ($bill->fx_rate === null ? [] : ['fx_rate' => (string) $bill->fx_rate]),
            $this->random->getInt(1, 3) === 1 => ['contact_id' => $this->foreignVendor->id, 'fx_rate' => '1.'.$this->random->getInt(2100, 4999)],
            default => ['contact_id' => $this->vendor->id],
        };

        // Freight charged straight to an inventory account, on some bills of the older version.
        if ($stockCharge && ! isset($header['fx_rate']) && $this->random->getInt(1, 4) === 1) {
            $lines[] = ['item_id' => null, 'account_id' => $this->accounts[$this->pick(['inventory', 'otherInventory'])]->id, 'quantity' => '1', 'unit_price_cents' => $this->random->getInt(100, 9000)];
        }

        $bill = app(SaveBill::class)->handle($header + ['bill_date' => '2026-03-0'.$this->random->getInt(1, 9), 'memo' => $memo, 'lines' => $lines], $bill);

        $posted ? app(BillPoster::class)->repost($bill->fresh()) : app(BillPoster::class)->post($bill->fresh());
    }

    private function sale(?Invoice $invoice = null, bool $sameLines = false): void
    {
        $lines = $sameLines
            ? $invoice->lines->map(fn ($line): array => $line->only(['item_id', 'account_id', 'quantity', 'unit_price_cents', 'class_id']))->all()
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

    private function salesReceipt(?SalesReceipt $receipt = null, bool $sameLines = false): void
    {
        $posted = $receipt !== null;
        $lines = $sameLines
            ? $receipt->lines->map(fn ($line): array => $line->only(['item_id', 'account_id', 'quantity', 'unit_price_cents', 'class_id']))->all()
            : [$this->line($this->pick($this->items), $this->quantitySold(), 5000, 'income')];
        $receipt = app(SaveSalesReceipt::class)->handle([
            'contact_id' => $this->customer->id,
            'receipt_date' => '2026-03-15',
            'deposit_to_account_id' => $this->accounts['undeposited']->id,
            'lines' => $lines,
        ], $receipt);

        $posted ? app(SalesReceiptPoster::class)->repost($receipt->fresh()) : app(SalesReceiptPoster::class)->post($receipt->fresh());
    }

    private function adjust(int $sign, bool $worthless): void
    {
        $tracked = Item::query()->where('track_inventory', true)->orderBy('id')->get()->all();

        if ($tracked === []) {
            return;
        }

        $adjustment = StockAdjustment::create([
            'adjustment_no' => 'ADJ-'.(StockAdjustment::query()->max('id') + 1),
            'adjustment_date' => '2026-03-20',
            'reason' => StockAdjustmentReason::Recount,
        ]);

        $item = $this->pick($tracked);

        // Sometimes out and back in of the same item at once.
        foreach ($this->random->getInt(0, 3) === 0 ? [$sign, -$sign] : [$sign] as $i => $direction) {
            $adjustment->lines()->create([
                'item_id' => $item->id,
                'qty_change' => $direction * ($direction > 0 ? $this->random->getInt(5, 15) : $this->random->getInt(1, 4)),
                'unit_cost_cents' => $direction > 0 ? $this->pick([$worthless ? 0 : 800, 700, $this->random->getInt(500, 2900)]) : 0,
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
        return [
            'item_id' => $item->id,
            'account_id' => $this->accounts[$account]->id,
            'quantity' => $qty,
            'unit_price_cents' => $price,
            'class_id' => $this->random->getInt(0, 3) === 0 ? $this->class->id : null,
        ];
    }

    /** Give an item other accounts. Only refused while it has stock. */
    private function changeAccounts(): void
    {
        $item = $this->pick($this->items)->fresh();
        $accounts = $this->otherAccounts();

        try {
            app(SaveItem::class)->handle([...$item->only(['name', 'income_account_id', 'default_price_cents']), 'type' => 'inventory', ...$accounts], $item);
        } catch (ValidationException $e) {
            if ((float) $item->qty_on_hand_cached === 0.0) {
                throw $e;
            }
        }
    }

    /** @return array{inventory_asset_account_id: int, cogs_account_id: int} */
    private function otherAccounts(): array
    {
        return [
            'inventory_asset_account_id' => $this->accounts[$this->pick(['inventory', 'otherInventory'])]->id,
            'cogs_account_id' => $this->accounts[$this->pick(['cogs', 'cogs', 'otherCogs'])]->id,
        ];
    }

    /** @return list<array{string, Bill|Invoice|SalesReceipt}> */
    private function posted(): array
    {
        $posted = [];

        foreach (['Sale' => Invoice::class, 'Receipt' => SalesReceipt::class, 'Bill' => Bill::class] as $step => $class) {
            foreach ($class::query()->with('lines')->whereNotNull('journal_entry_id')->whereNull('voided_at')->orderBy('id')->get() as $document) {
                $posted[] = [$step, $document];
            }
        }

        return $posted;
    }

    /** @return array<string, mixed> what a document has on the ledger, and the stock there is */
    private function books(Model $document): array
    {
        $lines = JournalLine::query()->where('journal_entry_id', $document->journal_entry_id)->get()
            ->groupBy(fn (JournalLine $line): string => $line->account_id.':'.$line->class_id)
            ->map(fn (Collection $ofAccount): int => (int) $ofAccount->sum('debit_cents') - (int) $ofAccount->sum('credit_cents'))
            ->filter()->sortKeys()->all();

        return ['ledger' => $lines, 'stock' => Item::query()->orderBy('id')->get(['id', 'qty_on_hand_cached'])->toArray(), 'worth' => $this->worth()];
    }

    /** What the posted bills in the books' currency charge straight to an inventory account, in lines without an item. */
    private function chargedToStock(): int
    {
        return (int) BillLine::query()
            ->whereNull('item_id')
            ->whereIn('account_id', [$this->accounts['inventory']->id, $this->accounts['otherInventory']->id])
            ->whereHas('bill', fn ($bill) => $bill->whereNotNull('journal_entry_id')->whereNull('voided_at')->whereNull('fx_rate'))
            ->get()
            ->sum(fn (BillLine $line): int => (int) round((float) $line->quantity * $line->unit_price_cents) - (int) $line->line_discount_cents);
    }

    private function ledger(string $account): int
    {
        return (int) JournalLine::query()->where('account_id', $this->accounts[$account]->id)->where('is_posted', true)
            ->get()->sum(fn (JournalLine $line): int => $line->debit_cents - $line->credit_cents);
    }

    /** What the stock of all items is worth. */
    private function worth(): int
    {
        return (int) array_sum(array_column(app(StockValuation::class)->byItem($this->company), 'value_cents'));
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
