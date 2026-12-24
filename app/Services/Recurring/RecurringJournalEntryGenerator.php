<?php

namespace App\Services\Recurring;

use App\Actions\Accounting\SaveJournalEntry;
use App\Enums\RecurrenceEndType;
use App\Enums\ScheduledWork;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\RecurringJournalEntry;
use App\Scopes\CompanyScope;
use App\Support\Locales;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Turns memorized journal-entry schedules into Draft journal entries by feeding the
 * existing SaveJournalEntry action. Never posts to the general ledger — a human
 * reviews and posts each generated draft.
 *
 * Mirrors {@see RecurringDocumentGenerator}: binds app('current_company') for the
 * action call (not bound in a job/command), and uses a row lock plus a re-read of
 * next_run_date inside the transaction for idempotency under concurrent workers.
 *
 * A schedule holds home amounts only. A line on a foreign-currency account gets
 * its foreign amount from SaveJournalEntry at the occurrence date's rate, so the
 * draft is worth reviewing before it is posted; with no rate on file for that
 * date the schedule pauses and says why, as it does for any draft that can't be
 * built, and the owners are told. An unexpected error is thrown, undoing this
 * schedule's work; the caller goes on to the next schedule.
 */
class RecurringJournalEntryGenerator
{
    /**
     * Hard cap on catch-up occurrences generated in a single run, guarding
     * against a pathological backdated start_date flooding the queue.
     */
    protected const MAX_CATCHUP = 60;

    public function __construct(
        protected NextRunDateCalculator $calculator,
        protected ScheduleProblemAlert $alert,
    ) {}

    /**
     * Generate every occurrence due on or before $today (catching up if the
     * scheduler missed days), advancing the schedule and applying its end rule.
     * Nothing in a restored copy that has them paused ({@see ScheduledWork}).
     *
     * @return Collection<int, JournalEntry>
     */
    public function generateDue(RecurringJournalEntry $schedule, CarbonImmutable $today): Collection
    {
        $created = collect();

        // The calendar day as a date column holds it, midnight UTC. $today is
        // midnight where the organization is, which is another instant.
        $today = CarbonImmutable::parse($today->toDateString());
        $organization = Company::query()->findOrFail($schedule->company_id);

        if ($organization->pausesScheduledWork(ScheduledWork::RecurringJournalEntries)) {
            return $created;
        }

        // Bound as the transaction begins, not only while a draft is built: that
        // is when it takes its turn with the saves people make (OrganizationTurn).
        $this->withCompany($organization, fn () => DB::transaction(function () use ($schedule, $today, $created): void {
            $row = $this->lockFresh($schedule);

            if ($row === null) {
                return;
            }

            $company = Company::query()->findOrFail($row->company_id);

            $reason = $this->withCompany($company, fn (): ?string => Locales::using('en', fn (): ?string => $this->blockingReason($row)));
            if ($reason !== null) {
                $this->pause($company, $row, $reason);

                return;
            }

            // A refusal is kept, so it is raised in the language the organization
            // shares, not the worker's.
            $language = Locales::forDocument(null, $company);
            $iterations = 0;

            while ($row->is_active
                && $row->next_run_date !== null
                && $row->next_run_date->lessThanOrEqualTo($today)) {
                if (++$iterations > self::MAX_CATCHUP) {
                    Log::warning('Recurring journal schedule hit catch-up cap.', [
                        'recurring_journal_entry_id' => $row->id,
                        'company_id' => $row->company_id,
                    ]);
                    break;
                }

                $date = CarbonImmutable::parse($row->next_run_date->toDateString());

                try {
                    $created->push(Locales::using($language, fn (): JournalEntry => DB::transaction(fn (): JournalEntry => $this->generateStep($row, $company, $date))));
                } catch (Throwable $e) {
                    // The draft could not be built — e.g. a line on a foreign-currency
                    // account and no exchange rate on file for the date. The date
                    // stays due, so it is drafted once the schedule is resumed.
                    $reason = ScheduleRefusal::storedReasonOrThrow($e, $language);
                    $row->refresh();
                    $this->pause($company, $row, $reason);

                    break;
                }

                if (! $row->is_active) {
                    break;
                }
            }
        }));

        return $created;
    }

