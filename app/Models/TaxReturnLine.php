<?php

namespace App\Models;

use App\Concerns\RefusesRouteBinding;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable([
    'tax_return_id', 'journal_line_id', 'journal_entry_id',
    'bucket', 'amount_cents',
    'entry_no', 'entry_date',
    'source_type', 'source_id',
    'doc_label', 'is_reversal', 'line_order',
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entry_date' => 'date:Y-m-d',
            'amount_cents' => 'integer',
            'is_reversal' => 'boolean',
        ];
    }
}
