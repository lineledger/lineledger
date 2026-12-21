<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One generated month of book depreciation for one asset — the idempotency
 * ledger behind the nightly depreciation generator. `period` is the first day
 * of the depreciated month; `journal_entry_id` points at the draft the month
 * was bundled into. Cascades away with the journal entry, so deleting a draft
 * re-opens its months; voiding a posted entry keeps the rows (month stays done).
 *
 * @property CarbonInterface $period
 */
#[Fillable([
    'company_id',
    'asset_id',
    'journal_entry_id',
    'period',
    'amount_cents',
])]
class AssetDepreciationEntry extends Model
{
    use BelongsToCompany;

    /**
     * One asset's generated months as DepreciationSchedule takes them, keyed by
     * first-of-month Y-m-d. The entries need their journalEntry loaded.
     *
     * @param  iterable<self>  $entries
     * @return array<string, array{amount_cents: int, voided: bool}>
     */
    public static function byMonth(iterable $entries): array
    {
        $months = [];

        foreach ($entries as $entry) {
            $months[$entry->period->format('Y-m-d')] = [
                'amount_cents' => (int) $entry->amount_cents,
                'voided' => $entry->journalEntry?->isVoided() === true,
            ];
        }

        return $months;
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period' => 'date:Y-m-d',
            'amount_cents' => 'integer',
        ];
    }
}
