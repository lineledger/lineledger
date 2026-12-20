<?php

namespace App\Services\Tax;

use App\Enums\TaxReturnStatus;
use App\Exceptions\Posting\TaxPeriodFiledException;
use App\Models\Bill;
use App\Models\Cheque;
use App\Models\CreditMemo;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\OpeningBalanceState;
use App\Models\SalesReceipt;
use App\Models\TaxReturn;
use App\Models\TaxReturnPayment;
use App\Models\VendorCredit;
use App\Services\Posting\JournalPoster;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Keeps a filed tax return matching the books: nothing that changes what it
 * counted may be posted, edited, voided or deleted inside its period.
 *
 * Two checks. {@see ensureNotFiled()} takes a document's tax codes, which the
 * document posters ask before they post. {@see ensureEntryNotFiled()} reads a
 * journal entry itself, and the ledger asks it of every entry
 * ({@see JournalPoster}), so an entry typed in the journal, sent through the
 * API or imported is held to the same rule.
 */
class TaxPeriodLockGuard
{
    /**
     * Entries that belong to the returns themselves or to the opening balances.
     * They move the payable account but a return never counts them, and a
     * payment, or the void of a filing, has to be able to land in a filed period.
     */
    private const OWN_ENTRIES = [TaxReturn::class, TaxReturnPayment::class, OpeningBalanceState::class];

    /** The documents that work tax out from the codes on their lines. */
    private const TAXED_DOCUMENTS = [Invoice::class, SalesReceipt::class, CreditMemo::class, Bill::class, VendorCredit::class, Cheque::class, Expense::class];

    public function __construct(private readonly SalesTaxLineClassifier $classifier) {}

    /**
     * Every tax code on a document's lines. A line can take two (GST and QST,
     * say), each filed with its own agency, so either one can be in a filed period.
     *
     * @param  Collection<int, covariant Model>  $lines
     * @return Collection<int, int|null>
     */
    public static function codesOn(Collection $lines): Collection
    {
        return $lines->pluck('tax_code_id')->toBase()->merge($lines->pluck('secondary_tax_code_id'));
    }

    /**
     * @param  iterable<int|null>  $taxCodeIds  Tax-code IDs touched by the transaction (nulls are ignored).
     *
     * @throws TaxPeriodFiledException
     */
    public function ensureNotFiled(int $companyId, iterable $taxCodeIds, CarbonInterface $entryDate): void
    {
        $ids = collect($taxCodeIds)
            ->filter(fn ($id) => $id !== null)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        $row = DB::table('tax_returns')
            ->join('tax_codes', 'tax_codes.agency_id', '=', 'tax_returns.tax_agency_id')
            ->join('tax_agencies', 'tax_agencies.id', '=', 'tax_returns.tax_agency_id')
            ->where('tax_returns.company_id', $companyId)
            ->where('tax_returns.status', TaxReturnStatus::Filed->value)
            ->whereNull('tax_returns.deleted_at')
            ->whereIn('tax_codes.id', $ids)
            ->whereDate('tax_returns.period_start', '<=', $entryDate)
            ->whereDate('tax_returns.period_end', '>=', $entryDate)
            ->select([
                'tax_agencies.name as agency_name',
                'tax_returns.period_start',
                'tax_returns.period_end',
            ])
            ->first();

        if ($row === null) {
            return;
        }

        throw TaxPeriodFiledException::for(
            (string) $row->agency_name,
            CarbonImmutable::parse($entryDate),
            CarbonImmutable::parse($row->period_start),
            CarbonImmutable::parse($row->period_end),
        );
    }

