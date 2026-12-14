<?php

namespace App\Models;

use App\Concerns\RefusesRouteBinding;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'expense_id', 'account_id', 'description',
    'amount_cents', 'tax_code_id', 'secondary_tax_code_id', 'secondary_tax_cents', 'secondary_tax_override_cents', 'tax_cents', 'tax_override_cents', 'line_order',
    'class_id', 'location_id', 'fund_id',
    'business_use_percent', 'full_amount_cents',
])]
class ExpenseLine extends Model
{
    use RefusesRouteBinding;

    /**
     * @return BelongsTo<Expense, $this>
     */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<TaxCode, $this>
     */
    public function taxCode(): BelongsTo
    {
        return $this->belongsTo(TaxCode::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<TaxCode, $this>
     */
    public function secondaryTaxCode(): BelongsTo
    {
        return $this->belongsTo(TaxCode::class, 'secondary_tax_code_id')->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Classification, $this>
     */
    public function classification(): BelongsTo
    {
        return $this->belongsTo(Classification::class, 'class_id');
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'tax_cents' => 'integer',
            'tax_override_cents' => 'integer',
            'secondary_tax_cents' => 'integer',
            'secondary_tax_override_cents' => 'integer',
            'business_use_percent' => 'decimal:2',
            'full_amount_cents' => 'integer',
        ];
    }
}
