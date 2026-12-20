<?php

namespace App\Services\Inventory;

use App\Exceptions\Inventory\StockInUseException;
use App\Models\Company;
use App\Models\InvoiceLine;
use App\Models\Item;
use App\Models\JournalEntry;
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
    public function __construct(protected InventoryCostingFactory $costingFactory) {}

    /**
     * The stock a document holds before it is edited.
     */
    public function held(JournalEntry $entry): HeldStock
    {
        return new HeldStock($this->itemIds($this->inEffect($entry)));
    }

    /**
     * Record what a purchase brings in. On an edit, an item whose receipts are
     * the same as before is left alone and the rest are replaced.
     *
     * $sameCost: the ledger is charged the same for the stock as before. A
     * receipt recorded by an older version, which rounded the cost of each
     * unit, then counts as unchanged although its total is a little off.
     *
     * @param  list<StockReceipt>  $receipts
     *
     * @throws StockInUseException
     */
    public function receive(Company $company, JournalEntry $entry, array $receipts, bool $sameCost = false): void
    {
        $held = $this->inEffect($entry)->groupBy('item_id');
        $wanted = collect($receipts)->groupBy(fn (StockReceipt $receipt): int => (int) $receipt->item->id);
        $costing = $this->costingFactory->for($company);

        foreach ($held->keys()->merge($wanted->keys())->unique() as $itemId) {
            $received = $held->get($itemId) ?? new Collection;
            $new = array_values($wanted->get($itemId)?->all() ?? []);

            if ($this->keepSameReceipts($received, $new, $sameCost)) {
                continue;
            }

            $item = $new[0]->item ?? Item::withoutGlobalScopes()->findOrFail($itemId);

            $costing->replaceReceipts($item, $received, $new);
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

        foreach ($movements->filter(fn (StockMovement $m): bool => (float) $m->qty_change < 0) as $issue) {
            $costing->reverse($issue, $ctx);
        }

        $received = $movements->filter(fn (StockMovement $m): bool => (float) $m->qty_change >= 0)->groupBy('item_id');

        foreach ($received as $itemId => $receipts) {
            $costing->replaceReceipts(Item::withoutGlobalScopes()->findOrFail($itemId), $receipts, [], $ctx);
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
        $held = $this->inEffect($entry)->keyBy('id');
        $itemIds = $this->itemIds($held);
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

        foreach ($held as $movement) {
            $costing->reverse($movement);
        }

        return new HeldStock($itemIds, $kept);
    }

    /**
     * Journal lines for the cost of units that were sold before their receipt
     * was changed or taken back: what it adds goes from the inventory account
     * to cost of goods sold, and what it saves the other way.
     *
     * @return list<array{account_id: int, debit_cents: int, credit_cents: int, memo: string}>
     */
    public function correctionLines(Company $company, JournalEntry $entry): array
    {
        $lines = [];

        $corrections = $this->inEffect($entry)->filter(fn (StockMovement $m): bool => (float) $m->qty_change === 0.0)->groupBy('item_id');

        foreach ($corrections as $itemId => $movements) {
            $cost = -(int) $movements->sum('total_cost_cents');

            if ($cost === 0) {
                continue;
            }

            $item = Item::withoutGlobalScopes()->findOrFail($itemId);
            $cogs = (int) ($item->cogs_account_id ?? $company->default_cogs_account_id ?? 0);
            $inventory = (int) ($item->inventory_asset_account_id ?? $company->default_inventory_asset_account_id ?? 0);

            if (! $cogs || ! $inventory) {
                throw new RuntimeException("Item '{$item->name}' is tracked but missing COGS or Inventory account configuration.");
            }

            foreach ([[$cogs, $cost], [$inventory, -$cost]] as [$accountId, $cents]) {
                $lines[] = [
                    'account_id' => $accountId,
                    'debit_cents' => max(0, $cents),
                    'credit_cents' => max(0, -$cents),
                    'memo' => 'Cost of units already sold',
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
     */
    private function keepSameReceipts(Collection $received, array $receipts, bool $sameCost): bool
    {
        $held = $received->filter(fn (StockMovement $m): bool => (float) $m->qty_change > 0)->keyBy('id');

        if ($held->count() !== count($receipts)) {
            return false;
        }

        $pairs = [];

        foreach ($receipts as $receipt) {
            $same = $held->last(fn (StockMovement $m): bool => $this->isSameReceipt($m, $receipt, $sameCost));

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

    private function isSameReceipt(StockMovement $movement, StockReceipt $receipt, bool $sameCost): bool
    {
        $qty = (float) $movement->qty_change;

        if ($qty !== (float) $receipt->qty) {
            return false;
        }

        $cost = (int) $movement->total_cost_cents;

        // Older versions stored quantity × a unit cost rounded to the cent.
        return $cost === $receipt->totalCostCents
            || ($sameCost
                && $cost === (int) round($qty * $movement->unit_cost_cents)
                && abs($cost - $receipt->totalCostCents) <= $qty / 2 + 1);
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
