<?php

namespace App\Services\Reconciliation;

use App\Actions\Accounting\UpdateJournalEntryHeader;
use App\Enums\BankReconciliationStatus;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\ReconciliationOutOfBalanceException;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\Banking\AccountCurrencyAmounts;
use App\Services\Currency\ExchangeRateService;
use App\Services\Posting\EntryNumberGenerator;
use App\Services\Posting\JournalPoster;
use App\Services\Tax\TaxPeriodLockGuard;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Coordinates the lifecycle of a bank reconciliation session.
 *
 *  - begin():    Create an in-progress rec; post optional service-charge / interest
 *                journal entries on the statement date; auto-mark any lines that
 *                were already cleared via the legacy bank register.
 *  - complete(): Validate the maths balance, persist cleared_at + rec id on every
 *                marked line, and mark the rec completed.
 *  - undo():     Reverse the service-charge / interest entries, un-clear every
 *                linked line, and delete the rec row. Only the latest completed
 *                rec for an account may be undone.
 *
 * A service charge or interest entry that is replaced or taken back is reversed
 * on its own date, so the statement's period is left with what the bank really
 * charged or paid. When that period is closed, the change is refused.
 *
 * A ledger line belongs to one reconciliation: one that another has cleared can
 * be neither ticked nor counted ({@see self::ownLines()}).
 *
 * Every figure is in the account's own currency, the one its statement is in:
 * the beginning, ending, service-charge and interest amounts, and the cleared
 * balance, which sums each ticked line's amount in that currency
 * ({@see AccountCurrencyAmounts}). On a foreign-currency account a service
 * charge or interest is posted at its home value for its date's rate and keeps
 * the foreign amount as its memo, as any foreign bank line does.
 */
class BankReconciliationService
{
    public function __construct(
        protected JournalPoster $journalPoster,
        protected EntryNumberGenerator $entryNumbers,
        protected ExchangeRateService $exchangeRates,
        protected TaxPeriodLockGuard $taxPeriods,
    ) {}

    /**
     * @param  array{cents:int,date:CarbonInterface,account_id:int}|null  $serviceCharge
     * @param  array{cents:int,date:CarbonInterface,account_id:int}|null  $interestEarned
     */
    public function begin(
        Account $account,
        CarbonInterface $statementDate,
        int $endingBalanceCents,
        ?array $serviceCharge = null,
        ?array $interestEarned = null,
    ): BankReconciliation {
        return DB::transaction(function () use ($account, $statementDate, $endingBalanceCents, $serviceCharge, $interestEarned) {
            $existing = BankReconciliation::query()
                ->forAccount($account->id)
                ->inProgress()
                ->first();

            if ($existing) {
                throw new RuntimeException(__('Account :code already has a reconciliation in progress, for the statement dated :date. Finish or cancel it first.', ['code' => $account->code, 'date' => $existing->statementDay()]));
            }

            $beginningBalanceCents = $this->lastEndingBalanceCents($account);

            /** @var BankReconciliation $rec */
            $rec = BankReconciliation::query()->create([
                'company_id' => $account->company_id,
                'account_id' => $account->id,
                'statement_date' => $statementDate->toDateString(),
                'beginning_balance_cents' => $beginningBalanceCents,
                'ending_balance_cents' => $endingBalanceCents,
                'status' => BankReconciliationStatus::InProgress->value,
                'marked_line_ids' => [],
            ]);

            $autoMarkedIds = [];

            if ($serviceCharge && ($serviceCharge['cents'] ?? 0) > 0) {
                [$entry, $bankLineId] = $this->postServiceChargeEntry($rec, $account, $serviceCharge);

                $rec->forceFill([
                    'service_charge_cents' => $serviceCharge['cents'],
                    'service_charge_date' => Carbon::parse($serviceCharge['date'])->toDateString(),
                    'service_charge_account_id' => $serviceCharge['account_id'],
                    'service_charge_entry_id' => $entry->id,
                ])->save();

                $autoMarkedIds[] = $bankLineId;
            }

            if ($interestEarned && ($interestEarned['cents'] ?? 0) > 0) {
                [$entry, $bankLineId] = $this->postInterestEntry($rec, $account, $interestEarned);

                $rec->forceFill([
                    'interest_earned_cents' => $interestEarned['cents'],
                    'interest_earned_date' => Carbon::parse($interestEarned['date'])->toDateString(),
                    'interest_earned_account_id' => $interestEarned['account_id'],
                    'interest_earned_entry_id' => $entry->id,
                ])->save();

                $autoMarkedIds[] = $bankLineId;
            }

            $legacyClearedIds = JournalLine::query()
                ->where('account_id', $account->id)
                ->whereNotNull('cleared_at')
                ->whereNull('bank_reconciliation_id')
                ->whereHas('journalEntry', fn ($q) => $q->where('is_posted', true)->whereNull('voided_at'))
                ->pluck('id')
                ->all();

            $marked = array_values(array_unique(array_map('intval', [...$autoMarkedIds, ...$legacyClearedIds])));

            $rec->forceFill(['marked_line_ids' => $marked])->save();

            return $rec->fresh();
        });
    }

