<?php

namespace App\Models;

use App\Concerns\RefusesRouteBinding;
use App\Enums\DocumentLineType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonInterface|null $service_date
 * @property string|null $line_discount_pct
 * @property int|null $class_id
 * @property int|null $location_id
 * @property int|null $line_discount_cents
 * @property DocumentLineType $line_type
 * @property string|null $rate_pct
 * @property int|null $tax_override_cents
 * @property int|null $secondary_tax_override_cents
 */
#[Fillable([
    'line_type', 'rate_pct', 'invoice_id', 'item_id', 'sales_order_line_id', 'account_id', 'description', 'service_date',
    'quantity', 'unit_price_cents', 'line_discount_cents', 'line_discount_pct',
    'line_markup_cents', 'line_markup_pct', 'tax_code_id', 'secondary_tax_code_id', 'secondary_tax_cents',
    'line_subtotal_cents', 'line_tax_cents', 'line_total_cents', 'line_order',
    'tax_override_cents', 'secondary_tax_override_cents',
    'class_id', 'location_id', 'fund_id',
])]
class InvoiceLine extends Model
{
    use RefusesRouteBinding;

    /** @var array<string, mixed> */
    protected $attributes = ['line_type' => 'standard'];

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * The sales order line this invoice line fulfills, if any.
     *
     * @return BelongsTo<SalesOrderLine, $this>
     */
    public function salesOrderLine(): BelongsTo
    {
        return $this->belongsTo(SalesOrderLine::class);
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
            'service_date' => 'date:Y-m-d',
            'quantity' => 'decimal:4',
            'line_type' => DocumentLineType::class,
            'rate_pct' => 'decimal:4',
            'unit_price_cents' => 'integer',
            'line_discount_cents' => 'integer',
            'line_discount_pct' => 'decimal:4',
            'line_markup_cents' => 'integer',
            'line_markup_pct' => 'decimal:4',
            'line_subtotal_cents' => 'integer',
            'line_tax_cents' => 'integer',
            'secondary_tax_cents' => 'integer',
            'tax_override_cents' => 'integer',
            'secondary_tax_override_cents' => 'integer',
            'line_total_cents' => 'integer',
        ];
    }
}
