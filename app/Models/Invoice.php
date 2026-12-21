<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Concerns\GuardsPostedDeletion;
use App\Concerns\HasRowVersion;
use App\Concerns\RecordsApiTombstones;
use App\Concerns\RemembersReplacedTaxCodes;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Support\Currency;
use App\Support\Sales\DocumentDiscount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $invoice_date
 * @property Carbon|null $due_date
 * @property string|null $currency_code
 * @property string|null $fx_rate
 * @property int|null $home_total_cents
 * @property InvoiceStatus|null $status
 * @property bool $prices_include_tax
 * @property string|null $document_discount_pct
 * @property bool $document_discount_reduces_tax
 */
#[Fillable([
    'company_id', 'contact_id', 'sales_rep_id', 'sales_order_id', 'invoice_no', 'invoice_date', 'due_date',
    'terms_id', 'status', 'subtotal_cents', 'tax_cents', 'total_cents',
    'document_discount_cents', 'document_discount_pct', 'document_discount_reduces_tax', 'prices_include_tax',
    'currency_code', 'fx_rate', 'home_total_cents',
    'amount_paid_cents', 'reconciled_cents', 'memo', 'is_opening_balance',
    'customer_po', 'contract_contact', 'ship_date', 'ship_via', 'fob', 'tracking_no', 'customer_message',
    'posted_at', 'posted_by_user_id',
    'voided_at', 'voided_by_user_id', 'journal_entry_id', 'recurring_document_id', 'member_id',
    'form_style_id', 'reminders_enabled',
])]
class Invoice extends Model
{
    use BelongsToCompany, GuardsPostedDeletion, HasRowVersion, RecordsApiTombstones, RemembersReplacedTaxCodes, SoftDeletes;

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return BelongsTo<PaymentTerm, $this>
     */
    public function terms(): BelongsTo
    {
        return $this->belongsTo(PaymentTerm::class, 'terms_id');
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
     * The sales order this invoice was generated from, if any.
     *
     * @return BelongsTo<SalesOrder, $this>
     */
    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    /**
     * The form style (PDF template overrides) chosen for this invoice, if any.
     *
     * @return BelongsTo<FormStyle, $this>
     */
    public function formStyle(): BelongsTo
    {
        return $this->belongsTo(FormStyle::class);
    }

    /**
     * @return HasMany<InvoiceLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('line_order');
    }

    /**
     * Milestone / deposit payment requests, in display order. A presentation
     * layer over the invoice's AR balance — they post nothing to the ledger.
     *
     * @return HasMany<InvoicePaymentRequest, $this>
     */
    public function paymentRequests(): HasMany
    {
        return $this->hasMany(InvoicePaymentRequest::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * @return HasMany<ReceiptApplication, $this>
     */
    public function receiptApplications(): HasMany
    {
        return $this->hasMany(ReceiptApplication::class);
    }

    /**
     * @return BelongsTo<RecurringDocument, $this>
     */
    public function recurringDocument(): BelongsTo
    {
        return $this->belongsTo(RecurringDocument::class);
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return MorphMany<Attachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->latest();
    }

    /**
     * Total settled: cash received against the invoice plus any balance reconciled
     * away by a journal entry that already cleared AR (see {@see $reconciled_cents}).
     */
    public function settledCents(): int
    {
        return (int) $this->amount_paid_cents + (int) $this->reconciled_cents;
    }

    public function balanceCents(): int
    {
        return (int) $this->total_cents - $this->settledCents();
    }

    /**
     * Open invoices (posted or partial) that still have an outstanding balance.
     * The balance arithmetic mirrors {@see balanceCents()} as portable SQL so
     * MySQL and SQLite agree — shared by the overdue-AR insight and the dunning
     * reminder resolver.
     *
     * @param  Builder<Invoice>  $query
     */
    public function scopeOpenWithBalance(Builder $query): void
    {
        $query->whereIn('status', [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value])
            ->whereRaw('total_cents - amount_paid_cents - reconciled_cents > 0');
    }

    /**
     * Whether this invoice is denominated in a foreign (non-home) currency.
     * Its *_cents columns then hold foreign amounts. Requires the company
     * relation, which the posters load before calling this.
     */
    public function isForeignCurrency(): bool
    {
        return $this->currency_code !== null
            && ! $this->company->isHomeCurrency($this->currency_code);
    }

    /**
     * The home-currency total this invoice was posted at, for printing on a
     * paid foreign-currency invoice: the figure that went to revenue and
     * receivables at the invoice's rate, not what the payment brought in at
     * its own rate (the difference is booked as a realized FX gain or loss).
     * Null for a home-currency invoice, or one not yet paid in full, so the
     * invoice the customer still has to pay shows only what they owe.
     */
    public function paidHomeTotalCents(): ?int
    {
        if ($this->status !== InvoiceStatus::Paid || $this->home_total_cents === null) {
            return null;
        }

        return $this->isForeignCurrency() ? (int) $this->home_total_cents : null;
    }

    /**
     * What the payments on a paid foreign-currency invoice brought in, in home
     * currency: each posted receipt's application at that receipt's own rate
     * (the rate the bank gave), summed. Set beside {@see paidHomeTotalCents()},
     * the difference is the realized exchange gain or loss ReceiptPoster booked.
     * Null wherever paidHomeTotalCents() is, and when a credit memo or
     * write-off settled part of the invoice (the receipts then cover only part
     * of the recorded total, so the two would not compare).
     */
    public function paidReceivedHomeCents(): ?int
    {
        if ($this->paidHomeTotalCents() === null || (int) $this->reconciled_cents !== 0) {
            return null;
        }

        $applications = $this->receiptApplications()
            ->whereHas('receipt', fn (Builder $receipt) => $receipt->where('status', ReceiptStatus::Posted->value))
            ->with('receipt')
            ->get();

        if ($applications->isEmpty() || $applications->contains(fn (ReceiptApplication $a) => $a->receipt?->fx_rate === null)) {
            return null;
        }

        return (int) $applications->sum(
            fn (ReceiptApplication $a): int => Currency::toHomeCents((int) $a->amount_cents, (string) $a->receipt->fx_rate),
        );
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    /**
     * Whether the customer may see it: it was posted at some point. Not a
     * draft, whose figures the organization is still working on.
     */
    public function isIssued(): bool
    {
        return $this->status !== InvoiceStatus::Draft;
    }

    /**
     * Each line's share of the discount on the whole invoice, in line order: what it
     * takes off the line's amount as shown (before tax, or including it where prices
     * include tax). Zeros when there is no discount.
     *
     * @return list<int>
     */
    public function documentDiscountShares(): array
    {
        $this->loadMissing('lines');
        $inclusive = (bool) $this->prices_include_tax;

        // What was taken off the prices: where they include tax, their sum less the total
        // (the discount stored is the part of that which isn't tax, and can be zero or less).
        $off = $inclusive
            ? (int) $this->lines->sum('line_total_cents') - (int) $this->total_cents
            : (int) $this->document_discount_cents;

        return DocumentDiscount::share(
            $off,
            $this->lines->map(fn (InvoiceLine $line): int => (int) ($inclusive ? $line->line_total_cents : $line->line_subtotal_cents))->values()->all(),
        );
    }

    /**
     * What each line's tax was charged on, in line order: its amount before tax, less
     * its share of the discount on the whole invoice. On an older invoice, taxed
     * before its discount, that is the amount before the discount.
     *
     * @return list<int>
     */
    public function taxedAmounts(): array
    {
        $this->loadMissing('lines');
        $shares = $this->document_discount_reduces_tax ? $this->documentDiscountShares() : [];
        $inclusive = (bool) $this->prices_include_tax;

        return $this->lines->values()->map(fn (InvoiceLine $line, int $i): int => match (true) {
            ($shares[$i] ?? 0) === 0 => (int) $line->line_subtotal_cents,
            $inclusive => (int) $line->line_total_cents - $shares[$i] - (int) $line->line_tax_cents - (int) $line->secondary_tax_cents,
            default => (int) $line->line_subtotal_cents - $shares[$i],
        })->all();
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
            // A document-level discount reduces what the customer owes; it posts
            // separately to a contra-revenue account, so gross income is unchanged.
            // The lines' tax already takes it into account (see DocumentDiscount).
            'total_cents' => $subtotal + $tax - (int) $this->document_discount_cents,
        ])->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'invoice_date' => 'date:Y-m-d',
            'due_date' => 'date:Y-m-d',
            'ship_date' => 'date:Y-m-d',
            'status' => InvoiceStatus::class,
            'reminders_enabled' => 'boolean',
            'subtotal_cents' => 'integer',
            'tax_cents' => 'integer',
            'total_cents' => 'integer',
            'document_discount_cents' => 'integer',
            'document_discount_pct' => 'decimal:4',
            'document_discount_reduces_tax' => 'boolean',
            'prices_include_tax' => 'boolean',
            'home_total_cents' => 'integer',
            'amount_paid_cents' => 'integer',
            'reconciled_cents' => 'integer',
            'is_opening_balance' => 'boolean',
            'posted_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }
}
