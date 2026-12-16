<?php

namespace App\Notifications\Sales;

use App\Enums\EstimateResponse;
use App\Models\Company;
use App\Models\EstimateEmail;
use App\Support\DocumentNumbers;
use App\Support\Http\CanonicalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells staff that a customer accepted or rejected an estimate through the
 * link it was emailed with.
 */
class EstimateAnsweredNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public EstimateEmail $email,
        public Company $company,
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
        $estimate = $this->email->estimate;
        $accepted = $this->email->response === EstimateResponse::Accepted;

        $values = [
            'no' => $estimate->estimate_no,
            'customer' => $estimate->contact->display_name,
            'company' => $this->company->name,
            'name' => $this->email->responder_name,
            'amount' => DocumentNumbers::using($this->company, fn (): string => DocumentNumbers::number((int) $this->email->response_total_cents / 100, 2)).' '.$this->company->currency_code,
        ];

        return (new MailMessage)
            ->subject($accepted
                ? __('Estimate :no accepted by :customer — :company', $values)
                : __('Estimate :no rejected by :customer — :company', $values))
            ->line($accepted
                ? __(':name accepted estimate :no for :customer, :amount.', $values)
                : __(':name rejected estimate :no for :customer, :amount.', $values))
            ->when(filled($this->email->response_note), fn (MailMessage $mail) => $mail->line(__('Note: ":note"', ['note' => $this->email->response_note])))
            ->action(__('Open the estimate'), CanonicalUrl::route('estimates.show', ['company' => $this->company, 'estimate' => $estimate->id]));
    }
}