    /**
     * Refuse a journal entry that touches, on $date, what a filed return
     * counted: a line with one of that agency's tax codes (on the entry, or
     * on the document behind it), or a line on that agency's payable account.
     *
     * An entry with a document behind it is refused for the lines on the
     * payable account the return would count, so a cheque or bank deposit that
     * only pays the agency still goes through. An entry typed in the journal
     * or imported is refused for any line on the account: nothing else says
     * what the line is, and a payment can be recorded on the return itself.
     *
     * Reads the saved lines, so ask before a rewrite for what the entry was and
     * after it for what it has become.
     *
     * @throws TaxPeriodFiledException
     */
    public function ensureEntryNotFiled(JournalEntry $entry, CarbonInterface $date): void
    {
        // A reversal is whatever it reverses.
        $origin = $entry->reverses_entry_id === null
            ? $entry
            : JournalEntry::query()->withoutGlobalScopes()->find($entry->reverses_entry_id) ?? $entry;

        if (in_array($origin->source_type, self::OWN_ENTRIES, true)) {
            return;
        }

        $filed = $this->filedOn((int) $entry->company_id, $date);

        if ($filed->isEmpty()) {
            return;
        }

        $lines = JournalLine::query()->where('journal_entry_id', $entry->id)->get();

        $this->ensureNotFiled((int) $entry->company_id, $lines->pluck('tax_code_id')->toBase()->merge($this->documentCodes($origin)), $date);

        foreach ($filed as $return) {
            $onAccount = $lines->where('account_id', (int) $return->payable_account_id);

            if (! $this->hasCounted($return, $origin) && ($onAccount->isEmpty() || ! $this->counts($onAccount, $origin, $return, $filed))) {
                continue;
            }

            throw TaxPeriodFiledException::forPayableAccount(
                (string) $return->agency_name,
                CarbonImmutable::parse($date),
                CarbonImmutable::parse($return->period_start),
                CarbonImmutable::parse($return->period_end),
            );
        }
    }

    /**
     * Whether the entry is one the filed return lists, whatever its lines would
     * be read as today.
     */
    private function hasCounted(stdClass $return, JournalEntry $origin): bool
    {
        return DB::table('tax_return_lines')->where('tax_return_id', $return->id)->where('journal_entry_id', $origin->id)->exists();
    }

    /**
     * Whether the filed return would count any of these lines on its payable
     * account.
     *
     * @param  EloquentCollection<int, JournalLine>  $lines
     * @param  Collection<int, stdClass>  $filed
     */
    private function counts(EloquentCollection $lines, JournalEntry $origin, stdClass $return, Collection $filed): bool
    {
        if ($origin->source_type === null || $origin->source_type === 'qbd_import') {
            return true;
        }

        // Two agencies can share one payable account. A document's tax codes
        // have already said which agency its tax is for; the account can't.
        if (in_array($origin->source_type, self::TAXED_DOCUMENTS, true) && $this->sharedWithUnfiledAgency($return, $filed)) {
            return false;
        }

        foreach ($this->classifier->classify($lines, (int) $return->payable_account_id) as [$bucket]) {
            if ($bucket->isOnReturn()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The filed returns covering the date, one row each with the agency's name
     * and payable account.
     *
     * @return Collection<int, stdClass>
     */
    private function filedOn(int $companyId, CarbonInterface $date): Collection
    {
        return DB::table('tax_returns')
            ->join('tax_agencies', 'tax_agencies.id', '=', 'tax_returns.tax_agency_id')
            ->where('tax_returns.company_id', $companyId)
            ->where('tax_returns.status', TaxReturnStatus::Filed->value)
            ->whereNull('tax_returns.deleted_at')
            ->whereDate('tax_returns.period_start', '<=', $date)
            ->whereDate('tax_returns.period_end', '>=', $date)
            ->get([
                'tax_returns.id',
                'tax_returns.tax_agency_id',
                'tax_agencies.name as agency_name',
                'tax_agencies.payable_account_id',
                'tax_returns.period_start',
                'tax_returns.period_end',
            ]);
    }

    /**
     * @param  Collection<int, stdClass>  $filed
     */
    private function sharedWithUnfiledAgency(stdClass $return, Collection $filed): bool
    {
        return DB::table('tax_agencies')
            ->where('payable_account_id', $return->payable_account_id)
            ->whereNotIn('id', $filed->pluck('tax_agency_id')->all())
            ->exists();
    }

    /**
     * The tax codes on the lines of the document behind an entry, as saved now.
     *
     * @return Collection<int, int|null>
     */
    private function documentCodes(JournalEntry $origin): Collection
    {
        if ($origin->source_id === null || ! in_array($origin->source_type, self::TAXED_DOCUMENTS, true)) {
            return collect();
        }

        /** @var Invoice|SalesReceipt|CreditMemo|Bill|VendorCredit|Cheque|Expense|null $document */
        $document = $origin->source_type::query()->withoutGlobalScopes()->find($origin->source_id);

        return $document === null ? collect() : self::codesOn($document->lines()->get());
    }
}
