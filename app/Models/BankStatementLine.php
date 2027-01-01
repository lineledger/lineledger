<?php

namespace App\Models;

use App\Actions\Banking\ResolvePossibleMatch;
use App\Actions\Banking\SaveStatementLineDraft;
use App\Concerns\BelongsToCompany;
use App\Enums\StatementLineMatchStatus;
use App\Enums\StatementSuggestionSource;
use App\Exceptions\Posting\PostingValidationException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One normalized transaction parsed from a statement file. {@see $amount_cents}
 * is a signed book-delta (positive = debit to the account = money into an asset
 * bank; negative = credit), matching the ledger's debit_cents - credit_cents.
 *
 * @property StatementLineMatchStatus $match_status
 * @property StatementSuggestionSource|null $suggestion_source
 * @property int|null $suggested_account_id
 * @property int|null $suggested_contact_id
 * @property int|null $suggested_class_id
 * @property string|null $memo
 * @property Carbon|null $drafted_at
 * @property int|null $suggested_bill_id
 * @property array<int, array{bill_id: int, amount_cents: int}>|null $suggested_bill_allocations
 * @property array<int, array{invoice_id: int, amount_cents: int}>|null $suggested_invoice_allocations
 * @property array<int, int>|null $rejected_journal_entry_ids
 * @property int|null $suggested_tax_code_id
 * @property int|null $suggested_secondary_tax_code_id
 */
#[Fillable([
    'company_id',
    'bank_statement_import_id',
    'account_id',
    'txn_date',
    'amount_cents',
    'description',
    'memo',
    'check_number',
    'reference',
    'external_id',
    'fingerprint',
    'balance_cents',
    'raw',
    'match_status',
    'match_confidence',
    'match_reason',
    'matched_journal_line_id',
    'rejected_journal_entry_ids',
    'created_journal_entry_id',
    'suggested_account_id',
    'suggested_contact_id',
    'suggested_class_id',
    'suggested_bill_id',
    'suggested_bill_allocations',
    'suggested_invoice_allocations',
    'suggested_tax_code_id',
    'suggested_secondary_tax_code_id',
    'suggestion_source',
    'drafted_at',
])]
class BankStatementLine extends Model
{
    use BelongsToCompany, HasFactory;

    /** What a line holds when no entry in the books is it. */
    public const array UNMATCHED = [
        'match_status' => StatementLineMatchStatus::Unmatched->value,
        'matched_journal_line_id' => null,
        'match_confidence' => null,
        'match_reason' => null,
    ];