    public function complete(BankReconciliation $rec, ?User $user = null): BankReconciliation
    {
        return DB::transaction(function () use ($rec, $user) {
            $rec->refresh();

            if (! $rec->isInProgress()) {
                throw new RuntimeException(__('This reconciliation is not in progress: :reconciliation', ['reconciliation' => $rec->accountAndStatementDate()]));
            }

            $difference = $this->differenceCents($rec);

            if ($difference !== 0) {
                throw ReconciliationOutOfBalanceException::from($difference);
            }

            $ids = $this->ownLineIds($rec, $rec->markedLineIds());

            if (! empty($ids)) {
                JournalLine::query()
                    ->where('account_id', $rec->account_id)
                    ->whereIn('id', $ids)
                    ->whereNull('cleared_at')
                    ->update(['cleared_at' => now()]);

                JournalLine::query()
                    ->where('account_id', $rec->account_id)
                    ->whereIn('id', $ids)
                    ->update(['bank_reconciliation_id' => $rec->id]);
            }

            // A service-charge or interest line is stamped with this
            // reconciliation when it is posted. One that ended up unticked was
            // not counted in the balance, so it must not stay cleared.
            $this->unstamp($rec, JournalLine::query()
                ->where('bank_reconciliation_id', $rec->id)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->diff($ids)
                ->values()
                ->all());

            $rec->forceFill([
                'marked_line_ids' => $ids,
                'status' => BankReconciliationStatus::Completed->value,
                'completed_at' => now(),
                'completed_by_user_id' => $user?->id,
            ])->save();

            return $rec->fresh();
        });
    }

    /**
     * Edit the starting figures of an in-progress reconciliation in place,
     * preserving the lines the user has already marked. A *changed* service
     * charge or interest amount is applied by reversing the existing aux entry
     * and re-posting the new one, so the GL and the rec's marked set stay
     * consistent; an *unchanged* one is left strictly alone — see
     * {@see self::adjustmentUnchanged()}. Both halves of a replaced aux entry
     * stay visible on the reconcile screen and net to zero, because they are
     * real postings on the bank and the register shows them.
     *
     * @param  array{cents:int,date:CarbonInterface,account_id:int}|null  $serviceCharge
     * @param  array{cents:int,date:CarbonInterface,account_id:int}|null  $interestEarned
     */
    public function updateDetails(
        BankReconciliation $rec,
        CarbonInterface $statementDate,
        int $endingBalanceCents,
        int $beginningBalanceCents,
        ?array $serviceCharge = null,
        ?array $interestEarned = null,
    ): BankReconciliation {
        // Reversing the existing service-charge / interest entries voids
        // transactions dated on this rec's statement date, which the lock guard
        // would otherwise block — bypass it for the duration of the edit.
        return ReconciliationLockBypass::silence(fn () => DB::transaction(function () use ($rec, $statementDate, $endingBalanceCents, $beginningBalanceCents, $serviceCharge, $interestEarned) {
            $rec->refresh();

            if (! $rec->isInProgress()) {
                throw new RuntimeException(__('This reconciliation is not in progress: :reconciliation', ['reconciliation' => $rec->accountAndStatementDate()]));
            }

            /** @var Account $account */
            $account = $rec->account()->firstOrFail();

            $rec->forceFill([
                'statement_date' => $statementDate->toDateString(),
                'beginning_balance_cents' => $beginningBalanceCents,
                'ending_balance_cents' => $endingBalanceCents,
            ])->save();

            $marked = $rec->markedLineIds();

            $this->resetServiceCharge($rec, $account, $serviceCharge, $marked);
            $this->resetInterest($rec, $account, $interestEarned, $marked);

            $rec->forceFill(['marked_line_ids' => array_values(array_unique(array_map('intval', $marked)))])->save();

            return $rec->fresh();
        }));
    }

