<?php

namespace App\Services\Inventory;

use App\Enums\AccountSubtype;
use App\Exceptions\Inventory\StockInUseException;
use App\Models\Account;
use App\Models\BillLine;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\SalesReceipt;
use App\Models\SalesReceiptLine;
use App\Models\StockMovement;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * The stock side of posting, editing and voiding a document, for every poster
 * that moves stock. A document's movements are the ones on its journal entry,
 * and only those still in effect are ever undone: an earlier edit already took
 * the rest back.
 *
 * An edit that doesn't change the stock leaves it alone. The movement keeps
 * its place and its cost, so a memo can be corrected on a bill whose stock is
 * sold, and correcting one on a sale doesn't cost the sale again.
 */
class DocumentStock
{
    /**
     * The memo of the lines that {@see correctionLines()} adds to a bill's entry or
     * its void: a change in what units sold since have cost. Cash-basis reports tell
     * them from the bill's own expenses by it.
     */
    public const string SOLD_COST_MEMO = 'Cost of units already sold';

    /** The {@see part()} of a line of no class and no location. */
    public const WHOLE_DOCUMENT = ':';

    public function __construct(protected InventoryCostingFactory $costingFactory, protected LinesBeforeEdit $linesBeforeEdit) {}

    /**
     * The stock a purchase holds before it is edited. Ask before its journal
     * lines are rewritten: they can be the only record of the accounts used.
     *
     * @param  list<array{line: BillLine|null, account_id: int, part: string, cents: int}>  $charges  what the edited bill charges each account, a tracked item's line the account typed on it
     * @param  bool  $foreign  whether those are in another currency than the books
     */
    public function held(Company $company, JournalEntry $entry, array $charges, bool $foreign): HeldStock
    {
        $movements = $this->inEffect($entry);
        $held = new HeldStock($this->itemIds($movements), neverMoved: $this->neverMoved($entry, $movements));

        return $held->with(accounts: $this->accountsUsed($company, $entry, $movements, fn (array $used, array $now): ?array => $this->matchCharges($company, $entry, $held, $charges, $foreign, $used, $now)));
    }

    /**
     * Record what a purchase brings in. On an edit, an item whose receipts are
     * the same as before is left alone and the rest are replaced.
     *
     * @param  list<StockReceipt>  $receipts
     * @param  list<int>  $chargedTheSame  inventory accounts the edit charges what they were charged before
     * @param  int  $roundingCents  how far converting the document can move the cost of one line
     *
     * @throws StockInUseException
     */
    public function receive(Company $company, JournalEntry $entry, array $receipts, HeldStock $stock = new HeldStock, array $chargedTheSame = [], int $roundingCents = 0): void
    {
        $held = $this->inEffect($entry)->groupBy('item_id');
        $wanted = collect($receipts)->groupBy(fn (StockReceipt $receipt): int => (int) $receipt->item->id);
        $costing = $this->costingFactory->for($company);

        foreach ($held->keys()->merge($wanted->keys())->unique() as $itemId) {
            $received = $held->get($itemId) ?? new Collection;
            $new = array_values($wanted->get($itemId)?->all() ?? []);

            if ($this->keepSameReceipts($received, $new, $chargedTheSame)) {
                continue;
            }

            $item = $new[0]->item ?? Item::withoutGlobalScopes()->findOrFail($itemId);
            $correction = $this->correctionContext($entry, $received->first()->notes ?? $new[0]->context->notes ?? null, $stock->accounts($item, $company));

            $costing->replace($item, $received, $new, $correction, roundingCents: $roundingCents);
        }
    }

    /**
     * Take back what a voided document moved: a sale's stock returns at the
     * cost it left at, and a receipt's stock goes.
     *
     * @throws StockInUseException
     */
    public function undo(Company $company, JournalEntry $entry, ?MovementContext $ctx = null): void
    {
        $costing = $this->costingFactory->for($company);
        $movements = $this->inEffect($entry);
        $accounts = $this->accountsUsed($company, $entry, $movements);

        foreach ($movements->groupBy('item_id') as $itemId => $ofItem) {
            $correction = $this->correctionContext($entry, $ctx->notes ?? $ofItem->first()->notes, $accounts[$itemId], $ctx?->movementDate);

            $costing->replace(Item::withoutGlobalScopes()->findOrFail($itemId), $ofItem, [], $correction, $ctx);
        }
    }

