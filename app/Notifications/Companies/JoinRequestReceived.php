<?php

namespace App\Notifications\Companies;

use App\Models\Company;
use App\Models\User;
use App\Support\Http\CanonicalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an organization's owner that someone asked to join it.
 */
class JoinRequestReceived extends Notification implements ShouldQueue
{
    use Queueable;

    /** Nothing to say once the person or the organization is gone. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Company $company, public User $person) {}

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
            ->subject(__(':name asked to join :companyName', ['name' => $this->person->name, 'companyName' => $this->company->name]))
            ->line(__(':name (:email) asked to join :companyName. They see nothing in it until you approve the request and choose their roles.', [
                'name' => $this->person->name,
                'email' => $this->person->email,
                'companyName' => $this->company->name,
            ]))
            ->action(__('Review request'), CanonicalUrl::route('settings.users-and-roles', ['company' => $this->company->slug]));
    }
}