    /**
     * @return BelongsTo<BankStatementImport, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(BankStatementImport::class, 'bank_statement_import_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<JournalLine, $this>
     */
    public function matchedJournalLine(): BelongsTo
    {
        return $this->belongsTo(JournalLine::class, 'matched_journal_line_id');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function createdJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'created_journal_entry_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function suggestedAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'suggested_account_id');
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function suggestedContact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'suggested_contact_id');
    }

    /**
     * @return BelongsTo<Bill, $this>
     */
    public function suggestedBill(): BelongsTo
    {
        return $this->belongsTo(Bill::class, 'suggested_bill_id');
    }

    /**
     * @return BelongsTo<TaxCode, $this>
     */
    public function suggestedTaxCode(): BelongsTo
    {
        return $this->belongsTo(TaxCode::class, 'suggested_tax_code_id')->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<TaxCode, $this>
     */
    public function suggestedSecondaryTaxCode(): BelongsTo
    {
        return $this->belongsTo(TaxCode::class, 'suggested_secondary_tax_code_id')->withoutGlobalScopes();
    }

    /**
     * The multi-bill split offered for (or chosen on) this outflow, normalised
     * to ints; empty when none. Mirrors BankReconciliation::markedLineIds().
     *
     * @return list<array{bill_id: int, amount_cents: int}>
     */
    public function suggestedBillAllocations(): array
    {
        $out = [];

        foreach ($this->suggested_bill_allocations ?? [] as $row) {
            $out[] = ['bill_id' => (int) $row['bill_id'], 'amount_cents' => (int) $row['amount_cents']];
        }

        return $out;
    }

    /**
     * The open invoices offered for (or chosen on) this inflow, normalised to
     * ints; empty when none.
     *
     * @return list<array{invoice_id: int, amount_cents: int}>
     */
    public function suggestedInvoiceAllocations(): array
    {
        $out = [];

        foreach ($this->suggested_invoice_allocations ?? [] as $row) {
            $out[] = ['invoice_id' => (int) $row['invoice_id'], 'amount_cents' => (int) $row['amount_cents']];
        }

        return $out;
    }

    /**
     * Entries someone said this line is not ({@see ResolvePossibleMatch::reject()}).
     *
     * @return list<int>
     */
    public function rejectedJournalEntryIds(): array
    {
        return array_values(array_map('intval', $this->rejected_journal_entry_ids ?? []));
    }

    /**
     * @return array{0: int|null, 1: int|null} primary, secondary
     */
    public function suggestedTaxCodeIds(): array
    {
        return [
            $this->suggested_tax_code_id !== null ? (int) $this->suggested_tax_code_id : null,
            $this->suggested_secondary_tax_code_id !== null ? (int) $this->suggested_secondary_tax_code_id : null,
        ];
    }

    /** Whether the file gave the bank's own id for it (an OFX FITID). */
    public function hasBankId(): bool
    {
        return $this->external_id !== null && $this->external_id !== '';
    }

    public function isInflow(): bool
    {
        return $this->amount_cents > 0;
    }

    public function isOutflow(): bool
    {
        return $this->amount_cents < 0;
    }

    /**
     * What to write on the entry: the description someone gave the line, or
     * else the bank's own. The bank's is kept apart, because bank rules,
     * repeats and history all go by it. Null when there is neither.
     */
    public function bookDescription(): ?string
    {
        $text = trim((string) $this->memo);
        $text = $text !== '' ? $text : trim((string) $this->description);

        return $text !== '' ? $text : null;
    }

    /** Whether it says what to record: a category, or the bills or invoices it pays. */
    public function saysWhatToRecord(): bool
    {
        return $this->suggested_account_id !== null
            || $this->suggested_bill_id !== null
            || $this->suggestedBillAllocations() !== []
            || $this->suggestedInvoiceAllocations() !== [];
    }

    /**
     * Saved by a person to finish later ({@see SaveStatementLineDraft}). Not in
     * the ledger, and not a suggestion: only that person's confirming it, or
     * accepting it in For Review, posts it.
     */
    public function isDraft(): bool
    {
        return $this->drafted_at !== null && $this->match_status === StatementLineMatchStatus::Unmatched;
    }

    /**
     * @param  Builder<BankStatementLine>  $query
     */
    public function scopeDrafts(Builder $query): void
    {
        $query->whereNotNull('drafted_at')->where('match_status', StatementLineMatchStatus::Unmatched->value);
    }

    /**
     * A pre-filled category / bill / invoice the user has not yet confirmed. Suggestions
     * are suggest-only: the line stays Unmatched until the user confirms it
     * (match_status = Created), and the committer never posts it before then.
     */
    public function hasUnconfirmedSuggestion(): bool
    {
        return $this->match_status === StatementLineMatchStatus::Unmatched
            && ! $this->isDraft()
            && $this->saysWhatToRecord();
    }

    /**
     * @param  Builder<BankStatementLine>  $query
     */
    public function scopeUnconfirmedSuggestions(Builder $query): void
    {
        $query->where('match_status', StatementLineMatchStatus::Unmatched->value)
            ->whereNull('drafted_at')
            ->where(fn (Builder $q) => $q->whereNotNull('suggested_account_id')
                ->orWhereNotNull('suggested_bill_id')
                ->orWhereNotNull('suggested_bill_allocations')
                ->orWhereNotNull('suggested_invoice_allocations'));
    }

    /**
     * A probable match to an entry already in the books that nobody has
     * confirmed. Recording the line as something new would post the money
     * twice, so it is confirmed or rejected first
     * ({@see ResolvePossibleMatch}).
     */
    public function isPossibleMatch(): bool
    {
        return $this->match_status === StatementLineMatchStatus::Suggested
            && $this->matched_journal_line_id !== null;
    }

    /**
     * @throws PostingValidationException while the line is a possible match
     */
    public function ensureNotPossibleMatch(): void
    {
        if ($this->isPossibleMatch()) {
            throw new PostingValidationException(__('This transaction may already be in your books. Confirm the match or choose Not a match first.'));
        }
    }

    /**
     * Leave out possible matches: lines that can be recorded as something new.
     *
     * @param  Builder<BankStatementLine>  $query
     */
    public function scopeWithoutPossibleMatches(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q
            ->where('match_status', '!=', StatementLineMatchStatus::Suggested->value)
            ->orWhereNull('matched_journal_line_id'));
    }

    /**
     * The standing "For review" queue across every import: lines still awaiting a
     * categorization decision — unmatched or rule-suggested, and not yet posted.
     *
     * @param  Builder<BankStatementLine>  $query
     */
    public function scopeForReview(Builder $query): void
    {
        $query->whereIn('match_status', [
            StatementLineMatchStatus::Unmatched->value,
            StatementLineMatchStatus::Suggested->value,
        ])->whereNull('created_journal_entry_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'txn_date' => 'date:Y-m-d',
            'amount_cents' => 'integer',
            'balance_cents' => 'integer',
            'raw' => 'array',
            'match_status' => StatementLineMatchStatus::class,
            'match_confidence' => 'integer',
            'suggestion_source' => StatementSuggestionSource::class,
            'drafted_at' => 'datetime',
            'suggested_bill_allocations' => 'array',
            'suggested_invoice_allocations' => 'array',
            'rejected_journal_entry_ids' => 'array',
        ];
    }
}
