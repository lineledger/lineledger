<?php

namespace App\Notifications\Payroll;

use App\Contracts\CustomerFacingNotification;
use App\Models\Company;
use App\Models\PayRunLine;
use App\Services\Reporting\PayStatementRenderer;
use App\Support\Http\CanonicalUrl;
use App\Support\Locales;
use App\Support\Mail\CustomerMailSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Emails an employee their pay statement: the PDF, a link to the employee
 * portal, or both. Branded as the employing company and sent from
 * {@see CustomerMailSender}, in the employee's language. No pay figure is in the
 * subject or the text, and the link is the portal's own page, not a sign-in
 * token, so a forwarded email opens nothing.
 */
class PayStatementNotification extends Notification implements CustomerFacingNotification, ShouldQueue
{
    use Queueable;

    /** A run deleted before the email went out has no statement to send. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public PayRunLine $line,
        public Company $company,
        public bool $attachPdf,
        public bool $includeLink,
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

    /**
     * Asked again as the email is sent: the run may have been voided since.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return (bool) $this->line->payRun()->first()?->isPosted();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = $this->company->brand_name ?: $this->company->name;
        $replyTo = $this->company->payroll_contact_email ?: $this->company->email;

        $mail = (new MailMessage)
            ->subject(__('Your pay statement from :company', ['company' => $name]))
            ->from(CustomerMailSender::fromAddress(), $name)
            ->markdown('emails.pay-statement', [
                'companyName' => $name,
                'companyLogo' => $this->company->emailLogo(),
                'payDate' => Locales::formatDate($this->line->payRun->pay_date, 'M j, Y'),
                'attached' => $this->attachPdf,
                'actionUrl' => $this->includeLink
                    ? CanonicalUrl::route('employee-portal.dashboard', ['company' => $this->company->slug])
                    : null,
            ]);

        if (filled($replyTo)) {
            $mail->replyTo($replyTo, $name);
        }

        if ($this->attachPdf) {
            $statements = app(PayStatementRenderer::class);

            $mail->attachData($statements->raw($this->company, $this->line), $statements->filename($this->line), [
                'mime' => 'application/pdf',
            ]);
        }

        return $mail;
    }
}
