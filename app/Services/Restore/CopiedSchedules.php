<?php

namespace App\Services\Restore;

use App\Enums\ScheduledWork;
use App\Models\Company;
use App\Models\Contact;
use App\Models\RecurringDocument;
use App\Models\RecurringJournalEntry;
use App\Models\ReportEmailSchedule;
use App\Models\User;
use App\Services\Backup\OriginSeal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Decides whether a restored organization goes on running its schedules.
 *
 * Next to its original it must not: both would create the same invoices, and
 * customers would get the same emails twice. So it starts with them paused
 * ({@see ScheduledWork}), for someone to turn on when the copy takes over. On
 * an installation without the original, as after a move to a new server, they
 * go on as they were.
 *
 * Whether the original is here is only said to someone who knows already: a
 * member of it, or someone holding a backup this installation made of it
 * ({@see OriginSeal}). Anybody else is told the schedules are live, whatever
 * the bundle claims to be.
 */
final class CopiedSchedules
{
    /**
     * Pause the new organization's schedules if its original is here too. Runs
     * inside the restore's transaction, so a schedule never sees the copy
     * without its pause.
     *
     * @param  array<string, mixed>  $manifest
     * @param  array<string, mixed>  $source  The bundle's `companies` row.
     * @return array{already_here: bool, paused: list<string>, live: list<string>} As the restore row keeps it.
     */
    public function settle(Company $copy, array $manifest, array $source, User $restorer): array
    {
        $active = $this->active((int) $copy->id);
        $paused = $copy->pausedScheduledWork();

        if ($alreadyHere = $this->alreadyHere($copy, $manifest, $source, $restorer)) {
            $paused = ScheduledWork::fromStored(array_column([...$paused, ...$active], 'value'));

            if ($paused !== []) {
                $copy->setPausedScheduledWork($paused);
            }
        }

        return [
            'already_here' => $alreadyHere,
            'paused' => array_column($paused, 'value'),
            'live' => array_values(array_diff(array_column($active, 'value'), array_column($paused, 'value'))),
        ];
    }

    /**
     * The backup's organization, or an earlier copy of it, is on this
     * installation. Copies keep the original's creation time, and a name can
     * change, so that is what tells them.
     *
     * @param  array<string, mixed>  $manifest
     * @param  array<string, mixed>  $source
     */
    private function alreadyHere(Company $copy, array $manifest, array $source, User $restorer): bool
    {
        try {
            $createdAt = is_string($source['created_at'] ?? null) ? CarbonImmutable::parse($source['created_at']) : null;
        } catch (Throwable) {
            $createdAt = null;
        }

        if ($createdAt === null) {
            return false;
        }

        return $restorer->companies()
            ->whereKeyNot($copy->id)
            ->get()
            ->contains(static fn (Company $company): bool => $company->created_at?->getTimestamp() === $createdAt->getTimestamp())
            || OriginSeal::original($manifest['origin'] ?? null, (int) ($source['id'] ?? 0), $createdAt) !== null;
    }

    /**
     * The kinds of scheduled work the organization has something for.
     *
     * @return list<ScheduledWork>
     */
    private function active(int $companyId): array
    {
        return array_values(array_filter(ScheduledWork::cases(), fn (ScheduledWork $work): bool => (match ($work) {
            ScheduledWork::RecurringDocuments => $this->switchedOn(RecurringDocument::query(), 'is_active', $companyId),
            ScheduledWork::RecurringJournalEntries => $this->switchedOn(RecurringJournalEntry::query(), 'is_active', $companyId),
            // Reminders only go to customers who have them turned on.
            ScheduledWork::PaymentReminders => $this->switchedOn(Contact::query(), 'reminder_emails_enabled', $companyId),
            ScheduledWork::ReportEmails => $this->switchedOn(ReportEmailSchedule::query(), 'is_active', $companyId),
        })->exists()));
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @return Builder<covariant Model>
     */
    private function switchedOn(Builder $query, string $column, int $companyId): Builder
    {
        return $query->where('company_id', $companyId)->where($column, true);
    }
}
