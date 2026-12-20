<?php

namespace App\Enums;

use App\Models\Company;
use App\Services\Restore\CopiedSchedules;

/**
 * What the app does for an organization on its own, on a schedule, that its
 * customers or its books would notice if two copies of the organization both
 * did it. {@see CopiedSchedules} pauses these in a restored copy, and each
 * runner asks {@see Company::pausesScheduledWork()} before it starts.
 */
enum ScheduledWork: string
{
    case RecurringDocuments = 'recurring_documents';
    case RecurringJournalEntries = 'recurring_journal_entries';
    case PaymentReminders = 'payment_reminders';
    case ReportEmails = 'report_emails';

    public function label(): string
    {
        return match ($this) {
            self::RecurringDocuments => __('Recurring invoices and bills'),
            self::RecurringJournalEntries => __('Recurring journal entries'),
            self::PaymentReminders => __('Payment reminders'),
            self::ReportEmails => __('Scheduled report emails'),
        };
    }

    /** The page where it is turned on again. */
    public function routeName(): string
    {
        return match ($this) {
            self::RecurringDocuments => 'recurring.index',
            self::RecurringJournalEntries => 'recurring-journal.index',
            self::PaymentReminders => 'reminders.index',
            self::ReportEmails => 'reports.memorized',
        };
    }

    /** What that page says while it is paused. */
    public function pausedNotice(): string
    {
        return match ($this) {
            self::RecurringDocuments => __('This organization is a copy restored from a backup, so its recurring invoices and bills don’t run on their own yet. Turn them on once the original no longer creates them. The next daily run then creates everything that has come due since the backup was made.'),
            self::RecurringJournalEntries => __('This organization is a copy restored from a backup, so its recurring journal entries don’t run on their own yet. Turn them on once the original no longer creates them. The next daily run then creates everything that has come due since the backup was made.'),
            self::PaymentReminders => __('This organization is a copy restored from a backup, so payment reminders aren’t sent on their own yet. Turn them on once the original no longer sends them. You can still send one by hand.'),
            self::ReportEmails => __('This organization is a copy restored from a backup, so scheduled report emails aren’t sent yet, whoever set them up. Turn them on once the original no longer sends them.'),
        };
    }

    /**
     * The kinds named in stored data, in this enum's order. Anything else in
     * it is left out: a backup's settings can hold any JSON.
     *
     * @return list<self>
     */
    public static function fromStored(mixed $values): array
    {
        return is_array($values)
            ? array_values(array_filter(self::cases(), static fn (self $work): bool => in_array($work->value, $values, true)))
            : [];
    }

    /**
     * An organization's `settings` with exactly these kinds paused.
     *
     * @param  array<string, mixed>|null  $settings
     * @param  list<self>  $paused
     * @return array<string, mixed>
     */
    public static function pausedIn(?array $settings, array $paused): array
    {
        $settings ??= [];
        unset($settings['paused_scheduled_work']);

        return $paused === [] ? $settings : [...$settings, 'paused_scheduled_work' => array_column($paused, 'value')];
    }
}