    public function undo(BankReconciliation $rec): void
    {
        // Reversing the service-charge / interest entries voids transactions dated
        // on this still-completed reconciliation's statement date, so bypass the
        // reconciliation lock for the duration of the undo.
        ReconciliationLockBypass::silence(fn () => DB::transaction(function () use ($rec) {
            $rec->refresh();
            $rec->loadMissing('serviceChargeEntry', 'interestEarnedEntry');

            if (! $rec->isCompleted()) {
                throw new RuntimeException(__('This reconciliation is not completed: :reconciliation', ['reconciliation' => $rec->accountAndStatementDate()]));
            }

            if (BankReconciliation::latestCompletedFor($rec->account_id)?->id !== $rec->id) {
                throw new RuntimeException(__('Only the most recent reconciliation for this account can be undone.'));
            }

            if ($rec->serviceChargeEntry && ! $rec->serviceChargeEntry->isVoided()) {
                $this->reverseAdjustment(
                    $rec->serviceChargeEntry,
                    "Undo reconciliation of {$rec->statementDay()} — service charge reversal",
                );
            }

            if ($rec->interestEarnedEntry && ! $rec->interestEarnedEntry->isVoided()) {
                $this->reverseAdjustment(
                    $rec->interestEarnedEntry,
                    "Undo reconciliation of {$rec->statementDay()} — interest earned reversal",
                );
            }

            JournalLine::query()
                ->where('bank_reconciliation_id', $rec->id)
                ->update([
                    'cleared_at' => null,
                    'bank_reconciliation_id' => null,
                ]);

            $rec->delete();
        }));
    }

    public function toggleMark(BankReconciliation $rec, int $lineId): BankReconciliation
    {
        return DB::transaction(function () use ($rec, $lineId) {
            $rec->refresh();

            if (! $rec->isInProgress()) {
                throw new RuntimeException(__('This reconciliation is not in progress: :reconciliation', ['reconciliation' => $rec->accountAndStatementDate()]));
            }

            $line = JournalLine::query()
                ->where('account_id', $rec->account_id)
                ->findOrFail($lineId);

            $ids = $rec->markedLineIds();

            if (in_array($line->id, $ids, true)) {
                $ids = array_values(array_diff($ids, [$line->id]));
            } elseif ($this->ownLineIds($rec, [(int) $line->id]) === []) {
                throw new PostingValidationException(__('This transaction is already on another reconciliation, or is not posted.'));
            } else {
                $ids[] = (int) $line->id;
            }

            $rec->forceFill(['marked_line_ids' => $ids])->save();

            return $rec->fresh();
        });
    }

    /**
     * Bulk companion to {@see toggleMark()}: merge a set of journal-line ids into the
     * rec's marked set in one shot. Used by the bank-statement importer to pre-tick
     * every auto-matched line before handing the user the reconcile screen. Only ids
     * that genuinely belong to this account's ledger are accepted, and not those another
     * reconciliation has cleared since they were matched.
     *
     * @param  list<int>  $lineIds
     */
    public function markLines(BankReconciliation $rec, array $lineIds): BankReconciliation
    {
        return DB::transaction(function () use ($rec, $lineIds) {
            $rec->refresh();

            if (! $rec->isInProgress()) {
                throw new RuntimeException(__('This reconciliation is not in progress: :reconciliation', ['reconciliation' => $rec->accountAndStatementDate()]));
            }

            $lineIds = array_values(array_unique(array_map('intval', $lineIds)));

            if ($lineIds === []) {
                return $rec->fresh();
            }

            $merged = array_values(array_unique([...$rec->markedLineIds(), ...$this->ownLineIds($rec, $lineIds)]));

            $rec->forceFill(['marked_line_ids' => $merged])->save();

            return $rec->fresh();
        });
    }

