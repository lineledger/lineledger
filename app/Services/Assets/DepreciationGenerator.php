<?php

namespace App\Services\Assets;

use App\Actions\Accounting\SaveJournalEntry;
use App\Models\Asset;
use App\Models\AssetDepreciationEntry;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Scopes\CompanyScope;
use App\Services\Recurring\RecurringJournalEntryGenerator;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns the asset register into Draft monthly book-depreciation journal
 * entries by feeding the existing SaveJournalEntry action — one draft per
 * company per uncovered month, bundling every due asset as a debit
 * (depreciation expense) / credit (accumulated depreciation) line pair.
 * Never posts to the general ledger — a human reviews and posts each draft.
 *
 * Mirrors {@see RecurringJournalEntryGenerator}: binds
 * app('current_company') for the action call (not bound in a job/command).
 * Idempotency lives in asset_depreciation_entries (one row per asset per
 * month); its unique(asset_id, period) index is the concurrency backstop — a
 * racing worker aborts its per-month transaction and the next run reconciles.
 *
 * Skip rules: months that haven't ended yet (company-timezone today), months
 * whose end falls on or before the lock date (permanently — record those
 * manually), months from the disposal month onward, and months already
 * covered by a pivot row or by depreciation recorded before the asset was
 * registered (see {@see DepreciationSchedule}). Voided entries keep their
 * pivot rows, so voided months never regenerate; deleted drafts cascade their
 * rows away and do.
 *
 * Correcting an asset's cost, salvage value or life never changes an entry that
 * exists: the months still to come take what remains (DepreciationSchedule).
 */
class DepreciationGenerator
{
    /**
     * Hard cap on catch-up months generated per asset in a single run,
     * guarding against a pathological backdated in-service date flooding the
     * journal. Mirrors the recurring generator's MAX_CATCHUP.
     */
    protected const MAX_CATCHUP = 60;

    /**
     * Generate every uncovered, ended month for the company's auto-depreciating
     * assets, grouped into one draft journal entry per month.
     *
     * @return Collection<int, JournalEntry>
     */
    public function generateDue(Company $company, CarbonImmutable $today): Collection
    {
        $created = collect();
        $today = $today->startOfDay();

        // Only the company scope is dropped: a deleted asset no longer depreciates.
        $assets = Asset::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->where('auto_depreciate', true)
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->filter(fn (Asset $asset): bool => $asset->isAutoDepreciable());

        if ($assets->isEmpty()) {
            return $created;
        }

        $generated = $this->generatedMonths($company, $assets->pluck('id')->all());

        /** @var array<string, list<array{asset: Asset, amount_cents: int}>> $due keyed by first-of-month Y-m-d */
        $due = [];

        foreach ($assets as $asset) {
            $months = $this->dueMonths($asset, $company, $today, $generated[$asset->id] ?? []);

            if (count($months) > self::MAX_CATCHUP) {
                Log::warning('Asset depreciation hit catch-up cap.', [
                    'asset_id' => $asset->id,
                    'company_id' => $company->id,
                ]);
                $months = array_slice($months, 0, self::MAX_CATCHUP);
            }

            foreach ($months as $month) {
                $due[$month['period']->format('Y-m-d')][] = [
                    'asset' => $asset,
                    'amount_cents' => $month['amount_cents'],
                ];
            }
        }

        ksort($due);

        foreach ($due as $periodKey => $items) {
            // Bound as the transaction begins: that is when it takes its turn
            // with the saves people make (OrganizationTurn).
            $created->push($this->withCompany($company, fn (): JournalEntry => DB::transaction(
                fn (): JournalEntry => $this->createDraftFor($company, CarbonImmutable::parse($periodKey), $items)
            )));
        }

        return $created;
    }

    /**
     * The months automatic depreciation would still draft for one asset, as of
     * $today: what the asset form warns about before a backdated in-service
     * date floods the journal. The asset may be unsaved (the form's draft); a
     * saved one skips the months it already has entries for. Not capped: the
     * generator drafts at most MAX_CATCHUP of them per run, and the next runs
     * draft the rest.
     *
     * @return list<array{period: CarbonImmutable, amount_cents: int}>
     */
    public function pendingMonths(Asset $asset, Company $company, CarbonImmutable $today): array
    {
        if (! $asset->isAutoDepreciable()) {
            return [];
        }

        $generated = $asset->exists ? $this->generatedMonths($company, [$asset->id])[$asset->id] ?? [] : [];

        return $this->dueMonths($asset, $company, $today->startOfDay(), $generated);
    }

