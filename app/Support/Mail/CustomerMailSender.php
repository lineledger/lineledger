<?php

namespace App\Support\Mail;

/**
 * The From address of mail sent in a company's name: invoices, statements,
 * reminders, report emails and portal messages. The company shows through the
 * display name and Reply-To; the address itself must be one the mail provider
 * lets this installation send as.
 *
 * That is the configured `mail.from.address`, the same address the /admin/mail
 * test sends from, unless the operator names a no-reply address in
 * MAIL_NO_REPLY_ADDRESS. An SMTP login usually owns a single mailbox, so a made-up
 * no-reply@ on the same domain was refused or silently dropped by providers that
 * accepted the test email.
 */
final class CustomerMailSender
{
    public static function fromAddress(): string
    {
        $noReply = config('mail.no_reply_address');

        if (is_string($noReply) && trim($noReply) !== '') {
            return trim($noReply);
        }

        return (string) config('mail.from.address');
    }
}