    public function cancel(BankReconciliation $rec): void
    {
        // An in-progress rec never trips the lock (the guard only matches completed
        // recs), but bypass defensively in case its service-charge / interest
        // entries fall inside another account's reconciled period.
        ReconciliationLockBypass::silence(fn () => DB::transaction(function () use ($rec) {
            $rec->refresh();
            $rec->loadMissing('serviceChargeEntry', 'interestEarnedEntry');

            if (! $rec->isInProgress()) {
                throw new RuntimeException(__('This reconciliation is not in progress: :reconciliation', ['reconciliation' => $rec->accountAndStatementDate()]));
            }

            if ($rec->serviceChargeEntry && ! $rec->serviceChargeEntry->isVoided()) {
                $this->reverseAdjustment(
                    $rec->serviceChargeEntry,
                    "Cancel reconciliation of {$rec->statementDay()} — service charge reversal",
                );
            }

            if ($rec->interestEarnedEntry && ! $rec->interestEarnedEntry->isVoided()) {
                $this->reverseAdjustment(
                    $rec->interestEarnedEntry,
                    "Cancel reconciliation of {$rec->statementDay()} — interest earned reversal",
                );
            }

            JournalLine::query()
                ->where('bank_reconciliation_id', $rec->id)
                ->update([
                    'cleared_at' => null,
                    'bank_reconciliation_id' => null,
                ]);

            $rec->delete();
        }));
    }

    /**
     * Keep the reconciliation's recorded service-charge / interest date in step
     * with an adjustment entry whose header was edited from the general journal
     * ({@see UpdateJournalEntryHeader}). Amounts and
     * accounts are not touched — the journal cannot change those lines.
     */
    public function syncAdjustmentEntry(JournalEntry $entry): void
    {
        if ($entry->source_type !== BankReconciliation::class || $entry->source_id === null) {
            return;
        }

        $rec = BankReconciliation::withoutGlobalScopes()
            ->where('company_id', $entry->company_id)
            ->find($entry->source_id);

        if ($rec === null) {
            return;
        }

        $date = Carbon::parse($entry->entry_date)->toDateString();
        $changes = [];

        if ($rec->service_charge_entry_id !== null && (int) $rec->service_charge_entry_id === (int) $entry->id) {
            $changes['service_charge_date'] = $date;
        }

        if ($rec->interest_earned_entry_id !== null && (int) $rec->interest_earned_entry_id === (int) $entry->id) {
            $changes['interest_earned_date'] = $date;
        }

        if ($changes !== []) {
            $rec->forceFill($changes)->save();
        }
    }

    public function differenceCents(BankReconciliation $rec): int
    {
        return $rec->ending_balance_cents - $this->clearedBalanceCents($rec);
    }

    /**
     * The posted lines of the reconciliation's account that it may count: those
     * no other reconciliation has cleared.
     *
     * @return Builder<JournalLine>
     */
    protected function ownLines(BankReconciliation $rec): Builder
    {
        return JournalLine::query()
            ->where('account_id', $rec->account_id)
            ->where('is_posted', true)
            ->where(fn (Builder $q) => $q->whereNull('bank_reconciliation_id')->orWhere('bank_reconciliation_id', $rec->id));
    }

    /**
     * @param  array<int, int>  $lineIds
     * @return list<int> those of them in {@see self::ownLines()}, in the order given
     */
    protected function ownLineIds(BankReconciliation $rec, array $lineIds): array
    {
        $own = $this->ownLines($rec)->whereIn('id', $lineIds)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return array_values(array_intersect($lineIds, $own));
    }