    /**
     * The months that already have an entry, by asset.
     *
     * @param  array<int, int>  $assetIds
     * @return array<int, array<string, array{amount_cents: int, voided: bool}>>
     */
    protected function generatedMonths(Company $company, array $assetIds): array
    {
        return AssetDepreciationEntry::query()
            ->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('asset_id', $assetIds)
            ->with(['journalEntry' => fn (Relation $entry) => $entry->withoutGlobalScopes()->select(['id', 'voided_at'])])
            ->get(['id', 'asset_id', 'journal_entry_id', 'period', 'amount_cents'])
            ->groupBy('asset_id')
            ->map(fn (Collection $rows): array => AssetDepreciationEntry::byMonth($rows))
            ->all();
    }

    /**
     * Every uncovered, ended, unlocked month of the asset's schedule before its
     * disposal month, oldest first.
     *
     * @param  array<string, array{amount_cents: int, voided: bool}>  $generated  keyed by first-of-month Y-m-d
     * @return list<array{period: CarbonImmutable, amount_cents: int}>
     */
    protected function dueMonths(Asset $asset, Company $company, CarbonImmutable $today, array $generated): array
    {
        $disposalMonth = $asset->disposed_at !== null
            ? CarbonImmutable::parse($asset->disposed_at->toDateString())->startOfMonth()
            : null;
        $months = [];

        foreach (DepreciationSchedule::for($asset, $generated) as $row) {
            /** @var CarbonImmutable $period */
            $period = $row['period'];

            // Only months that have fully ended on the organization's calendar
            // are due; schedule rows are ascending so the rest are unfinished
            // too. Compared as dates: $today is midnight in the organization's
            // time zone and the schedule's months are in the app's.
            if ($period->endOfMonth()->toDateString() >= $today->toDateString()) {
                break;
            }

            // No depreciation in or after the disposal month.
            if ($disposalMonth !== null && $period->greaterThanOrEqualTo($disposalMonth)) {
                break;
            }

            if (isset($generated[$period->format('Y-m-d')])) {
                continue;
            }

            // Locked months are permanently skipped — record them manually.
            if ($company->isLockedFor($period->endOfMonth()->startOfDay())) {
                continue;
            }

            // A zero month (base rounds to 0¢, or depreciation recorded before
            // the asset was registered covers it) has nothing to post; leave it
            // uncovered so the schedule still totals via the final month.
            if ((int) $row['amount_cents'] === 0) {
                continue;
            }

            $months[] = ['period' => $period, 'amount_cents' => (int) $row['amount_cents']];
        }

        return $months;
    }

    /**
     * Create one draft journal entry for the month plus its idempotency rows.
     *
     * @param  list<array{asset: Asset, amount_cents: int}>  $items
     */
    protected function createDraftFor(Company $company, CarbonImmutable $period, array $items): JournalEntry
    {
        $lines = [];

        foreach ($items as $item) {
            $asset = $item['asset'];
            $memo = $asset->asset_no.' — '.$asset->name;

            $lines[] = [
                'account_id' => $asset->depreciation_expense_account_id,
                'debit_cents' => $item['amount_cents'],
                'credit_cents' => 0,
                'memo' => $memo,
                'contact_id' => null,
            ];
            $lines[] = [
                'account_id' => $asset->accumulated_depreciation_account_id,
                'debit_cents' => 0,
                'credit_cents' => $item['amount_cents'],
                'memo' => $memo,
                'contact_id' => null,
            ];
        }

        $entry = $this->withCompany($company, fn (): JournalEntry => app(SaveJournalEntry::class)->handle([
            'entry_no' => null,
            'entry_date' => $period->endOfMonth()->toDateString(),
            'memo' => 'Monthly depreciation — '.$period->format('F Y'),
            'lines' => $lines,
        ]));

        $now = now();

        AssetDepreciationEntry::query()->insert(array_map(fn (array $item): array => [
            'company_id' => $company->id,
            'asset_id' => $item['asset']->id,
            'journal_entry_id' => $entry->id,
            'period' => $period->format('Y-m-d'),
            'amount_cents' => $item['amount_cents'],
            'created_at' => $now,
            'updated_at' => $now,
        ], $items));

        return $entry;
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
