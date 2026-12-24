<?php

namespace App\Notifications\Companies;

use App\Models\Company;
use App\Support\Http\CanonicalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells someone who asked to join an organization that they are in.
 */
class JoinRequestApproved extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Company $company) {}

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
            ->subject(__('You can now use :companyName', ['companyName' => $this->company->name]))
            ->line(__('Your request to join :companyName was approved.', ['companyName' => $this->company->name]))
            ->action(__('Open :companyName', ['companyName' => $this->company->name]), CanonicalUrl::route('dashboard', ['company' => $this->company->slug]));
    }
}
