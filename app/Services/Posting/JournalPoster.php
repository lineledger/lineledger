<?php

namespace App\Services\Posting;

use App\Contracts\CompanyAccess;
use App\Enums\AuditAction;
use App\Exceptions\Access\CompanyReadOnlyException;
use App\Exceptions\Posting\AlreadyPostedException;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\TaxPeriodFiledException;
use App\Exceptions\Posting\UnbalancedJournalException;
use App\Models\Account;
use App\Models\Company;
use App\Models\CurrencyRevaluation;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\OpeningBalanceState;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Audit\AuditMute;
use App\Services\Banking\StatementLineLinks;
use App\Services\Reconciliation\BankReconciliationLockGuard;
use App\Services\Tax\TaxPeriodLockGuard;
use App\Support\Database\OrganizationTurn;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The single chokepoint for committing journal entries to the ledger.
 * Posting is atomic, balanced, respects the company lock date and the periods
 * of filed tax returns, and keeps every line on the entry's own organization's
 * accounts.
 * After post, the entry is immutable; corrections happen via void().
 *
 * A read-only organization ({@see CompanyAccess}) can't post, void or repost:
 * its members' permissions already refuse every write, so this is the
 * backstop. The one exception is {@see self::allowingReadOnly()}, which the
 * Stripe webhook uses to record a card payment that has already settled.
 */
class JournalPoster
{
    /** The most characters journal_entries.entry_no holds. */
    private const int ENTRY_NO_LENGTH = 40;

    /** Depth of allowingReadOnly() calls in progress. */
    private static int $readOnlyAllowed = 0;

    public function __construct(
        protected AccountingAuditRecorder $auditRecorder,
        protected BankReconciliationLockGuard $reconciliationLockGuard,
        protected TaxPeriodLockGuard $taxLockGuard,
        protected ContactBalances $contactBalances,
        protected StatementLineLinks $statementLinks,
    ) {}

    /**
     * Run $callback with the read-only refusal lifted, for money that has
     * already moved: a customer's card payment Stripe settled, recorded by
     * the webhook. Nothing else should need it.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function allowingReadOnly(callable $callback): mixed
    {
        self::$readOnlyAllowed++;

        try {
            return $callback();
        } finally {
            self::$readOnlyAllowed--;
        }
    }

    /**
     * Refuse to change the books of a read-only organization.
     *
     * @throws CompanyReadOnlyException
     */
    public function ensureCompanyWritable(JournalEntry $entry): void
    {
        if (self::$readOnlyAllowed > 0) {
            return;
        }

        $company = $entry->relationLoaded('company') ? $entry->company : Company::query()->find($entry->company_id);

        if ($company instanceof Company && app(CompanyAccess::class)->isReadOnly($company)) {
            throw new CompanyReadOnlyException;
        }
    }

    /**
     * Post an entry to the ledger.
     *
     * Pass $recompute = false during bulk imports to skip the per-entry balance
     * recomputation (the dominant cost when posting thousands of entries); call
     * recomputeAccounts() once with all affected account ids when the batch is done,
     * and ContactBalances::refresh() for the customers and vendors.
     */
    public function post(JournalEntry $entry, bool $recompute = true): JournalEntry
    {
        return DB::transaction(function () use ($entry, $recompute) {
            $entry->loadMissing('lines', 'company');

            $this->ensureCompanyWritable($entry);

            if ($entry->isPosted()) {
                throw AlreadyPostedException::for((int) $entry->id);
            }

            if (! $entry->isBalanced()) {
                throw UnbalancedJournalException::from($entry->totalDebitsCents(), $entry->totalCreditsCents());
            }

            $entryDate = CarbonImmutable::parse($entry->entry_date);

            if ($entry->company->isLockedFor($entryDate)) {
                throw PeriodLockedException::for($entryDate, CarbonImmutable::parse($entry->company->lock_date));
            }

            // A void's reversing entry comes through here too, on the void's date.
            $this->taxLockGuard->ensureEntryNotFiled($entry, $entryDate);

            $this->ensureLineAccountsInCompany($entry);
            $this->ensureDocumentUnposted($entry);

            // An accrual-style reversal (Reverse) waits as a draft, and the entry it
            // takes back may have been voided or reversed another way since.
            $original = $entry->reverses_entry_id !== null ? $this->ensureReversible((int) $entry->reverses_entry_id, (int) $entry->company_id) : null;

            // No reconciliation check here: a new entry has no lines a completed
            // reconciliation has claimed, so a back-dated posting changes no
            // reconciliation — it shows up as uncleared on the account's next one.

            AuditMute::silence(fn () => $entry->forceFill([
                'is_posted' => true,
                'posted_at' => now(),
                'posted_by_user_id' => Auth::id(),
            ])->save());

            // Stamp the original so its "Reversed by" link resolves. A link that is
            // already there names a reversal that has been voided itself.
            if ($original !== null) {
                AuditMute::silence(fn () => $original->forceFill(['reversed_by_entry_id' => $entry->id])->save());
            }

            if ($recompute) {
                $this->recomputeAffectedAccounts($entry);
                $this->contactBalances->posted($entry);
            }

            $entry = $entry->fresh(['lines.account']);

            $this->auditRecorder->record(
                (int) $entry->company_id,
                AuditAction::JournalEntryPosted,
                $entry,
                AccountingAuditRecorder::snapshotJournalEntry($entry),
                $entry,
            );

            return $entry;
        });
    }