    /**
     * The beginning balance plus every ticked line, in the account's currency.
     */
    public function clearedBalanceCents(BankReconciliation $rec): int
    {
        $ids = $rec->markedLineIds();

        if (empty($ids)) {
            return $rec->beginning_balance_cents;
        }

        $sum = $this->amountsFor($rec)->sum($this->ownLines($rec)->whereIn('id', $ids));

        return $rec->beginning_balance_cents + $sum;
    }

    /**
     * How the reconciliation's account counts each line: in its own currency.
     */
    public function amountsFor(BankReconciliation $rec): AccountCurrencyAmounts
    {
        return AccountCurrencyAmounts::for($rec->account ?? $rec->account()->firstOrFail());
    }

    protected function lastEndingBalanceCents(Account $account): int
    {
        return BankReconciliation::latestCompletedFor($account->id)?->ending_balance_cents ?? 0;
    }

    /**
     * Reverse any existing service-charge entry, then post a fresh one when the
     * edited form still carries a charge. Keeps the rec's marked set pointed at
     * the live bank line.
     *
     * @param  array{cents:int,date:CarbonInterface,account_id:int}|null  $sc
     * @param  list<int>  $marked
     */
    protected function resetServiceCharge(BankReconciliation $rec, Account $account, ?array $sc, array &$marked): void
    {
        // Saving the edit form without touching the service charge must not
        // touch the ledger: reversing a live entry and re-posting an identical
        // one churns the GL, the audit trail and the rec's marked set for no
        // change at all.
        if ($this->adjustmentUnchanged(
            $rec->serviceChargeEntry()->first(),
            $sc,
            (int) $rec->service_charge_cents,
            $rec->service_charge_date,
            $rec->service_charge_account_id,
        )) {
            return;
        }

        if ($rec->service_charge_entry_id) {
            $existing = $rec->serviceChargeEntry()->first();

            if ($existing) {
                $bankLineIds = array_map('intval', $existing->lines()->where('account_id', $account->id)->pluck('id')->all());
                $marked = array_values(array_diff($marked, $bankLineIds));
                $this->unstamp($rec, $bankLineIds);

                if (! $existing->isVoided()) {
                    $this->reverseAdjustment($existing, "Edit reconciliation of {$rec->statementDay()} — service charge replaced");
                }
            }

            $rec->forceFill([
                'service_charge_cents' => 0,
                'service_charge_date' => null,
                'service_charge_account_id' => null,
                'service_charge_entry_id' => null,
            ])->save();
        }

        if ($sc && (int) ($sc['cents'] ?? 0) > 0) {
            [$entry, $bankLineId] = $this->postServiceChargeEntry($rec, $account, $sc);

            $rec->forceFill([
                'service_charge_cents' => (int) $sc['cents'],
                'service_charge_date' => Carbon::parse($sc['date'])->toDateString(),
                'service_charge_account_id' => $sc['account_id'],
                'service_charge_entry_id' => $entry->id,
            ])->save();

            $marked[] = (int) $bankLineId;
        }
    }

    /**
     * Reverse any existing interest entry, then post a fresh one when the edited
     * form still carries interest.
     *
     * @param  array{cents:int,date:CarbonInterface,account_id:int}|null  $int
     * @param  list<int>  $marked
     */
    protected function resetInterest(BankReconciliation $rec, Account $account, ?array $int, array &$marked): void
    {
        if ($this->adjustmentUnchanged(
            $rec->interestEarnedEntry()->first(),
            $int,
            (int) $rec->interest_earned_cents,
            $rec->interest_earned_date,
            $rec->interest_earned_account_id,
        )) {
            return;
        }

        if ($rec->interest_earned_entry_id) {
            $existing = $rec->interestEarnedEntry()->first();

            if ($existing) {
                $bankLineIds = array_map('intval', $existing->lines()->where('account_id', $account->id)->pluck('id')->all());
                $marked = array_values(array_diff($marked, $bankLineIds));
                $this->unstamp($rec, $bankLineIds);

                if (! $existing->isVoided()) {
                    $this->reverseAdjustment($existing, "Edit reconciliation of {$rec->statementDay()} — interest replaced");
                }
            }

            $rec->forceFill([
                'interest_earned_cents' => 0,
                'interest_earned_date' => null,
                'interest_earned_account_id' => null,
                'interest_earned_entry_id' => null,
            ])->save();
        }

        if ($int && (int) ($int['cents'] ?? 0) > 0) {
            [$entry, $bankLineId] = $this->postInterestEntry($rec, $account, $int);

            $rec->forceFill([
                'interest_earned_cents' => (int) $int['cents'],
                'interest_earned_date' => Carbon::parse($int['date'])->toDateString(),
                'interest_earned_account_id' => $int['account_id'],
                'interest_earned_entry_id' => $entry->id,
            ])->save();

            $marked[] = (int) $bankLineId;
        }
    }

