<?php

namespace Tests\Support\Inventory;

use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\StockMovement;
use App\Services\Inventory\DocumentStock;
use App\Services\Inventory\HeldStock;
use App\Services\Inventory\MovementContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What the posters of 1.5.8 did with stock: an edit undid every movement the
 * entry ever had, also the ones an earlier edit had undone, and wrote them anew
 * at a unit cost rounded to the cent, to the accounts the items had by then.
 */
class OldDocumentStock extends DocumentStock
{
    public function held(Company $company, JournalEntry $entry, array $charges, bool $foreign): HeldStock
    {
        $this->undo($company, $entry);

        return new HeldStock;
    }

    public function receive(Company $company, JournalEntry $entry, array $receipts, HeldStock $stock = new HeldStock, array $chargedTheSame = [], int $roundingCents = 0): void
    {
        foreach ($receipts as $receipt) {
            $this->costingFactory->for($company)->recordReceipt($receipt->item, $receipt->qty, (int) $receipt->roundedUnitCostCents, $receipt->context);
        }
    }

    public function undo(Company $company, JournalEntry $entry, ?MovementContext $ctx = null): void
    {
        $movements = StockMovement::query()->where('journal_entry_id', $entry->id)->whereNull('reversal_of_movement_id')->orderByDesc('id')->get();

        foreach ($movements as $movement) {
            $this->costingFactory->for($company)->reverse($movement, $ctx);
        }
    }

    public function releaseChanged(Company $company, JournalEntry $entry, Collection $lines, CarbonInterface $date): HeldStock
    {
        $this->undo($company, $entry);

        return new HeldStock;
    }

    public function correctionLines(JournalEntry $entry): array
    {
        return [];
    }
}