    /**
     * Before an edited sale is posted again: put back the stock its lines no
     * longer sell, and keep the movements of the lines that still sell the
     * same quantity of the same item.
     *
     * @param  Collection<int, InvoiceLine>|Collection<int, SalesReceiptLine>  $lines
     */
    public function releaseChanged(Company $company, JournalEntry $entry, Collection $lines, CarbonInterface $date): HeldStock
    {
        $movements = $this->inEffect($entry);
        $held = $movements->filter(fn (StockMovement $m): bool => (float) $m->qty_change < 0)->keyBy('id');
        $kept = [];
        $parts = [];

        foreach ($lines as $line) {
            $same = $held->last(fn (StockMovement $m): bool => (int) $m->item_id === (int) $line->item_id
                && (float) $m->qty_change === -(float) $line->quantity);

            if ($same !== null) {
                $held->forget($same->id);
                $this->moveToLine($same, (int) $line->id, $date);
                $kept[(int) $line->id] = $same;
                $parts[(int) $same->id] = self::part($line);
            }
        }

        // With every line kept, the classes and locations help tell the accounts apart.
        $accounts = $this->accountsUsed($company, $entry, $movements, fn (array $used, array $now): ?array => $held->isEmpty()
            ? $this->matchCosts($entry, $movements, $used, $now, $parts)
            : null);

        $costing = $this->costingFactory->for($company);

        foreach ($held->groupBy('item_id') as $itemId => $changed) {
            $correction = $this->correctionContext($entry, $changed->first()->notes, $accounts[$itemId], $date);

            $costing->replace(Item::withoutGlobalScopes()->findOrFail($itemId), $changed, [], $correction);
        }

        return new HeldStock($this->itemIds($movements), $accounts, $kept, $this->neverMoved($entry, $movements));
    }

    /**
     * Journal lines for the movements of an entry that have a cost and no
     * quantity: what units already sold turned out to cost, against cost of
     * goods sold, and value moved to the inventory account its item has now.
     *
     * @return list<array{account_id: int, debit_cents: int, credit_cents: int, memo: string}>
     */
    public function correctionLines(JournalEntry $entry): array
    {
        $cents = [];

        foreach ($this->inEffect($entry)->filter(fn (StockMovement $m): bool => (float) $m->qty_change === 0.0)->reverse() as $movement) {
            $memo = $movement->cogs_account_id === null ? 'Stock value moved between accounts' : self::SOLD_COST_MEMO;

            if ($movement->inventory_account_id === null) {
                $item = Item::withoutGlobalScopes()->findOrFail($movement->item_id);

                throw new RuntimeException(__('Item \':name\' is tracked but missing COGS or Inventory account configuration.', ['name' => $item->name]));
            }

            foreach ([[$movement->cogs_account_id, -$movement->total_cost_cents], [$movement->inventory_account_id, $movement->total_cost_cents]] as [$accountId, $amount]) {
                if ($accountId !== null) {
                    $key = $movement->item_id.':'.$accountId;
                    $cents[$memo][$key] = ($cents[$memo][$key] ?? 0) + $amount;
                }
            }
        }

        $lines = [];

        foreach ($cents as $memo => $byAccount) {
            foreach (array_filter($byAccount) as $key => $amount) {
                $lines[] = [
                    'account_id' => (int) explode(':', $key)[1],
                    'debit_cents' => max(0, $amount),
                    'credit_cents' => max(0, -$amount),
                    'memo' => $memo,
                ];
            }
        }

        return $lines;
    }

    /**
     * Whether an edit receives the same of an item as before. If so, the
     * receipts stay as they are and only follow their lines, which every save
     * writes anew, and the document's date.
     *
     * @param  Collection<int, StockMovement>  $received
     * @param  list<StockReceipt>  $receipts
     * @param  list<int>  $chargedTheSame
     */
    private function keepSameReceipts(Collection $received, array $receipts, array $chargedTheSame): bool
    {
        $held = $received->filter(fn (StockMovement $m): bool => (float) $m->qty_change > 0)->keyBy('id');

        if ($held->count() !== count($receipts)) {
            return false;
        }

        $pairs = [];

        foreach ($receipts as $receipt) {
            $same = $held->last(fn (StockMovement $m): bool => $this->isSameReceipt($m, $receipt, $chargedTheSame));

            if ($same === null) {
                return false;
            }

            $held->forget($same->id);
            $pairs[] = [$same, $receipt];
        }

        foreach ($pairs as [$movement, $receipt]) {
            $this->moveToLine($movement, $receipt->context->sourceLineId, $receipt->context->movementDate);
        }

        return true;
    }

