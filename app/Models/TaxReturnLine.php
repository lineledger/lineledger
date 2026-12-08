<?php

namespace App\Models;

use App\Concerns\RefusesRouteBinding;
use App\Enums\FlatRateTreatment;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable([
    'tax_return_id', 'journal_line_id', 'journal_entry_id',
    'bucket', 'amount_cents',
    'entry_no', 'entry_date',
    'source_type', 'source_id',
    'doc_label', 'is_reversal', 'flat_rate_treatment', 'line_order',
])]
class TaxReturnLine extends Model
{
    use RefusesRouteBinding;

    /**
     * @return BelongsTo<TaxReturn, $this>
     */
    public function taxReturn(): BelongsTo
    {
        return $this->belongsTo(TaxReturn::class);
    }

    /**
     * @return BelongsTo<JournalLine, $this>
     */
    public function journalLine(): BelongsTo
    {
        return $this->belongsTo(JournalLine::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class)->withoutGlobalScopes();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * How the line was treated under HMRC's Flat Rate Scheme when the return
     * was filed. Null for a line dated on a day off the scheme, and on every
     * return that was not under it.
     */
    public function flatRateTreatment(): ?FlatRateTreatment
    {
        // Read through the cast as mixed: most lines carry none.
        $treatment = $this->getAttribute('flat_rate_treatment');

        return $treatment instanceof FlatRateTreatment ? $treatment : null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entry_date' => 'date:Y-m-d',
            'amount_cents' => 'integer',
            'is_reversal' => 'boolean',
            // How the line was treated under HMRC's Flat Rate Scheme when the
            // return was filed; null on a day off the scheme.
            'flat_rate_treatment' => FlatRateTreatment::class,
        ];
    }
}