    /**
     * Void a posted entry by writing a reversing entry dated today (or
     * the given date) that flips every line's debit/credit — and its foreign-
     * currency memo, so a voided foreign document leaves no foreign units
     * behind for the period-end revaluation or the AR/AP reconcilers to find.
     *
     * $extraLines are balanced lines the void itself causes, added after the
     * mirrored ones: the cost of stock sold from a bill that is taken back.
     *
     * @param  list<array<string, mixed>>  $extraLines
     */
    public function void(JournalEntry $entry, ?CarbonImmutable $voidDate = null, ?string $memo = null, array $extraLines = []): JournalEntry
    {
        return DB::transaction(function () use ($entry, $voidDate, $memo, $extraLines) {
            // Two people can void the same document at once, each from a page
            // that still shows it as posted. The entry's row is locked and read
            // as it is now, so the second waits for the first and is refused
            // instead of reversing the entry again. Every document's void comes
            // through here, so this covers them all.
            $current = JournalEntry::query()->withoutGlobalScopes()
                ->whereKey($entry->getKey())
                ->lockForUpdate()
                ->first();

            $entry->loadMissing('lines', 'company');

            $this->ensureCompanyWritable($entry);

            if ($current === null) {
                throw new PostingValidationException(__('This has already been deleted.'));
            }

            if (! $entry->isPosted()) {
                throw new \RuntimeException(__('Cannot void a draft entry. Delete it instead.'));
            }

            if ($entry->isVoided() || $current->isVoided()) {
                throw PostingValidationException::alreadyVoided(__('This has already been voided.'));
            }

            if (($reversal = $this->standingReversalOf($current)) !== null) {
                throw new PostingValidationException(__('Entry :reversal already reverses entry :no. Void entry :reversal first.', [
                    'reversal' => $reversal->entry_no,
                    'no' => $current->entry_no,
                ]));
            }

            $voidDate ??= $entry->company->currentDateTime();

            if ($entry->company->isLockedFor($voidDate)) {
                throw PeriodLockedException::for($voidDate, CarbonImmutable::parse($entry->company->lock_date));
            }

            // Reversing a line a completed reconciliation has ticked would alter
            // its reconciled balance. An entry whose bank line was never cleared
            // (e.g. a stale outstanding cheque) may be voided freely: the original
            // and its reversal net out on the next reconciliation.
            $this->reconciliationLockGuard->ensureLinesNotReconciled((int) $entry->company_id, $entry->lines);

            $reversal = AuditMute::silence(fn () => JournalEntry::query()->create([
                'company_id' => $entry->company_id,
                'entry_no' => $this->nextEntryNo($entry),
                'entry_date' => $voidDate->toDateString(),
                'memo' => $memo ?? "Reversal of {$entry->entry_no}",
                'reverses_entry_id' => $entry->id,
            ]));

            AuditMute::silence(function () use ($entry, $reversal, $extraLines): void {
                foreach ($entry->lines as $i => $line) {
                    $reversal->lines()->create($line->reversingAttributes($i));
                }

                foreach ($extraLines as $i => $line) {
                    $reversal->lines()->create(['line_order' => $entry->lines->count() + $i] + $line);
                }
            });

            $reversal->refresh();

            $this->post($reversal);

            AuditMute::silence(fn () => $entry->forceFill([
                'voided_at' => now(),
                'voided_by_user_id' => Auth::id(),
                'reversed_by_entry_id' => $reversal->id,
            ])->save());

            $original = $entry->fresh(['lines.account']);

            $this->auditRecorder->record(
                (int) $original->company_id,
                AuditAction::JournalEntryVoided,
                $original,
                [
                    'original' => AccountingAuditRecorder::snapshotJournalEntry($original),
                    'reversal_entry_id' => (int) $reversal->id,
                    'reversal_entry_no' => $reversal->entry_no,
                ],
                $original,
            );

            return $reversal->fresh(['lines.account']);
        });
    }