    /**
     * A receipt written before 1.6.0 cost quantity × a rounded unit cost, so
     * its total is a little off what the line costs. It is the same one when
     * that version would have written it again, and the ledger is charged the same.
     *
     * @param  list<int>  $chargedTheSame
     */
    private function isSameReceipt(StockMovement $movement, StockReceipt $receipt, array $chargedTheSame): bool
    {
        if ((float) $movement->qty_change !== (float) $receipt->qty) {
            return false;
        }

        return $movement->total_cost_cents === $receipt->totalCostCents
            || ($movement->accounts() === null
                && $movement->unit_cost_cents === $receipt->roundedUnitCostCents
                && in_array($receipt->context->accounts?->inventory, $chargedTheSame, true));
    }

    /**
     * The accounts each item on an entry was posted to.
     *
     * @return array<int, StockAccounts> by item id
     */
    public function accountsOf(JournalEntry $entry): array
    {
        return $this->accountsUsed(Company::findOrFail($entry->company_id), $entry, $this->inEffect($entry));
    }

    /**
     * The accounts an entry posted each of its items to. The movements keep
     * them since 1.6.0. For older ones they are worked out from the amounts on
     * the entry: the accounts an item has now only if the entry adds up with
     * them, or else the ones it does add up with.
     *
     * @param  Collection<int, StockMovement>  $movements  the entry's, in effect
     * @param  (Closure(array<int, StockAccounts>, array<int, string>): (array<int, string>|null))|null  $exactly  tries with what the edited document itself says
     * @return array<int, StockAccounts> by item id
     */
    private function accountsUsed(Company $company, JournalEntry $entry, Collection $movements, ?Closure $exactly = null): array
    {
        $used = [];
        $unknown = [];

        foreach ($movements->groupBy('item_id') as $itemId => $ofItem) {
            $now = StockAccounts::of(Item::withoutGlobalScopes()->findOrFail($itemId), $company);
            $moved = $ofItem->filter(fn (StockMovement $m): bool => (float) $m->qty_change !== 0.0);
            $kept = $moved->map(fn (StockMovement $m): ?StockAccounts => $m->accounts())->filter()->first();

            if ($kept !== null) {
                $used[$itemId] = new StockAccounts($kept->inventory, $kept->cogs ?: $now->cogs);
            } elseif ($moved->isEmpty()) {
                // Only corrections are left: an earlier edit took the item off the document.
                $used[$itemId] = new StockAccounts($now->inventory, (int) $ofItem->whereNotNull('cogs_account_id')->value('cogs_account_id') ?: $now->cogs);
            } else {
                // First guess: the account the item had when it was given another, if it was.
                $unknown[$itemId] = new StockAccounts((int) ($moved->first()->item_account_id ?? $now->inventory), $now->cogs);
            }
        }

        if ($unknown === []) {
            return $used;
        }

        $now = array_map(fn (StockAccounts $accounts): string => $accounts->inventory.':'.($this->sold($entry) ? $accounts->cogs : 0), $unknown);
        $found = ($exactly === null ? null : $exactly($used, $now)) ?? $this->matchCosts($entry, $movements, $used, $now) ?? [];

        foreach ($unknown as $itemId => $accounts) {
            [$inventory, $cogs] = array_map(intval(...), explode(':', $found[$itemId] ?? $now[$itemId]));

            $used[$itemId] = new StockAccounts($inventory, $cogs ?: $accounts->cogs);
        }

        return $used;
    }

