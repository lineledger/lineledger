<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\GuardsPostedDeletion;
use App\Concerns\HasRowVersion;
use App\Concerns\RecordsApiTombstones;
use App\Concerns\RemembersReplacedTaxCodes;
use App\Concerns\TracksCustomerRefunds;
use App\Enums\CreditMemoStatus;
use App\Services\Posting\SalesReceiptRefunds;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property CreditMemoStatus|null $status
 * @property string|null $currency_code
 * @property string|null $fx_rate
 * @property Carbon|null $credit_memo_date
 * @property bool $prices_include_tax
 * @property int|null $sales_receipt_id
 */
#[Fillable([
    'company_id', 'contact_id', 'sales_receipt_id', 'sales_rep_id', 'credit_memo_no', 'credit_memo_date',
    'status', 'subtotal_cents', 'tax_cents', 'total_cents', 'prices_include_tax',
    'currency_code', 'fx_rate', 'home_total_cents',
    'memo', 'customer_message', 'is_opening_balance', 'posted_at', 'posted_by_user_id',
    'voided_at', 'voided_by_user_id', 'journal_entry_id',
])]
class CreditMemo extends Model
{
    use BelongsToCompany, GuardsPostedDeletion, HasRowVersion, RecordsApiTombstones, RemembersReplacedTaxCodes, SoftDeletes, TracksCustomerRefunds;

    /**
     * A sales receipt reports the refunds made of it (refunded_cents and the
     * list of them), so its version and updated_at move whenever one of its
     * credit memos is linked, posted, re-totalled, renumbered, voided or
     * deleted, whichever path made the change.
     */
    protected static function booted(): void
    {
        static::created(function (CreditMemo $memo): void {
            app(SalesReceiptRefunds::class)->markChanged($memo->sales_receipt_id, (int) $memo->company_id);
        });

        static::updated(function (CreditMemo $memo): void {
            if (! $memo->wasChanged(['sales_receipt_id', 'status', 'total_cents', 'credit_memo_no', 'deleted_at'])) {
                return;
            }

            $refunds = app(SalesReceiptRefunds::class);
            $refunds->markChanged($memo->sales_receipt_id, (int) $memo->company_id);

            if ($memo->wasChanged('sales_receipt_id')) {
                $refunds->markChanged($memo->getPrevious()['sales_receipt_id'] ?? null, (int) $memo->company_id);
            }
        });

        static::deleted(function (CreditMemo $memo): void {
            app(SalesReceiptRefunds::class)->markChanged($memo->sales_receipt_id, (int) $memo->company_id);
        });
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * The sales receipt this credit memo refunds, when it was made by
     * refunding one (RefundSalesReceipt); null for any other credit memo.
     *
     * @return BelongsTo<SalesReceipt, $this>
     */
    public function salesReceipt(): BelongsTo
    {
        return $this->belongsTo(SalesReceipt::class);
    }

    /**
     * The employee credited with the sale, if any.
     *
     * @return BelongsTo<Contact, $this>
     */
    public function salesRep(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'sales_rep_id');
    }

    /**
     * @return HasMany<CreditMemoLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(CreditMemoLine::class)->orderBy('line_order');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * @return MorphMany<Attachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->latest();
    }

    /**
     * Cheques written to refund this credit memo (DR Accounts Receivable, CR Bank).
     *
     * @return HasMany<Cheque, $this>
     */
    public function refundCheques(): HasMany
    {
        return $this->hasMany(Cheque::class);
    }

    /**
     * Negative customer receipts recording a credit-card refund of this credit
     * memo (DR Accounts Receivable, CR Undeposited Funds).
     *
     * @return HasMany<CustomerReceipt, $this>
     */
    public function refundReceipts(): HasMany
    {
        return $this->hasMany(CustomerReceipt::class);
    }

    public function refundLinkColumn(): string
    {
        return 'credit_memo_id';
    }

    /**
     * The whole credit memo can be paid back to the client.
     */
    public function refundableBaseCents(): int
    {
        return (int) $this->total_cents;
    }

    public function isFullyRefunded(): bool
    {
        return (int) $this->total_cents > 0 && $this->remainingRefundableCents() === 0;
    }

    /**
     * Whether this credit memo is denominated in a foreign (non-home) currency.
     * Requires the company relation, which the poster loads before calling.
     */
    public function isForeignCurrency(): bool
    {
        return $this->currency_code !== null
            && ! $this->company->isHomeCurrency($this->currency_code);
    }

    /**
     * Recalculate totals from line items and persist.
     */
    public function recalculateTotals(): void
    {
        $this->loadMissing('lines');

        $subtotal = (int) $this->lines->sum('line_subtotal_cents');
        $tax = (int) $this->lines->sum('line_tax_cents') + (int) $this->lines->sum('secondary_tax_cents');

        $this->forceFill([
            'subtotal_cents' => $subtotal,
            'tax_cents' => $tax,
            'total_cents' => $subtotal + $tax,
        ])->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credit_memo_date' => 'date:Y-m-d',
            'status' => CreditMemoStatus::class,
            'is_opening_balance' => 'boolean',
            'subtotal_cents' => 'integer',
            'tax_cents' => 'integer',
            'total_cents' => 'integer',
            'prices_include_tax' => 'boolean',
            'home_total_cents' => 'integer',
            'posted_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }
}