    /**
     * Generate a single occurrence immediately (manual "Generate now"), using the
     * scheduled next_run_date, or the company's today when none is set. Throws if
     * the schedule is inactive or references something that no longer exists.
     */
    public function generateOne(RecurringJournalEntry $schedule): JournalEntry
    {
        return DB::transaction(function () use ($schedule): JournalEntry {
            $row = $this->lockFresh($schedule);

            if ($row === null || ! $row->is_active) {
                throw new RuntimeException(__('This recurring schedule is paused or ended.'));
            }

            $company = Company::query()->findOrFail($row->company_id);

            $reason = $this->withCompany($company, fn (): ?string => $this->blockingReason($row));
            if ($reason !== null) {
                throw new RuntimeException($reason);
            }

            $date = $row->next_run_date !== null
                ? CarbonImmutable::parse($row->next_run_date->toDateString())
                : $company->currentDateTime()->startOfDay();

            return $this->generateStep($row, $company, $date);
        });
    }

    /**
     * Create one draft for $date and advance the schedule one hop.
     */
    protected function generateStep(RecurringJournalEntry $row, Company $company, CarbonImmutable $date): JournalEntry
    {
        $created = $this->withCompany($company, fn (): JournalEntry => $this->createDraftFor($row, $date));

        $row->occurrences_generated = (int) $row->occurrences_generated + 1;
        $row->last_generated_at = now();
        $row->next_run_date = $this->calculator->next($row, $date)->toDateString();

        $this->applyEndRule($row);
        $row->save();

        return $created;
    }

    protected function createDraftFor(RecurringJournalEntry $row, CarbonImmutable $date): JournalEntry
    {
        $lines = $row->lines->map(fn ($line): array => [
            'account_id' => $line->account_id,
            'debit_cents' => (int) $line->debit_cents,
            'credit_cents' => (int) $line->credit_cents,
            'memo' => $line->memo,
            'contact_id' => $line->contact_id,
            'class_id' => $line->class_id,
            'location_id' => $line->location_id,
            'fund_id' => $line->fund_id,
        ])->all();

        $entry = app(SaveJournalEntry::class)->handle([
            'entry_no' => null,
            'entry_date' => $date->toDateString(),
            'memo' => $row->memo,
            'lines' => $lines,
        ]);

        $entry->forceFill(['recurring_journal_entry_id' => $row->id])->save();

        return $entry;
    }

    protected function applyEndRule(RecurringJournalEntry $row): void
    {
        switch ($row->end_type) {
            case RecurrenceEndType::OnDate:
                if ($row->end_date !== null
                    && $row->next_run_date !== null
                    && $row->next_run_date->greaterThan($row->end_date)) {
                    $row->is_active = false;
                    $row->next_run_date = null;
                }
                break;

            case RecurrenceEndType::AfterOccurrences:
                if ($row->max_occurrences !== null
                    && (int) $row->occurrences_generated >= (int) $row->max_occurrences) {
                    $row->is_active = false;
                    $row->next_run_date = null;
                }
                break;

            case RecurrenceEndType::Never:
            default:
                break;
        }
    }

    /**
     * Re-read the schedule under a row lock so concurrent workers cannot both
     * generate the same occurrence, with its line template eager-loaded. Null
     * once the schedule was deleted: it generates nothing more.
     */
    protected function lockFresh(RecurringJournalEntry $schedule): ?RecurringJournalEntry
    {
        return RecurringJournalEntry::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->whereKey($schedule->getKey())
            ->lockForUpdate()
            ->with('lines')
            ->first();
    }

    /**
     * Returns a human reason the schedule cannot generate (a dead line account),
     * or null when generation is safe.
     */
    protected function blockingReason(RecurringJournalEntry $row): ?string
    {
        $accountIds = $row->lines->pluck('account_id')->filter()->unique();

        if ($accountIds->isEmpty()) {
            return __('The schedule has no lines.');
        }

        $foundIds = Account::query()->whereIn('id', $accountIds)->pluck('id');

        if ($foundIds->count() !== $accountIds->count()) {
            return __('A line account no longer exists.');
        }

        return null;
    }

    protected function pause(Company $company, RecurringJournalEntry $row, string $reason): void
    {
        $row->is_active = false;
        $row->paused_reason = $reason;
        $row->save();

        $this->alert->send($company, $row, $reason);
    }

    /**
     * Bind $company as the current tenant for the closure, then restore whatever
     * (if anything) was bound before — so SaveJournalEntry and the global company
     * scope behave correctly inside a job.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    protected function withCompany(Company $company, Closure $callback): mixed
    {
        $previous = app()->bound('current_company') ? app('current_company') : null;
        app()->instance('current_company', $company);

        try {
            return $callback();
        } finally {
            if ($previous !== null) {
                app()->instance('current_company', $previous);
            } else {
                app()->forgetInstance('current_company');
            }
        }
    }
}
