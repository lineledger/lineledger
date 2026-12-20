<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Services\Inventory\MovementContext;
use App\Services\Inventory\StockAccounts;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use RuntimeException;

/**
 * @property CarbonInterface $movement_date
 */
#[Fillable([
    'company_id', 'item_id', 'movement_date',
    'qty_change', 'unit_cost_cents', 'total_cost_cents',
    'source_type', 'source_id', 'source_line_id',
    'journal_entry_id', 'reversal_of_movement_id',
    'inventory_account_id', 'cogs_account_id', 'item_account_id',
    'consumed_layers', 'notes',
])]
class StockMovement extends Model
{
    use BelongsToCompany;

    /**
     * The movements of one company, item or journal entry that still count: not
     * a reversal, and not undone by one. A movement and its reversal always
     * share all three, which is what lets the reversals be looked up the same way.
     *
     * @param  Builder<StockMovement>  $query
     * @param  'company_id'|'item_id'|'journal_entry_id'  $column
     * @return Builder<StockMovement>
     */
    public function scopeInEffect(Builder $query, string $column, int $value): Builder
    {
        return $query->where($column, $value)
            ->whereNull('reversal_of_movement_id')
            ->whereNotIn('id', self::withoutGlobalScopes()
                ->where($column, $value)
                ->whereNotNull('reversal_of_movement_id')
                ->select('reversal_of_movement_id'));
    }

    /**
     * The accounts the movement was posted to, or null for one from before
     * 1.6.0, which didn't keep them. Such a receipt also cost quantity × a unit
     * cost rounded to the cent, not exactly what the ledger was charged.
     */
    public function accounts(): ?StockAccounts
    {
        return $this->inventory_account_id === null ? null : new StockAccounts((int) $this->inventory_account_id, (int) $this->cogs_account_id);
    }

    /**
     * The inventory account the value of this stock went into or came out of:
     * the one it was posted to, unless `item_account_id` says otherwise. A
     * movement from before 1.6.0 went by the account its item had.
     */
    public function valueAccount(int $itemHasNow): int
    {
        return (int) ($this->item_account_id ?? $this->inventory_account_id ?? $itemHasNow);
    }

    /**
     * Write a movement of an item.
     *
     * @param  list<array<string, mixed>>|null  $consumedLayers  the FIFO layers a sale took its units from
     */
    public static function write(Item $item, string $qty, int $unitCostCents, int $totalCostCents, MovementContext $ctx, ?array $consumedLayers = null): self
    {
        return self::create([
            'company_id' => $item->company_id,
            'item_id' => $item->id,
            'movement_date' => $ctx->movementDate->toDateString(),
            'qty_change' => $qty,
            'unit_cost_cents' => $unitCostCents,
            'total_cost_cents' => $totalCostCents,
            'source_type' => $ctx->sourceType,
            'source_id' => $ctx->sourceId,
            'source_line_id' => $ctx->sourceLineId,
            'journal_entry_id' => $ctx->journalEntryId,
            'inventory_account_id' => $ctx->accounts?->inventory ?: null,
            'cogs_account_id' => $ctx->accounts?->cogs ?: null,
            'consumed_layers' => $consumedLayers,
            'notes' => $ctx->notes,
        ]);
    }

    /**
     * Write the movement that undoes this one, dated and described like
     * itself unless $ctx says otherwise. $accounts are the document's, for a
     * movement from before 1.6.0, which didn't keep them: its reversal does,
     * so that only the older version's own movements go without.
     */
    public function writeReversal(?MovementContext $ctx = null, ?StockAccounts $accounts = null): self
    {
        // Undoing the same movement twice would count its stock twice.
        if (self::withoutGlobalScopes()->where('item_id', $this->item_id)->where('reversal_of_movement_id', $this->id)->exists()) {
            throw new RuntimeException(__('Movement :id has already been reversed.', ['id' => $this->id]));
        }

        return self::create([
            'company_id' => $this->company_id,
            'item_id' => $this->item_id,
            'movement_date' => ($ctx->movementDate ?? $this->movement_date)->toDateString(),
            'qty_change' => bcmul((string) $this->qty_change, '-1', 4),
            'unit_cost_cents' => $this->unit_cost_cents,
            'total_cost_cents' => -$this->total_cost_cents,
            'source_type' => $ctx->sourceType ?? $this->source_type,
            'source_id' => $ctx->sourceId ?? $this->source_id,
            'source_line_id' => $ctx->sourceLineId ?? $this->source_line_id,
            'journal_entry_id' => $ctx->journalEntryId ?? $this->journal_entry_id,
            'inventory_account_id' => $this->inventory_account_id ?? ($accounts?->inventory ?: null),
            'cogs_account_id' => $this->cogs_account_id ?? ($this->inventory_account_id === null ? $accounts?->cogs ?: null : null),
            'reversal_of_movement_id' => $this->id,
            'notes' => $ctx->notes ?? "Reversal of movement {$this->id}",
        ]);
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * @return BelongsTo<StockMovement, $this>
     */
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_movement_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'movement_date' => 'date:Y-m-d',
            'qty_change' => 'decimal:4',
            'unit_cost_cents' => 'integer',
            'total_cost_cents' => 'integer',
            'consumed_layers' => 'array',
        ];
    }
}
