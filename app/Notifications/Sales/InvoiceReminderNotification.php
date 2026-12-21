<?php

namespace App\Notifications\Sales;

use App\Contracts\CustomerFacingNotification;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceReminderLog;
use App\Services\Reporting\InvoicePdfRenderer;
use App\Support\DocumentNumbers;
use App\Support\Locales;
use App\Support\Mail\CustomerMailSender;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An automated payment reminder for an outstanding invoice, with the tier's
 * subject/body and a one-click "view & pay" magic link plus the PDF. Mirrors
 * {@see InvoiceSharedNotification}'s company-branded delivery (installation
 * From, company Reply-To) so reminders read as the company's own.
 */
class InvoiceReminderNotification extends Notification implements CustomerFacingNotification, ShouldQueue
{
    use Queueable;

    /**
     * The log row that stops this tier going out twice. Not a constructor
     * property: one queued before it existed must still unserialize.
     */
    public ?int $reminderLogId = null;

    /**
     * What the customer is asked for, in the invoice's currency: its balance
     * less their credit on account. Null on a reminder queued before this was
     * kept: the invoice's balance then. Not a constructor property, as above.
     */
    public ?int $amountDueCents = null;

    /**
     * @param  list<string>  $cc
     */
    public function __construct(
        public Invoice $invoice,
        public Company $company,
        public ?string $payUrl,
        public string $subject,
        public string $body,
        public ?string $replyToAddress = null,
        public ?string $senderName = null,
        public array $cc = [],
    ) {
        // Route-notified (a bare address), so there's no notifiable preference:
        // pin the document language here so Laravel renders the whole message in it.
        $this->locale = Locales::forDocument($invoice->contact, $company);
    }

    /**
     * The reminder was cancelled before it was sent (a mail limit): give the
     * tier back, so the next run sends it.
     */
    public function releaseClaim(): void
    {
        if ($this->reminderLogId !== null) {
            InvoiceReminderLog::withoutGlobalScopes()->whereKey($this->reminderLogId)->delete();
        }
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
        $amountDue = $this->amountDueCents ?? $this->invoice->balanceCents();
        $amount = DocumentNumbers::using($this->company, fn (): string => DocumentNumbers::number($amountDue / 100, 2)).' '.$this->company->currencyCodeFor($this->invoice->currency_code);
        $detail = [
            'no' => $this->invoice->invoice_no,
            'amount' => $amount,
            'due' => $this->invoice->due_date
                ? CarbonImmutable::parse($this->invoice->due_date)->toDateString()
                : __('on receipt'),
        ];
        $renderer = app(InvoicePdfRenderer::class);

        $fromAddress = CustomerMailSender::fromAddress();

        $mail = (new MailMessage)
            ->subject($this->subject)
            ->from($fromAddress, $senderName);

        if ($this->replyToAddress !== null) {
            $mail->replyTo($this->replyToAddress, $senderName);
        }

        if ($this->cc !== []) {
            $mail->cc($this->cc);
        }

        return $mail
            ->markdown('emails.invoice-shared', [
                'companyName' => $companyName,
                'companyLogo' => $this->company->emailLogo(),
                'introMessage' => $this->body,
                'detailLine' => $amountDue < $this->invoice->balanceCents()
                    ? __('Invoice :no — :amount outstanding after the credit on your account, due :due.', $detail)
                    : __('Invoice :no — :amount outstanding, due :due.', $detail),
                'actionUrl' => $this->payUrl,
            ])
            ->attachData($renderer->raw($this->company, $this->invoice), $renderer->filename($this->invoice), [
                'mime' => 'application/pdf',
            ]);
    }
}
