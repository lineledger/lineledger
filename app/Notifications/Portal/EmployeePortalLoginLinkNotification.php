<?php

namespace App\Notifications\Portal;

use App\Contracts\CustomerFacingNotification;
use App\Models\Company;
use App\Models\Contact;
use App\Support\Mail\CustomerMailSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Magic-link sign-in email for the employee pay portal. Branded as the
 * employing company (header, footer, From display name) rather than the
 * platform, and sent from the installation's own address
 * ({@see CustomerMailSender}) — same pattern as InvoiceSharedNotification.
 */
class EmployeePortalLoginLinkNotification extends Notification implements CustomerFacingNotification, ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $url,
        public Company $company,
        public int $ttlMinutes,
    ) {}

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
        $fromAddress = CustomerMailSender::fromAddress();

        return (new MailMessage)
            ->subject(__('Sign in to your :company pay portal', ['company' => $name]))
            ->from($fromAddress, $name)
            ->markdown('emails.portal-login-link', [
                'companyName' => $name,
                'contactName' => $notifiable instanceof Contact ? $notifiable->display_name : null,
                'actionUrl' => $this->url,
                'ttlMinutes' => $this->ttlMinutes,
            ]);
    }
}
