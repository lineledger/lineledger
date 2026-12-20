<?php

namespace App\Notifications\Sales;

use App\Contracts\CustomerFacingNotification;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\Reporting\InvoicePdfRenderer;
use App\Support\DocumentNumbers;
use App\Support\Locales;
use App\Support\Mail\CustomerMailSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Emails an invoice to a customer with a one-click "View & pay" magic link and
 * the invoice PDF attached. Sent from the installation's address
 * ({@see CustomerMailSender}) but shown under the company's name, with Reply-To pointed at the company
 * so customer replies reach them. The message body is editable per send. The PDF
 * is rendered at delivery time so the queued job stays small.
 *
 * Without a $payUrl the email carries the PDF and no links at all.
 */
class InvoiceSharedNotification extends Notification implements CustomerFacingNotification, ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     */
    public function __construct(
        public Invoice $invoice,
        public Company $company,
        public ?string $payUrl,
        public string $message,
        public ?string $replyToAddress = null,
        public ?string $senderName = null,
        public array $cc = [],
        public array $bcc = [],
    ) {
        // Route-notified (a bare address), so there's no notifiable preference:
        // pin the document language here so Laravel renders the whole message in it.
        $this->locale = Locales::forDocument($invoice->contact, $company);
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
        return $this->buildMail();
    }

    private function buildMail(): MailMessage
    {
        $companyName = $this->company->brand_name ?: $this->company->name;
        $senderName = $this->senderName ?: $companyName;
        $amount = DocumentNumbers::using($this->company, fn (): string => DocumentNumbers::number($this->invoice->total_cents / 100, 2)).' '.$this->company->currencyCodeFor($this->invoice->currency_code);
        $renderer = app(InvoicePdfRenderer::class);
        $nothingToPay = (int) $this->invoice->total_cents === 0;

        // We can't send *as* the company's own address (that domain isn't one
        // this installation may send for), so the From is the installation's
        // own address — the configured one, or MAIL_NO_REPLY_ADDRESS where the
        // provider verifies a whole domain — and the company is surfaced
        // through the display name and Reply-To instead.
        $fromAddress = CustomerMailSender::fromAddress();

        $mail = (new MailMessage)
            ->subject(__('Invoice :no from :company', ['no' => $this->invoice->invoice_no, 'company' => $companyName]))
            ->from($fromAddress, $senderName);

        if ($this->replyToAddress !== null) {
            $mail->replyTo($this->replyToAddress, $senderName);
        }

        if ($this->cc !== []) {
            $mail->cc($this->cc);
        }

        if ($this->bcc !== []) {
            $mail->bcc($this->bcc);
        }

        // Custom markdown view so the email reads as the company's, not the
        // platform's: no "LineLedger" header, no "Regards, LineLedger" sign-off.
        return $mail
            ->markdown('emails.invoice-shared', [
                'companyName' => $companyName,
                'companyLogo' => $this->company->emailLogo(),
                'introMessage' => $this->message,
                'detailLine' => $nothingToPay
                    ? __('Invoice :no — :amount. There is nothing to pay.', ['no' => $this->invoice->invoice_no, 'amount' => $amount])
                    : __('Invoice :no — :amount, due :due.', [
                        'no' => $this->invoice->invoice_no,
                        'amount' => $amount,
                        'due' => $this->invoice->due_date?->toDateString() ?? __('on receipt'),
                    ]),
                'actionUrl' => $this->payUrl,
                'actionLabel' => $nothingToPay ? __('View invoice') : __('View & pay invoice'),
            ])
            ->attachData($renderer->raw($this->company, $this->invoice), $renderer->filename($this->invoice), [
                'mime' => 'application/pdf',
            ]);
    }
}
