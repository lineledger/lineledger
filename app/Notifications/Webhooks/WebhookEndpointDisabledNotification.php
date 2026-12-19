<?php

namespace App\Notifications\Webhooks;

use App\Models\Company;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookSender;
use App\Support\Http\CanonicalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the person who set a webhook endpoint up, and the organization's
 * owners, that it was switched off after failing for too long
 * ({@see WebhookSender}). Sent once, when it is switched off.
 *
 * It carries what it says rather than the endpoint itself, so the email still
 * goes out, and says what happened, if the endpoint is changed or deleted
 * before the queue gets to it. The address is named by its host only: the rest
 * of a webhook URL often carries a token.
 */
class WebhookEndpointDisabledNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public string $host;

    public ?string $description;

    public int $failures;

    /** When the run of failures began, as text (UTC). */
    public ?string $failingSince;

    public ?string $lastError;

    public function __construct(WebhookEndpoint $endpoint, public Company $company)
    {
        $this->host = (string) (parse_url($endpoint->url, PHP_URL_HOST) ?: $endpoint->url);
        $this->description = $endpoint->description;
        $this->failures = $endpoint->consecutive_failures;
        $this->failingSince = $endpoint->failing_since?->copy()->utc()->format('Y-m-d H:i').' UTC';
        $this->lastError = $endpoint->last_failure_reason;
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
        $mail = (new MailMessage)
            ->subject(__('Webhook switched off: :host — :company', ['host' => $this->host, 'company' => $this->company->name]))
            ->greeting(__('A webhook was switched off'))
            ->line(__(':company has stopped sending events to :host. Every attempt since :since has failed, :count in a row, so the endpoint was switched off.', [
                'company' => $this->company->name,
                'host' => $this->host,
                'since' => $this->failingSince ?? '—',
                'count' => $this->failures,
            ]));

        if ($this->description !== null && $this->description !== '') {
            $mail->line(__('Endpoint: :description', ['description' => $this->description]));
        }

        if ($this->lastError !== null && $this->lastError !== '') {
            $mail->line(__('Last error: :error', ['error' => $this->lastError]));
        }

        return $mail
            ->line(__('Nothing more is sent to it until someone turns it back on. Changes made in the meantime are not sent later, so the receiving system should catch up through the API once it is working again.'))
            ->action(__('Open webhooks'), CanonicalUrl::route('settings.webhooks', ['company' => $this->company->slug]));
    }
}
