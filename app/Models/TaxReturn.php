<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\GuardsPostedDeletion;
use App\Concerns\HasRowVersion;
use App\Concerns\RecordsApiTombstones;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Posting\PostedDocumentDeletionException;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Tax\FlatRateFigures;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'company_id', 'tax_agency_id', 'tax_return_no',
    'period_start', 'period_end', 'status',
    'collected_cents', 'paid_cents', 'other_adjustments_cents', 'net_cents',
    'adjustment_journal_entry_id',
    'filing_reference', 'notes', 'excluded_journal_line_ids', 'outside_scheme_journal_line_ids',
    'reconciliation', 'vat_boxes', 'flat_rate',
    'filed_at', 'filed_by_user_id',
    'voided_at', 'voided_by_user_id', 'void_reason',
])]
class TaxReturn extends Model
{
    use BelongsToCompany, GuardsPostedDeletion, HasFactory, HasRowVersion, RecordsApiTombstones, SoftDeletes;

    /**
     * The entry GuardsPostedDeletion checks: filing posts the return's
     * adjustments as one entry, when any are coded to another account.
     */
    public function postedEntryColumn(): string
    {
        return 'adjustment_journal_entry_id';
    }

    protected static function booted(): void
    {
        // GuardsPostedDeletion sees only that entry, and most filings post
        // none. A filed return is a legal filing, so no path deletes it: it is
        // voided first. A voided one goes only through TransactionDeleter,
        // which keeps a record of the filing.
        static::deleting(function (TaxReturn $return): void {
            $status = $return->getAttribute('status');

            if ($status === TaxReturnStatus::Draft || ($status === TaxReturnStatus::Void && TransactionDeleter::running())) {
                return;
            }

            throw new PostedDocumentDeletionException(__('Tax return :no has been filed and cannot be deleted this way. Void it, then delete it from its page.', ['no' => $return->tax_return_no]));
        });
    }

    /**
     * @return BelongsTo<TaxAgency, $this>
     */
    public function taxAgency(): BelongsTo
    {
        return $this->belongsTo(TaxAgency::class);
    }

    /**
     * @return HasMany<TaxReturnLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(TaxReturnLine::class)->orderBy('line_order');
    }

    /**
     * @return HasMany<TaxReturnAdjustment, $this>
     */
    public function adjustments(): HasMany
    {
        return $this->hasMany(TaxReturnAdjustment::class)->orderBy('line_order');
    }

    /**
     * The journal entry filing posted for the adjustments coded to an account
     * other than the agency's payable account. Null when none were.
     *
     * @return BelongsTo<JournalEntry, $this>
     */
    public function adjustmentJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'adjustment_journal_entry_id');
    }

    /**
     * @return HasMany<TaxReturnPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(TaxReturnPayment::class)->orderByDesc('payment_date');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function filedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'filed_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by_user_id');
    }

    /**
     * @return MorphMany<Attachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * The Flat Rate Scheme calculation frozen when the return was filed. Null
     * for a draft — its figures are worked out live — and for a return that
     * was not under the scheme.
     */
    public function frozenFlatRate(): ?FlatRateFigures
    {
        // Read through the cast as mixed: most returns have no snapshot.
        $snapshot = $this->getAttribute('flat_rate');

        return is_array($snapshot) && $snapshot !== []
            ? FlatRateFigures::fromArray($snapshot)
            : null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'status' => TaxReturnStatus::class,
            'collected_cents' => 'integer',
            'paid_cents' => 'integer',
            'other_adjustments_cents' => 'integer',
            'net_cents' => 'integer',
            'excluded_journal_line_ids' => 'array',
            'outside_scheme_journal_line_ids' => 'array',
            'reconciliation' => 'array',
            'vat_boxes' => 'array',
            'flat_rate' => 'array',
            'filed_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }
}