    /**
     * Lock an entry that is about to be reversed, and refuse if a reversal would
     * take it out of the books a second time: it has been voided, or another
     * reversal of it is posted. Reverse asks before it writes its draft, and
     * post() again before that draft reaches the ledger. Null when the entry is
     * gone, with nothing left to reverse twice.
     *
     * @throws PostingValidationException
     */
    public function ensureReversible(int $originalId, int $companyId): ?JournalEntry
    {
        $original = JournalEntry::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereKey($originalId)
            ->lockForUpdate()
            ->first();

        if ($original === null) {
            return null;
        }

        if ($original->isVoided()) {
            throw new PostingValidationException(__('Entry :no has been voided, so there is nothing left to reverse.', ['no' => $original->entry_no]));
        }

        if (($reversal = $this->standingReversalOf($original)) !== null) {
            throw new PostingValidationException(__('Entry :no has already been reversed by entry :reversal.', [
                'no' => $original->entry_no,
                'reversal' => $reversal->entry_no,
            ]));
        }

        return $original;
    }

    /**
     * The posted, unvoided reversal of an entry whose row this transaction has
     * locked. The one its link names is read as it is now (it may have been
     * posted while this waited for the row), then any other one.
     */
    private function standingReversalOf(JournalEntry $locked): ?JournalEntry
    {
        $named = $locked->reversed_by_entry_id === null ? null : JournalEntry::query()->withoutGlobalScopes()
            ->whereKey($locked->reversed_by_entry_id)
            ->lockForUpdate()
            ->first();

        return $named !== null && ! $named->isVoided() ? $named : $locked->standingReversal();
    }

    /**
     * Refuse to post a document that is already in the ledger, or gone. Each
     * poster has asked the document it was given, but that was read before this
     * transaction began, and somebody else may have posted or deleted the same
     * one while it waited for its turn ({@see OrganizationTurn}). Every
     * document's post comes through here, so this covers them all.
     *
     * A document names its entry in `journal_entry_id`. What posts several
     * entries doesn't have that (a grant, a reconciliation, a tax return), or
     * looks for itself (opening balances, a currency revaluation).
     *
     * @throws AlreadyPostedException
     * @throws PostingValidationException
     */
    private function ensureDocumentUnposted(JournalEntry $entry): void
    {
        $type = (string) $entry->source_type;

        if ($entry->source_id === null || ! is_subclass_of($type, Model::class)
            || in_array($type, [OpeningBalanceState::class, CurrencyRevaluation::class], true)) {
            return;
        }

        $document = $type::query()->withoutGlobalScopes()->whereKey($entry->source_id)->lockForUpdate()->first();

        if ($document === null || $document->getAttribute('deleted_at') !== null) {
            throw new PostingValidationException(__('This has already been deleted.'));
        }

        $postedAs = $document->getAttribute('journal_entry_id');

        if ($postedAs !== null && (int) $postedAs !== (int) $entry->id) {
            throw AlreadyPostedException::for((int) $postedAs);
        }
    }

    protected function recomputeAffectedAccounts(JournalEntry $entry): void
    {
        $this->recomputeAccounts($entry->lines->pluck('account_id')->all());
    }

    /**
     * Guard an in-place overwrite of a posted manual entry's lines (the journal
     * form's "Save changes" and the API's PUT). The rewrite deletes every line,
     * so it is refused when the entry sits in, or would move into, a locked
     * period, when a filed tax return counted what is on it now, or when a
     * completed reconciliation has ticked one of its lines. What the edit puts
     * on it is checked once the lines are rebuilt
     * ({@see ensureLineAccountsInCompany()}).
     */
    public function ensurePostedEntryEditable(JournalEntry $entry, CarbonImmutable $newDate): void
    {
        $entry->loadMissing('lines', 'company');

        $this->ensureCompanyWritable($entry);

        foreach ([CarbonImmutable::parse($entry->entry_date), $newDate] as $date) {
            if ($entry->company->isLockedFor($date)) {
                throw PeriodLockedException::for($date, CarbonImmutable::parse($entry->company->lock_date));
            }
        }

        $this->ensureTaxNotFiled($entry);

        $this->reconciliationLockGuard->ensureLinesNotReconciled((int) $entry->company_id, $entry->lines);
    }

    /**
     * Refuse to rewrite a posted entry that a filed tax return counted. Call it
     * with the entry as it still stands, before its date or lines change: the
     * document has been saved by then, so only the entry, and the codes its
     * Save action noted, still show a tax the edit took off.
     *
     * @param  list<int>  $replacedTaxCodeIds  the tax codes the document had before the edit
     *
     * @throws TaxPeriodFiledException
     */
    public function ensureTaxNotFiled(JournalEntry $entry, array $replacedTaxCodeIds = []): void
    {
        $date = CarbonImmutable::parse($entry->entry_date);

        $this->taxLockGuard->ensureNotFiled((int) $entry->company_id, $replacedTaxCodeIds, $date);
        $this->taxLockGuard->ensureEntryNotFiled($entry, $date);
    }