    /**
     * Reverse a service-charge or interest entry on its own date. Reversing it
     * on today's would leave the statement's period with a charge that was
     * corrected or taken back, and put the correction in a period it has nothing
     * to do with. So a closed period, or a filed tax return the entry is on,
     * refuses the change instead.
     *
     * @throws PeriodLockedException
     */
    protected function reverseAdjustment(JournalEntry $entry, string $memo): void
    {
        $date = CarbonImmutable::parse($entry->entry_date);

        if ($entry->company->isLockedFor($date)) {
            throw new PeriodLockedException(__('The service charge or interest on this reconciliation is dated :date, in a closed period, so it can’t be changed or taken back. Move the closing date back first.', ['date' => $date->toDateString()]));
        }

        // A tax return is worked out from its agency's payable account, so the
        // entry is on one only when it posted there.
        $agencies = TaxAgency::query()->whereIn('payable_account_id', $entry->lines()->pluck('account_id'))->pluck('id');
        $this->taxPeriods->ensureNotFiled((int) $entry->company_id, TaxCode::query()->whereIn('agency_id', $agencies)->pluck('id')->all(), $date);

        $this->journalPoster->void($entry, $date, $memo);
    }

    /**
     * Take this reconciliation's cleared stamp back off lines it did not
     * count — a replaced service charge or interest entry, or one left
     * unticked — so the register's cleared balance and the reconciliation's
     * detail agree with what was actually reconciled.
     *
     * @param  list<int>  $lineIds
     */
    protected function unstamp(BankReconciliation $rec, array $lineIds): void
    {
        if ($lineIds === []) {
            return;
        }

        JournalLine::query()
            ->whereIn('id', $lineIds)
            ->where('bank_reconciliation_id', $rec->id)
            ->update(['cleared_at' => null, 'bank_reconciliation_id' => null]);
    }

    /**
     * True when the edited form asks for exactly what the reconciliation
     * already carries, so the adjustment can be left alone.
     *
     * Two cases count as unchanged: nothing recorded and nothing asked for, or
     * a still-live entry whose amount, date and account all match the form. A
     * recorded adjustment whose entry has since been voided elsewhere is NOT
     * unchanged — it has to be re-posted.
     *
     * @param  array{cents?:int,date?:CarbonInterface,account_id?:int}|null  $incoming
     */
    protected function adjustmentUnchanged(
        ?JournalEntry $entry,
        ?array $incoming,
        int $recordedCents,
        mixed $recordedDate,
        ?int $recordedAccountId,
    ): bool {
        $cents = (int) ($incoming['cents'] ?? 0);

        if ($entry === null) {
            return $cents <= 0;
        }

        if ($entry->isVoided() || $cents <= 0) {
            return false;
        }

        return $cents === $recordedCents
            && (int) ($incoming['account_id'] ?? 0) === (int) $recordedAccountId
            && $recordedDate !== null
            && Carbon::parse($incoming['date'])->toDateString() === Carbon::parse($recordedDate)->toDateString();
    }

