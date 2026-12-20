<?php

namespace App\Services\Recurring;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\RecurringDocument;
use App\Models\RecurringJournalEntry;
use App\Models\User;
use App\Notifications\Companies\RecurringScheduleProblemNotification;
use Illuminate\Contracts\Auth\Authenticatable;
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
     *
     * @param  int  $drafts  How many invoices were left as drafts.
     * @param  Authenticatable|null  $except  Who has just read the reason on screen.
     */
    public function send(Company $company, RecurringDocument|RecurringJournalEntry $schedule, string $reason, int $drafts = 1, ?Authenticatable $except = null): void
    {
        $notification = new RecurringScheduleProblemNotification($company, $schedule, $reason, $drafts);

        DB::afterCommit(function () use ($company, $notification, $except): void {
            $owners = $company->members()
                ->wherePivot('role', CompanyRole::Owner->value)
                ->get()
                ->reject(fn (User $user): bool => $user->isDisabled() || $user->id === $except?->getAuthIdentifier());

            Notification::send($owners, $notification);
        });
    }
}
