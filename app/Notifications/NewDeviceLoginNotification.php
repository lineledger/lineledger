<?php

namespace App\Notifications;

use App\Support\Http\CanonicalUrl;
use App\Support\UserAgentSummary;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\InteractsWithQueue;

/**
 * "Was this you?" email sent when a user signs in from a device we have not seen
 * before. Queued — it is user-facing, not an infra alarm, so it rides the normal
 * mail queue.
 */
class NewDeviceLoginNotification extends Notification implements ShouldQueue
{
    use InteractsWithQueue;

    public function __construct(
        public ?string $ipAddress,
        public ?string $userAgent,
        public CarbonInterface $at,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('New sign-in to your LineLedger account'))
            ->greeting(__('New device sign-in'))
            ->line(__('Your account was just signed in to from a device we have not seen before.'))
            ->line(__('Device: :device', ['device' => UserAgentSummary::label($this->userAgent)]))
            ->line(__('IP address: :ip', ['ip' => $this->ipAddress ?? __('unknown')]))
            ->line(__('Time: :time UTC', ['time' => $this->at->locale(app()->getLocale())->isoFormat('llll')]))
            ->line(__('If this was you, no action is needed.'))
            ->line(__('If it was not, change your password now and review your account security.'))
            ->action(__('Review security settings'), CanonicalUrl::route('security.edit'));
    }
}
