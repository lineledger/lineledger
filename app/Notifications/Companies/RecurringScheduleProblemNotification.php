<?php

namespace App\Notifications\Companies;

use App\Models\Company;
use App\Models\RecurringDocument;
use App\Models\RecurringJournalEntry;
use App\Services\Recurring\ScheduleProblemAlert;
use App\Support\Http\CanonicalUrl;
use App\Support\Locales;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an organization's owners that a recurring schedule could not do its
 * work: it was paused, or an invoice it was to post was left as a draft. Sent
 * once per problem ({@see ScheduleProblemAlert}).
 *
 * It carries what it says rather than the schedule, so the email still goes out
 * if the schedule is changed or deleted before the queue gets to it.
 */
class RecurringScheduleProblemNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $scheduleId;

    public bool $isJournal;

    public ?string $scheduleName;

    /** Whether the schedule stopped, rather than left an invoice as a draft. */
    public bool $paused;

    public function __construct(public Company $company, RecurringDocument|RecurringJournalEntry $schedule, public string $reason, public int $drafts = 1)
    {
        $this->scheduleId = (int) $schedule->id;
        $this->isJournal = $schedule instanceof RecurringJournalEntry;
        $this->scheduleName = $schedule->name;
        $this->paused = $schedule->paused_reason === $reason;
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $values = [
            'name' => $this->scheduleName ?: __('Untitled schedule'),
            'company' => $this->company->name,
        ];

        return (new MailMessage)
            ->subject(__('Recurring schedule needs attention: :name — :company', $values))
            ->greeting(__('A recurring schedule needs attention'))
            ->line($this->paused
                ? __('The schedule ":name" at :company could not create its next document, so it was paused.', $values)
                : trans_choice('The schedule ":name" at :company created an invoice but could not post it, so the invoice was left as a draft. It has not been sent to the customer.|The schedule ":name" at :company created :count invoices but could not post them, so they were left as drafts. They have not been sent to the customer.', $this->drafts, $values))
            ->line(__('Reason: :reason', ['reason' => Locales::name($this->reason)]))
            ->line($this->paused
                ? __('Your other schedules carried on. Fix the cause, then resume the schedule: it creates what it missed on its next run.')
                : trans_choice('Your other schedules carried on. Fix the cause, then post the draft. You get no more emails about this schedule while the draft is waiting.|Your other schedules carried on. Fix the cause, then post the drafts. You get no more emails about this schedule while a draft is waiting.', $this->drafts))
            ->action(__('Open the schedule'), CanonicalUrl::route(
                $this->isJournal ? 'recurring-journal.show' : 'recurring.show',
                ['company' => $this->company->slug, 'recurring' => $this->scheduleId],
            ));
    }
}