    /**
     * Match the items whose accounts an entry's movements don't name with the
     * amounts on it, by what their movements cost.
     *
     * @param  Collection<int, StockMovement>  $movements
     * @param  array<int, StockAccounts>  $used  the accounts of the other items
     * @param  array<int, string>  $now  item id => inventory:cost of goods sold, as the items have them now
     * @param  array<int, string>  $parts  movement id => its line's class and location
     * @return array<int, string>|null
     */
    private function matchCosts(JournalEntry $entry, Collection $movements, array $used, array $now, array $parts = []): ?array
    {
        $cents = array_fill_keys(array_keys($now), []);
        $posted = $this->inventoryOnLines($entry, $now, $parts !== []);
        $rounding = 2 + $entry->lines->count();

        foreach ($movements as $movement) {
            $part = $parts[(int) $movement->id] ?? '';
            $itemId = (int) $movement->item_id;

            if ((float) $movement->qty_change === 0.0) {
                continue;
            }

            if (isset($now[$itemId])) {
                $cents[$itemId][$part] = ($cents[$itemId][$part] ?? 0) + $movement->total_cost_cents;
                // Receipts were valued at a unit cost rounded to the cent.
                $rounding += (int) ceil((float) $movement->qty_change / 2);
            } else {
                $account = $used[$itemId]->inventory.':'.($this->sold($entry) ? $used[$itemId]->cogs : 0);
                $posted[$account][$part] = ($posted[$account][$part] ?? 0) - $movement->total_cost_cents;
            }
        }

        $found = $this->match($cents, $now, $posted);

        if ($found !== null || $parts !== []) {
            return $found;
        }

        if (! $this->sold($entry)) {
            $found = $this->match($cents, $now, $posted, $rounding) ?? $this->match($cents, $now, $posted, $rounding, others: true);
        }

        // Nothing adds up: an item takes the accounts it has now if the entry uses them, or else the nearest amount.
        foreach ($found === null && $posted !== [] ? $now : [] as $itemId => $account) {
            $found[$itemId] = isset($posted[$account]) ? $account : (string) collect($posted)
                ->map(fn (array $parts): int => abs(array_sum($parts) - array_sum($cents[$itemId])))
                ->sort()->keys()->first();
        }

        return $found;
    }

    /**
     * @param  array<int, array<string, int>>  $cents
     * @param  array<int, string>  $now
     * @param  array<string, array<string, int>>  $posted
     * @return array<int, string>|null
     */
    private function match(array $cents, array $now, array $posted, int $tolerance = 0, bool $others = false): ?array
    {
        // An item that came to nothing is on no line, and an account the other lines explain in full has no item.
        $cents = array_filter($cents, fn (array $parts): bool => array_filter($parts) !== []);
        $posted = array_filter($posted, fn (array $parts): bool => array_filter($parts) !== []);

        return AmountMatch::find($cents, $now, $posted, $tolerance, $others);
    }

    /**
     * Match them by what the edited bill charges for them: when only a memo
     * changed, the bill adds up to its old entry exactly with the right ones.
     *
     * @param  list<array{line: BillLine|null, account_id: int, part: string, cents: int}>  $charges
     * @param  array<int, StockAccounts>  $used
     * @param  array<int, string>  $now
     * @return array<int, string>|null
     */
    private function matchCharges(Company $company, JournalEntry $entry, HeldStock $held, array $charges, bool $foreign, array $used, array $now): ?array
    {
        $posted = [];
        $cents = array_fill_keys(array_keys($now), []);

        foreach ($entry->lines as $line) {
            $amount = $foreign ? (int) $line->foreign_debit_cents - (int) $line->foreign_credit_cents : $line->debit_cents - $line->credit_cents;
            $posted[$line->account_id.':0'][self::part($line)] = ($posted[$line->account_id.':0'][self::part($line)] ?? 0) + $amount;
        }

        // Corrections were never part of what the bill charged.
        foreach ($foreign ? [] : $this->correctionLines($entry) as $line) {
            $posted[$line['account_id'].':0'][self::WHOLE_DOCUMENT] = ($posted[$line['account_id'].':0'][self::WHOLE_DOCUMENT] ?? 0) - $line['debit_cents'] + $line['credit_cents'];
        }

        foreach ($charges as ['line' => $line, 'account_id' => $accountId, 'part' => $part, 'cents' => $amount]) {
            $itemId = (int) $line?->item_id;

            if ($line !== null && $held->covers($line)) {
                if (isset($now[$itemId])) {
                    $cents[$itemId][$part] = ($cents[$itemId][$part] ?? 0) + $amount;

                    continue;
                }

                $accountId = ($used[$itemId] ?? StockAccounts::of($line->item, $company))->inventory;
            }

            $posted[$accountId.':0'][$part] = ($posted[$accountId.':0'][$part] ?? 0) - $amount;
        }

        // Stock is only ever in an inventory account. Leaving the others out lets their lines change.
        $inventory = array_flip($this->inventoryAccounts($entry, $now));

        return $this->match($cents, $now, array_filter($posted, fn (string $account): bool => isset($inventory[(int) $account]), ARRAY_FILTER_USE_KEY));
    }

