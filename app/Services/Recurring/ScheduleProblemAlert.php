<?php

namespace App\Services\Recurring;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\RecurringDocument;
use App\Models\RecurringJournalEntry;
use App\Models\User;
use App\Notifications\Companies\RecurringScheduleProblemNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Emails an organization's owners that a schedule needs them. The generators
 * call it once per problem, not once per run.
 */
final class ScheduleProblemAlert
{
    /**
     * Queued once the surrounding transaction has committed, so a schedule
     * whose work is undone tells nobody.
     */
    public function send(Company $company, RecurringDocument|RecurringJournalEntry $schedule, string $reason): void
    {
        $notification = new RecurringScheduleProblemNotification($company, $schedule, $reason);

        DB::afterCommit(function () use ($company, $notification): void {
            $owners = $company->members()
                ->wherePivot('role', CompanyRole::Owner->value)
                ->get()
                ->reject(fn (User $user): bool => $user->isDisabled());

            Notification::send($owners, $notification);
        });
    }
}
