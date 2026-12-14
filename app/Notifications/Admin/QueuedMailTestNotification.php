<?php

namespace App\Notifications\Admin;

use App\Support\Mail\CustomerMailSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The second test on /admin/mail. The first sends in the request, so it proves
 * only the SMTP settings. This one takes the way an invoice does: it waits in
 * the queue for a worker and goes out From {@see CustomerMailSender}. When it
 * arrives, invoices and statements can too; when it doesn't, /admin/mail shows
 * whether the job is stuck or failed.
 */
class QueuedMailTestNotification extends Notification implements ShouldQueue
{
    use Queueable;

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
            ->subject(__('LineLedger test email (sent through the queue)'))
            ->from(CustomerMailSender::fromAddress(), (string) config('mail.from.name'))
            ->line(__('This test message went through the queue worker and was sent from the address invoices and statements use. If you can read it, invoice emails work too.'));
    }
}