    /**
     * The inventory accounts an entry posted to, and the ones its items have now.
     *
     * @param  array<int, string>  $now
     * @return list<int>
     */
    private function inventoryAccounts(JournalEntry $entry, array $now): array
    {
        $posted = Account::withoutGlobalScopes()
            ->whereIn('id', $entry->lines->pluck('account_id')->unique()->all())
            ->where('subtype', AccountSubtype::Inventory)
            ->pluck('id');

        return array_values([...$posted->map(fn ($id): int => (int) $id), ...array_map(intval(...), $now)]);
    }

    /**
     * What an entry posted to inventory accounts, by account and part. A sale's
     * lines name the cost of goods sold account too, in the line before.
     *
     * @param  array<int, string>  $now
     * @return array<string, array<string, int>> inventory:cost of goods sold => class and location => cents
     */
    private function inventoryOnLines(JournalEntry $entry, array $now, bool $byPart): array
    {
        $lines = $entry->lines->sortBy('line_order')->values();
        $posted = [];
        $inventoryAccounts = [];

        if (! $this->sold($entry)) {
            $inventoryAccounts = $this->inventoryAccounts($entry, $now);

            foreach (array_filter($this->correctionLines($entry), fn (array $line): bool => in_array($line['account_id'], $inventoryAccounts, true)) as $line) {
                $posted[$line['account_id'].':0'][''] = ($posted[$line['account_id'].':0'][''] ?? 0) - $line['debit_cents'] + $line['credit_cents'];
            }
        }

        foreach ($lines as $i => $line) {
            $before = $i > 0 ? $lines[$i - 1] : null;

            $account = match (true) {
                $line->memo === 'Inventory consumed' && $before?->memo === 'COGS' => $line->account_id.':'.$before->account_id,
                in_array((int) $line->account_id, $inventoryAccounts, true) => $line->account_id.':0',
                default => null,
            };

            if ($account !== null) {
                $part = $byPart ? self::part($line) : '';
                $posted[$account][$part] = ($posted[$account][$part] ?? 0) + $line->debit_cents - $line->credit_cents;
            }
        }

        return $posted;
    }

    /** Whether an entry is of a document that sells stock. */
    private function sold(JournalEntry $entry): bool
    {
        return in_array($entry->source_type, [Invoice::class, SalesReceipt::class], true);
    }

    /** The class and location of a line, which tell amounts on the same account apart. */
    public static function part(BillLine|InvoiceLine|SalesReceiptLine|JournalLine $line): string
    {
        return $line->class_id.':'.$line->location_id;
    }

    /**
     * Items the document had before this edit and never moved: they weren't
     * tracked yet when it was posted.
     *
     * @param  Collection<int, StockMovement>  $movements
     * @return list<int>
     */
    private function neverMoved(JournalEntry $entry, Collection $movements): array
    {
        return array_values(array_diff($this->linesBeforeEdit->itemIds($entry), $this->itemIds($movements)));
    }

    private function correctionContext(JournalEntry $entry, ?string $notes, StockAccounts $accounts, ?CarbonInterface $date = null): MovementContext
    {
        return MovementContext::for($date ?? $entry->entry_date, $entry->source_type, $entry->source_id, null, (int) $entry->id, $notes, $accounts);
    }

    private function moveToLine(StockMovement $movement, ?int $lineId, CarbonInterface $date): void
    {
        $movement->forceFill([
            'source_line_id' => $lineId,
            'movement_date' => $date->toDateString(),
        ])->save();
    }

    /**
     * @param  Collection<int, StockMovement>  $movements
     * @return list<int>
     */
    private function itemIds(Collection $movements): array
    {
        return array_values($movements->filter(fn (StockMovement $m): bool => (float) $m->qty_change !== 0.0)->map(fn (StockMovement $m): int => (int) $m->item_id)->unique()->all());
    }

    /**
     * @return Collection<int, StockMovement> newest first
     */
    protected function inEffect(JournalEntry $entry): Collection
    {
        return StockMovement::query()->inEffect('journal_entry_id', (int) $entry->id)->orderByDesc('id')->get()->toBase();
    }
}