    /**
     * Take an entry's lines off so they can be written again in place. Whatever
     * rewrites a posted entry's lines does it through here: the customers and
     * vendors the old lines named may not be on the new ones, and their balances
     * change just the same; and bank statement lines are matched to a line, not
     * to its entry, and would lose it. ensureLineAccountsInCompany() then sees to
     * the contacts the new lines name, and gives statement lines their new one.
     */
    public function clearLines(JournalEntry $entry): void
    {
        $before = $entry->isPosted() ? $this->contactBalances->on($entry) : [];

        if ($entry->isPosted()) {
            $this->statementLinks->hold($entry);
        }

        $entry->lines()->delete();

        if ($entry->isPosted()) {
            $this->contactBalances->rewriting($entry, $before);
        }
    }

    /**
     * Refuse an entry with a line on another organization's account, or naming
     * its contact, class, location or fund. A journal line carries no company_id — it belongs to an organization only through
     * its entry — so nothing else stops a line from moving another
     * organization's balances and reports. post() runs this for every entry;
     * whatever rewrites a posted entry's lines in place (a document's repost(),
     * the opening-balance entry, an edit to a manual entry) calls it once the
     * lines are rebuilt, inside its transaction.
     *
     * It reads the saved lines rather than the loaded relation, so a line added
     * after the entry was loaded is checked too. Every in-place rewrite calls
     * it, so it is also where a repost in a read-only organization is refused,
     * and one that leaves a posted entry touching a filed tax return. The
     * balances of the customers and vendors a posted entry's new lines name are
     * brought up to date here too, and the bank statement lines that
     * clearLines() took off the entry are put back on it.
     *
     * @throws PostingValidationException
     * @throws CompanyReadOnlyException
     * @throws TaxPeriodFiledException
     */
    public function ensureLineAccountsInCompany(JournalEntry $entry): void
    {
        $this->ensureCompanyWritable($entry);

        if ($entry->isPosted()) {
            $this->ensureTaxNotFiled($entry);
        }

        $foreign = JournalLine::query()
            ->where('journal_entry_id', $entry->id)
            ->whereNotExists(fn (QueryBuilder $accounts) => $accounts->select('accounts.id')
                ->from('accounts')
                ->whereColumn('accounts.id', 'journal_lines.account_id')
                ->where('accounts.company_id', $entry->company_id))
            ->exists();

        if ($foreign) {
            throw new PostingValidationException(__('A line uses an account that belongs to another organization.'));
        }

        // The other records a line can name. One deleted since is left alone
        // (there is no constraint on contact_id); one held by another
        // organization is refused.
        $foreign = JournalLine::query()
            ->where('journal_entry_id', $entry->id)
            ->where(function (Builder $lines) use ($entry): void {
                foreach (['contact_id' => 'contacts', 'class_id' => 'classifications', 'location_id' => 'locations', 'fund_id' => 'funds'] as $column => $table) {
                    $lines->orWhereExists(fn (QueryBuilder $records) => $records->select($table.'.id')
                        ->from($table)
                        ->whereColumn($table.'.id', 'journal_lines.'.$column)
                        ->where($table.'.company_id', '!=', $entry->company_id));
                }
            })
            ->exists();

        if ($foreign) {
            throw new PostingValidationException(__('A line uses a record that belongs to another organization.'));
        }

        // post() comes here with a draft, and does this once it is posted.
        if ($entry->isPosted()) {
            $this->contactBalances->rewritten($entry);
        }

        $this->statementLinks->attach($entry);
    }

    /**
     * Recompute cached balances for the given account ids. Used after a bulk
     * post() loop that skipped per-entry recomputation.
     *
     * @param  list<int>  $accountIds
     */
    public function recomputeAccounts(array $accountIds): void
    {
        foreach (array_unique($accountIds) as $id) {
            Account::withoutGlobalScopes()->find($id)?->recomputeBalance();
        }
    }

    /**
     * The number of the entry a void writes: REV-, the original's number and the
     * time. A long number is cut short to fit (the memo and the link still name
     * the original in full), so two that start alike and are voided in the same
     * second are told apart by a count.
     */
    protected function nextEntryNo(JournalEntry $original): string
    {
        $time = '-'.now()->format('YmdHis');
        $count = 1;

        do {
            $end = $count === 1 ? $time : $time.'-'.$count;
            $number = 'REV-'.mb_substr((string) $original->entry_no, 0, self::ENTRY_NO_LENGTH - strlen('REV-'.$end)).$end;
            $count++;
        } while (JournalEntry::query()->withoutGlobalScopes()
            ->where('company_id', $original->company_id)
            ->where('entry_no', $number)
            ->exists());

        return $number;
    }
}
