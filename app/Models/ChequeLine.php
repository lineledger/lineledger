<?php

namespace App\Models;

use App\Concerns\RefusesRouteBinding;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int|null $class_id
 * @property int|null $location_id
 */
#[Fillable([
    'cheque_id', 'account_id', 'contact_id', 'description',
    'amount_cents', 'tax_code_id', 'secondary_tax_code_id', 'secondary_tax_cents', 'secondary_tax_override_cents', 'tax_cents', 'tax_override_cents', 'line_order',
    'class_id', 'location_id', 'fund_id',
    'business_use_percent', 'full_amount_cents',
])]
class ChequeLine extends Model
{
    use RefusesRouteBinding;

    /**
     * @return BelongsTo<Cheque, $this>
     */
    public function cheque(): BelongsTo
    {
        return $this->belongsTo(Cheque::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withoutGlobalScopes();
    }

    /**
     * The customer (AR line) or vendor (AP line) this line belongs to. Null on an
     * ordinary expense line, where the cheque's payee is the only counterparty.
     *
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withoutGlobalScopes();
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
