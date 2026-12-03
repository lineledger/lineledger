<?php

namespace App\Notifications\Portal;

use App\Contracts\CustomerFacingNotification;
use App\Models\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Sent to the address an employee used to sign in to the pay portal with, when
 * their employer changes it: if they didn't expect it, they can ask. It names
 * neither the new address nor who made the change.
 */
class PortalEmailChangedNotification extends Notification implements CustomerFacingNotification, ShouldQueue
{
    use Queueable;

    public function __construct(public Company $company) {}

    public function sendingCompany(): Company
    {
        return $this->company;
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
        $name = $this->company->brand_name ?: $this->company->name;

        return (new MailMessage)
            ->subject(__('Your :company pay portal email address was changed', ['company' => $name]))
            ->from('no-reply@'.Str::after(config('mail.from.address'), '@'), $name)
            ->markdown('emails.portal-email-changed', ['companyName' => $name]);
    }
}
