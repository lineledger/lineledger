<?php

namespace App\Services\Inventory;

use App\Enums\AccountSubtype;
use App\Exceptions\Inventory\StockInUseException;
use App\Models\Account;
use App\Models\Company;
use App\Models\InvoiceLine;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\SalesReceiptLine;
use App\Models\StockMovement;
use Carbon\CarbonInterface;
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

    public function __construct(protected InventoryCostingFactory $costingFactory) {}

    /**
     * The stock a document holds before it is edited. Ask before its journal
     * lines are rewritten: they can be the only record of the accounts used.
     */
    public function held(Company $company, JournalEntry $entry): HeldStock
    {
        $movements = $this->inEffect($entry);

        return new HeldStock($this->itemIds($movements), $this->accountsUsed($company, $entry, $movements));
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
        $accounts = $this->accountsUsed($company, $entry, $movements);
        $held = $movements->filter(fn (StockMovement $m): bool => (float) $m->qty_change < 0)->keyBy('id');
        $kept = [];

        foreach ($lines as $line) {
            $same = $held->last(fn (StockMovement $m): bool => (int) $m->item_id === (int) $line->item_id
                && (float) $m->qty_change === -(float) $line->quantity);

            if ($same !== null) {
                $held->forget($same->id);
                $this->moveToLine($same, (int) $line->id, $date);
                $kept[(int) $line->id] = $same;
            }
        }

        $costing = $this->costingFactory->for($company);

        foreach ($held->groupBy('item_id') as $itemId => $changed) {
            $correction = $this->correctionContext($entry, $changed->first()->notes, $accounts[$itemId], $date);

            $costing->replace(Item::withoutGlobalScopes()->findOrFail($itemId), $changed, [], $correction);
        }

        return new HeldStock($this->itemIds($movements), $accounts, $kept);
    }

    /**
     * Journal lines for what units already sold turned out to cost: more goes
     * from the inventory account to cost of goods sold, and less the other way.
     *
     * @return list<array{account_id: int, debit_cents: int, credit_cents: int, memo: string}>
     */
    public function correctionLines(JournalEntry $entry): array
    {
        $lines = [];

        $corrections = $this->inEffect($entry)
            ->filter(fn (StockMovement $m): bool => (float) $m->qty_change === 0.0)
            ->groupBy(fn (StockMovement $m): string => $m->item_id.':'.$m->inventory_account_id.':'.$m->cogs_account_id);

        foreach ($corrections as $movements) {
            $cost = -(int) $movements->sum('total_cost_cents');

            if ($cost === 0) {
                continue;
            }

            $first = $movements->first();

            if (! $first->inventory_account_id || ! $first->cogs_account_id) {
                $item = Item::withoutGlobalScopes()->findOrFail($first->item_id);

                throw new RuntimeException(__('Item \':name\' is tracked but missing COGS or Inventory account configuration.', ['name' => $item->name]));
            }

            foreach ([[$first->cogs_account_id, $cost], [$first->inventory_account_id, -$cost]] as [$accountId, $cents]) {
                $lines[] = [
                    'account_id' => (int) $accountId,
                    'debit_cents' => max(0, $cents),
                    'credit_cents' => max(0, -$cents),
                    'memo' => self::SOLD_COST_MEMO,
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
     * The accounts an entry posted each of its items to. The movements keep
     * them since 1.6.0. For older ones the entry's lines are the record: the
     * accounts an item has now if the entry used them, or else the ones on the
     * entry that no other item accounts for and that come closest in amount.
     *
     * @param  Collection<int, StockMovement>  $movements  the entry's, in effect
     * @return array<int, StockAccounts> by item id
     */
    private function accountsUsed(Company $company, JournalEntry $entry, Collection $movements): array
    {
        $used = [];
        $unknown = [];

        foreach ($movements->groupBy('item_id') as $itemId => $ofItem) {
            $now = StockAccounts::of(Item::withoutGlobalScopes()->findOrFail($itemId), $company);
            $kept = $ofItem->map(fn (StockMovement $m): ?StockAccounts => $m->accounts())->filter()->first();

            if ($kept !== null) {
                $used[$itemId] = new StockAccounts($kept->inventory, $kept->cogs ?: $now->cogs);
            } else {
                $unknown[$itemId] = $now;
            }
        }

        $posted = $unknown === [] ? [] : $this->accountsOnLines($entry);

        foreach ($unknown as $itemId => $now) {
            $same = fn (array $candidate, StockAccounts $accounts): bool => $candidate['inventory'] === $accounts->inventory
                && in_array($candidate['cogs'], [0, $accounts->cogs], true);

            if ($posted === [] || array_any($posted, fn (array $candidate): bool => $same($candidate, $now))) {
                $used[$itemId] = $now;

                continue;
            }

            $free = array_filter($posted, fn (array $candidate): bool => ! array_any($unknown, fn (StockAccounts $accounts): bool => $same($candidate, $accounts)));
            $cost = abs((int) $movements->where('item_id', $itemId)->sum('total_cost_cents'));

            $closest = collect($free ?: $posted)->sortBy(fn (array $candidate): int => abs($candidate['cents'] - $cost))->first();

            $used[$itemId] = new StockAccounts($closest['inventory'], $closest['cogs'] ?: $now->cogs);
        }

        return $used;
    }

    /**
     * The inventory accounts an entry posted to. A sale's lines name the cost
     * of goods sold account too, in the line before.
     *
     * @return list<array{inventory: int, cogs: int, cents: int}>
     */
    private function accountsOnLines(JournalEntry $entry): array
    {
        $lines = $entry->lines->sortBy('line_order')->values();
        $posted = [];

        foreach ($lines as $i => $line) {
            $before = $i > 0 ? $lines[$i - 1] : null;

            if ($line->memo === 'Inventory consumed' && $before?->memo === 'COGS') {
                $posted[] = ['inventory' => (int) $line->account_id, 'cogs' => (int) $before->account_id, 'cents' => abs($line->credit_cents - $line->debit_cents)];
            }
        }

        if ($posted !== []) {
            return $posted;
        }

        $inventoryAccounts = Account::withoutGlobalScopes()
            ->whereIn('id', $lines->pluck('account_id')->unique()->all())
            ->where('subtype', AccountSubtype::Inventory)
            ->pluck('id');

        return array_values($lines->whereIn('account_id', $inventoryAccounts)->groupBy('account_id')
            ->map(fn (Collection $ofAccount, int $accountId): array => [
                'inventory' => $accountId,
                'cogs' => 0,
                'cents' => abs((int) $ofAccount->sum(fn (JournalLine $line): int => $line->debit_cents - $line->credit_cents)),
            ])->all());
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
        return array_values($movements->map(fn (StockMovement $m): int => (int) $m->item_id)->unique()->all());
    }

    /**
     * @return Collection<int, StockMovement> newest first
     */
    protected function inEffect(JournalEntry $entry): Collection
    {
        return StockMovement::query()->inEffect('journal_entry_id', (int) $entry->id)->orderByDesc('id')->get()->toBase();
    }
}
