<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\HasRowVersion;
use App\Concerns\RecordsApiTombstones;
use App\Enums\TaxReturnStatus;
use App\Support\Locales;
use App\Support\Tax\FlatRateScheme;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'company_id', 'name', 'registration_number', 'payable_account_id',
    'flat_rate_scheme', 'flat_rate_income_account_id', 'flat_rate_expense_account_id',
    'is_active',
])]
class TaxAgency extends Model
{
    use BelongsToCompany, HasRowVersion, RecordsApiTombstones;

    /**
     * @return BelongsTo<Account, $this>
     */
    public function payableAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'payable_account_id');
    }

    /**
     * Where a filed return posts the flat rate VAT less the VAT charged on
     * sales, when the agency is on HMRC's Flat Rate Scheme.
     *
     * @return BelongsTo<Account, $this>
     */
    public function flatRateIncomeAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'flat_rate_income_account_id');
    }

    /**
     * Where a filed return posts the input VAT the Flat Rate Scheme does not
     * let the business reclaim.
     *
     * @return BelongsTo<Account, $this>
     */
    public function flatRateExpenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'flat_rate_expense_account_id');
    }

    /**
     * The agency's time on HMRC's Flat Rate Scheme — its rates and the day it
     * left — or null when it is not on the scheme.
     */
    public function flatRateScheme(): ?FlatRateScheme
    {
        return FlatRateScheme::fromAgency($this);
    }

    /**
     * Locale-aware name for document chrome. Stored names stay English so
     * lookups by "Canada Revenue Agency" keep working.
     */
    public function label(): string
    {
        return Locales::name($this->name);
    }

    /**
     * @return HasMany<TaxCode, $this>
     */
    public function taxCodes(): HasMany
    {
        return $this->hasMany(TaxCode::class, 'agency_id');
    }

    /**
     * @return HasMany<TaxReturn, $this>
     */
    public function taxReturns(): HasMany
    {
        return $this->hasMany(TaxReturn::class);
    }

    /**
     * Whether any filed tax return for this agency covers the given date.
     */
    public function isFiledFor(CarbonInterface $date): bool
    {
        return $this->taxReturns()
            ->where('status', TaxReturnStatus::Filed->value)
            ->whereDate('period_start', '<=', $date)
            ->whereDate('period_end', '>=', $date)
            ->exists();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'flat_rate_scheme' => 'array',
            'is_active' => 'boolean',
        ];
    }
}
