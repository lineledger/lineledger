<?php

namespace App\Actions\Companies;

use App\Enums\AuditAction;
use App\Models\Company;
use App\Services\Audit\AccountingAuditRecorder;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Closes the books through a date as part of finishing something else
 * (opening balances, a QuickBooks import). It only ever closes more: books
 * already closed through a later date stay closed through it, so finishing
 * that work never reopens a period someone closed. Moving the lock back is a
 * person's decision, made under Organization settings.
 *
 * The audit row holds the lock before and the lock that applies afterwards;
 * the two are equal when an earlier or same date changed nothing.
 */
class LockBooksThrough
{
    public function __construct(private readonly AccountingAuditRecorder $audit) {}

    /**
     * @param  string  $reason  why, for the audit row
     * @return string the date the books are now closed through (Y-m-d)
     */
    public function handle(Company $company, CarbonInterface $through, string $reason): string
    {
        return DB::transaction(function () use ($company, $through, $reason): string {
            $locked = Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $previous = $locked->lock_date !== null ? CarbonImmutable::parse($locked->lock_date)->toDateString() : null;
            $lock = max($previous ?? '', $through->toDateString());

            if ($lock !== $previous) {
                $locked->update(['lock_date' => $lock]);
            }

            $this->audit->record((int) $locked->id, AuditAction::PeriodLockChanged, $locked, [
                'from' => $previous,
                'to' => $lock,
                'reason' => $reason,
            ]);

            $company->refresh();

            return $lock;
        });
    }
}
