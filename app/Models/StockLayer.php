<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'company_id', 'item_id', 'stock_movement_id',
    'qty_remaining', 'unit_cost_cents', 'value_remaining_cents',
])]
class StockLayer extends Model
{
    use BelongsToCompany;

    /**
     * What the rest of the layer is worth. A layer from before the value was
     * kept (null) is worth quantity × unit cost.
     */
    public function valueCents(): int
    {
        return $this->value_remaining_cents ?? (int) round((float) $this->qty_remaining * (int) $this->unit_cost_cents);
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * @return BelongsTo<StockMovement, $this>
     */
    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'qty_remaining' => 'decimal:4',
            'unit_cost_cents' => 'integer',
            'value_remaining_cents' => 'integer',
        ];
    }
}
