<?php

namespace App\Services\Inventory;

use App\Models\BillLine;
use App\Models\Company;
use App\Models\InvoiceLine;
use App\Models\Item;
use App\Models\SalesReceiptLine;
use App\Models\StockMovement;

/**
 * The stock a document already holds when it is edited, or nothing when it is
 * posted for the first time.
 */
final readonly class HeldStock
{
    /**
     * @param  list<int>  $itemIds  items the document has moved
     * @param  array<int, StockAccounts>  $accounts  item id => the accounts the document posted it to
     * @param  array<int, StockMovement>  $kept  line id => the movement it keeps, for lines whose stock doesn't change
     */
    public function __construct(
        private array $itemIds = [],
        private array $accounts = [],
        private array $kept = [],
    ) {}

    /**
     * The accounts to post an item's stock to: the ones the document already
     * used, so that fixing a memo doesn't move money to the account the item
     * has been given since.
     */
    public function accounts(Item $item, Company $company): StockAccounts
    {
        return $this->accounts[(int) $item->id] ?? StockAccounts::of($item, $company);
    }

    /**
     * Whether a line moves stock: its item is tracked, or the document already
     * holds stock of it. Without the second, editing a document from before an
     * item stopped being tracked would leave that stock with no document.
     */
    public function covers(BillLine|InvoiceLine|SalesReceiptLine $line): bool
    {
        return $line->item !== null
            && ($line->item->track_inventory || in_array((int) $line->item_id, $this->itemIds, true));
    }

    public function keeps(InvoiceLine|SalesReceiptLine $line): bool
    {
        return isset($this->kept[(int) $line->id]);
    }

    /**
     * What a kept line's stock cost when it was sold, or null for a line that
     * has yet to take its stock.
     */
    public function cost(InvoiceLine|SalesReceiptLine $line): ?int
    {
        return $this->keeps($line) ? -(int) $this->kept[(int) $line->id]->total_cost_cents : null;
    }
}
