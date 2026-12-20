<?php

namespace App\Notifications\Sales;

use App\Contracts\CustomerFacingNotification;
use App\Models\Company;
use App\Models\Estimate;
use App\Services\Reporting\EstimatePdfRenderer;
use App\Support\DocumentNumbers;
use App\Support\Locales;
use App\Support\Mail\CustomerMailSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Emails an estimate to a customer with the PDF attached and a link to view it
 * online and accept or reject it. Delivered like {@see InvoiceSharedNotification}:
 * from the installation's address under the company's name, with Reply-To
 * pointed at the company. The PDF is rendered at delivery time so the queued
 * job stays small.
 */
class EstimateSharedNotification extends Notification implements CustomerFacingNotification, ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     */
    public function __construct(
        public Estimate $estimate,
        public Company $company,
        public string $viewUrl,
        public string $subject,
        public string $message,
        public ?string $replyToAddress = null,
        public ?string $senderName = null,
        public array $cc = [],
        public array $bcc = [],
    ) {
        // Route-notified (a bare address), so there's no notifiable preference:
        // pin the document language here so Laravel renders the whole message in it.
        $this->locale = Locales::forDocument($estimate->contact, $company);
    }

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
        $companyName = $this->company->brandDisplayName();
        $senderName = $this->senderName ?: $companyName;
        $renderer = app(EstimatePdfRenderer::class);

        $mail = (new MailMessage)
            ->subject($this->subject)
            ->from(CustomerMailSender::fromAddress(), $senderName);

        if ($this->replyToAddress !== null) {
            $mail->replyTo($this->replyToAddress, $senderName);
        }

        if ($this->cc !== []) {
            $mail->cc($this->cc);
        }

        if ($this->bcc !== []) {
            $mail->bcc($this->bcc);
        }

        return $mail
            ->markdown('emails.estimate-shared', [
                'companyName' => $companyName,
                'companyLogo' => $this->company->emailLogo(),
                'introMessage' => $this->message,
                'detailLine' => $this->detailLine(),
                'actionUrl' => $this->viewUrl,
            ])
            ->attachData($renderer->raw($this->company, $this->estimate), $renderer->filename($this->estimate), [
                'mime' => 'application/pdf',
            ]);
    }

    private function detailLine(): string
    {
        $values = [
            'no' => $this->estimate->estimate_no,
            'amount' => DocumentNumbers::using($this->company, fn (): string => DocumentNumbers::number($this->estimate->total_cents / 100, 2)).' '.$this->estimate->currencyCode(),
        ];

        return $this->estimate->expires_on === null
            ? __('Estimate :no — :amount.', $values)
            : __('Estimate :no — :amount, valid until :date.', [...$values, 'date' => $this->estimate->expires_on->toDateString()]);
    }
}