    /**
     * Service charge: DR expense account, CR bank.
     *
     * @param  array{cents:int,date:CarbonInterface,account_id:int}  $sc
     * @return array{0:JournalEntry,1:int} entry and the bank-side line id
     */
    protected function postServiceChargeEntry(BankReconciliation $rec, Account $account, array $sc): array
    {
        $date = Carbon::parse($sc['date']);
        $cents = (int) $sc['cents'];
        [$currency, $rate] = $this->adjustmentRate($account, $date);
        $home = $currency === null ? $cents : Currency::toHomeCents($cents, $rate);

        $entry = JournalEntry::query()->create([
            'company_id' => $account->company_id,
            'entry_no' => $this->entryNumbers->next($account->company),
            'entry_date' => $date->toDateString(),
            'memo' => "Bank service charge — {$account->name} reconciliation",
            'source_type' => BankReconciliation::class,
            'source_id' => $rec->id,
        ]);

        $entry->lines()->create([
            'account_id' => $sc['account_id'],
            'debit_cents' => $home,
            'credit_cents' => 0,
            'memo' => 'Bank service charge',
            'line_order' => 0,
            ...Currency::lineMemo($currency, $rate, $cents, 0),
        ]);

        $bankLine = $entry->lines()->create([
            'account_id' => $account->id,
            'debit_cents' => 0,
            'credit_cents' => $home,
            'memo' => 'Bank service charge',
            'line_order' => 1,
            'cleared_at' => now(),
            'bank_reconciliation_id' => $rec->id,
            ...Currency::lineMemo($currency, $rate, 0, $cents),
        ]);

        $entry->refresh();
        $this->journalPoster->post($entry);

        return [$entry->fresh(), (int) $bankLine->id];
    }

    /**
     * Interest earned: DR bank, CR income account.
     *
     * @param  array{cents:int,date:CarbonInterface,account_id:int}  $int
     * @return array{0:JournalEntry,1:int}
     */
    protected function postInterestEntry(BankReconciliation $rec, Account $account, array $int): array
    {
        $date = Carbon::parse($int['date']);
        $cents = (int) $int['cents'];
        [$currency, $rate] = $this->adjustmentRate($account, $date);
        $home = $currency === null ? $cents : Currency::toHomeCents($cents, $rate);

        $entry = JournalEntry::query()->create([
            'company_id' => $account->company_id,
            'entry_no' => $this->entryNumbers->next($account->company),
            'entry_date' => $date->toDateString(),
            'memo' => "Interest earned — {$account->name} reconciliation",
            'source_type' => BankReconciliation::class,
            'source_id' => $rec->id,
        ]);

        $bankLine = $entry->lines()->create([
            'account_id' => $account->id,
            'debit_cents' => $home,
            'credit_cents' => 0,
            'memo' => 'Interest earned',
            'line_order' => 0,
            'cleared_at' => now(),
            'bank_reconciliation_id' => $rec->id,
            ...Currency::lineMemo($currency, $rate, $cents, 0),
        ]);

        $entry->lines()->create([
            'account_id' => $int['account_id'],
            'debit_cents' => 0,
            'credit_cents' => $home,
            'memo' => 'Interest earned',
            'line_order' => 1,
            ...Currency::lineMemo($currency, $rate, 0, $cents),
        ]);

        $entry->refresh();
        $this->journalPoster->post($entry);

        return [$entry->fresh(), (int) $bankLine->id];
    }

    /**
     * The currency and rate a service charge or interest on $account books at.
     * The amount is in the account's currency, as on the statement: a home
     * account books it as is (no currency, rate 1); a foreign one converts at
     * the rate for the adjustment's date, the lookup the statement feed and the
     * expense and deposit posters use, so a fee posts the same home value
     * whichever way it is recorded. No rate for the date throws
     * MissingExchangeRateException rather than posting unconverted.
     *
     * @return array{0: ?string, 1: string}
     */
    protected function adjustmentRate(Account $account, CarbonInterface $date): array
    {
        $company = $account->company;

        if ($company->isHomeCurrency($account->currency_code)) {
            return [null, '1'];
        }

        $currency = mb_strtoupper((string) $account->currency_code);

        return [$currency, $this->exchangeRates->rateFor($company, $currency, CarbonImmutable::parse($date->toDateString()))];
    }
}
