<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Enums\DonationReceiptStatus;
use App\Enums\GiftType;
use App\Services\Charity\DonationReceiptSynchronizer;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An official CRA donation receipt. The donor name/address are snapshotted at
 * save time. Cash gifts are record-only (the money is booked by a receipt/deposit
 * referenced via customer_receipt_id); a stand-alone in-kind gift posts its own
 * GL entry at fair market value via journal_entry_id.
 *
 * A receipt spawned from a Donation (donation_id) is always record-only, in kind
 * or not: the donation books the gift, and the receipt follows it — see
 * {@see DonationReceiptSynchronizer}.
 *
 * @property DonationReceiptStatus $status
 * @property GiftType $gift_type
 * @property CarbonInterface $gift_date
 * @property ?CarbonInterface $issued_date
 * @property ?string $charity_registration_number the CRA number it was issued under
 * @property ?string $issued_place the place it was issued at
 * @property ?CarbonInterface $appraisal_date
 */
#[Fillable([
    'company_id', 'contact_id', 'receipt_no', 'status', 'gift_type',
    'gift_date', 'issued_date',
    'donor_name', 'donor_line1', 'donor_line2', 'donor_city', 'donor_region', 'donor_postal_code', 'donor_country',
    'amount_cents', 'advantage_cents', 'eligible_amount_cents',
    'advantage_description', 'in_kind_description', 'appraised_by', 'appraisal_date', 'currency_code',
    'revenue_account_id', 'debit_account_id', 'journal_entry_id', 'customer_receipt_id', 'donation_id', 'reissued_from_id',
    'is_consolidated', 'consolidation_year', 'email_sent_at',
    'void_reason', 'voided_at', 'voided_by_user_id', 'issued_by_user_id', 'notes',
])]
class DonationReceipt extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function revenueAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'revenue_account_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function debitAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'debit_account_id');
    }

    /**
     * @return BelongsTo<DonationReceipt, $this>
     */
    public function reissuedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reissued_from_id');
    }

    /**
     * @return BelongsTo<Donation, $this>
     */
    public function donation(): BelongsTo
    {
        return $this->belongsTo(Donation::class);
    }

    public function isDraft(): bool
    {
        return $this->status === DonationReceiptStatus::Draft;
    }

    public function isIssued(): bool
    {
        return $this->status === DonationReceiptStatus::Issued;
    }

    public function isVoid(): bool
    {
        return $this->status === DonationReceiptStatus::Void;
    }

    public function isInKind(): bool
    {
        return $this->gift_type === GiftType::InKind;
    }

    /**
     * Spawned from a donation (or reissued from a receipt that was). The donation
     * owns the gift — donor, gift type, gift date, amount — and books it to the GL.
     */
    public function isLinkedToDonation(): bool
    {
        return $this->donation_id !== null;
    }

    /**
     * Whether issuing posts the gift (DR the debit account / CR donation revenue
     * at fair market value): only a stand-alone in-kind receipt with a debit
     * account. A receipt linked to a donation never does, whatever its debit
     * account says — the donation already booked the gift (no double count).
     */
    public function postsInKindEntry(): bool
    {
        return $this->isInKind() && $this->debit_account_id !== null && ! $this->isLinkedToDonation();
    }

    /**
     * The CRA registration number the receipt shows: the one it was issued under,
     * or the organization's current one on a receipt issued before that was kept.
     */
    public function charityNumberFor(Company $company): ?string
    {
        return filled($this->charity_registration_number) ? $this->charity_registration_number
            : (filled($company->charity_registration_number) ? $company->charity_registration_number : null);
    }

    /**
     * Why it can't be printed; null when it can. An official receipt without a CRA
     * registration number is not one. A void receipt is only kept for the record,
     * marked as cancelled.
     */
    public function whyNotPrintable(Company $company): ?string
    {
        return $this->isVoid() || $this->charityNumberFor($company) !== null
            ? null
            : __('This receipt can’t be printed: neither the receipt nor your organization has a CRA charity registration number on file. Enter the number in your organization settings first.');
    }

    public function hasAdvantage(): bool
    {
        return $this->advantage_cents > 0;
    }

    /**
     * It names something the donor received but takes nothing off the gift for it.
     * Earlier versions set the advantage to zero when a draft was edited, and left
     * its description: a receipt issued after that may state too much.
     */
    public function describesAdvantageWithoutValue(): bool
    {
        return $this->advantage_cents <= 0 && filled($this->advantage_description);
    }

    /**
     * The receipts, not void, that describesAdvantageWithoutValue().
     *
     * @param  Builder<DonationReceipt>  $query
     */
    public function scopeWithAdvantageToCheck(Builder $query): void
    {
        $query->where('advantage_cents', '<=', 0)
            ->whereNotNull('advantage_description')
            ->where('advantage_description', '!=', '')
            ->where('status', '!=', DonationReceiptStatus::Void->value);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DonationReceiptStatus::class,
            'gift_type' => GiftType::class,
            'gift_date' => 'date:Y-m-d',
            'issued_date' => 'date:Y-m-d',
            'appraisal_date' => 'date:Y-m-d',
            'amount_cents' => 'integer',
            'advantage_cents' => 'integer',
            'eligible_amount_cents' => 'integer',
            'is_consolidated' => 'boolean',
            'consolidation_year' => 'integer',
            'email_sent_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }
}
