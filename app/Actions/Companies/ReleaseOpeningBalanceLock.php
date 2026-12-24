<?php

namespace App\Actions\Companies;

use App\Enums\AuditAction;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Services\Audit\AccountingAuditRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Undoes the lock that finalizing the opening balances set, and only that one.
 *
 * The audit log says whose lock it is: the last change that moved the lock
 * must be the finalize, and the lock must still be where it put it. The lock it replaced then comes back (none, usually). A lock that
 * was already in place, was set since, or can't be traced stays.
 */
class ReleaseOpeningBalanceLock
{
    public const FINALIZED = 'opening_balances_finalized';

    public const UNFINALIZED = 'opening_balances_unfinalized';

    public function __construct(private readonly AccountingAuditRecorder $audit) {}

    /**
     * @return string|null the date the books are now closed through (Y-m-d), null when open
     */
    public function handle(Company $company): ?string
    {
        return DB::transaction(function () use ($company): ?string {
            $locked = Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $current = $locked->lock_date !== null ? CarbonImmutable::parse($locked->lock_date)->toDateString() : null;

            $payload = AccountingAuditLog::query()
                ->withoutGlobalScopes()
                ->where('company_id', $locked->id)
                ->where('action', AuditAction::PeriodLockChanged->value)
                ->orderByDesc('sequence')
                ->get(['id', 'payload'])
                ->map(fn (AccountingAuditLog $row): array => (array) $row->getAttribute('payload'))
                ->first(fn (array $payload): bool => ($payload['from'] ?? null) !== ($payload['to'] ?? null)) ?? [];

            $previous = $payload['from'] ?? null;
            $setByFinalize = $current !== null
                && ($payload['reason'] ?? null) === self::FINALIZED
                && ($payload['to'] ?? null) === $current;

            if (! $setByFinalize) {
                return $current;
            }

            $locked->update(['lock_date' => $previous]);

            $this->audit->record((int) $locked->id, AuditAction::PeriodLockChanged, $locked, [
                'from' => $current,
                'to' => $previous,
                'reason' => self::UNFINALIZED,
            ]);

            $company->refresh();

            return $previous;
        });
    }
}
