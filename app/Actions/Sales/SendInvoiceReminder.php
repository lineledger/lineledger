<?php

namespace App\Actions\Sales;

use App\Actions\Portal\IssuePortalLoginToken;
use App\Enums\SensitiveFeature;
use App\Exceptions\Security\TwoFactorRequiredException;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceReminderLog;
use App\Models\ReminderTier;
use App\Notifications\Sales\InvoiceReminderNotification;
use App\Services\Sales\CustomerAmountDue;
use App\Support\Mail\Recipients;
use App\Support\Security\SensitiveFeatureGate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;

/**
 * Emails one payment reminder for an invoice at a given tier and records it, so
 * the same tier never fires twice for the same invoice. Shared by the scheduled
 * dunning run and the Reminders worklist's "Send now" button, so both honour the
 * same safety checks and logging.
 *
 * The scheduled run is gated on the customer's `reminder_emails_enabled` consent.
 * "Send now" passes $bypassOptIn — a human chasing one invoice is the explicit act
 * the flag stands in for, and it leaves the customer's setting untouched.
 */
final class SendInvoiceReminder
{
    public function __construct(
        protected IssuePortalLoginToken $tokens,
        protected SensitiveFeatureGate $gate,
        protected CustomerAmountDue $amountDue,
    ) {}

    /**
     * @param  bool  $bypassOptIn  Set only on human-initiated sends.
     * @return bool Whether a reminder was sent (false when skipped — no email, the
     *              customer has not opted in, their credit on account covers the
     *              invoice, or this tier was already logged).
     *
     * @throws TwoFactorRequiredException when the installation keeps customer
     *                                    email behind two-factor authentication and it isn't on
     */
    public function handle(Company $company, Invoice $invoice, ReminderTier $tier, bool $bypassOptIn = false): bool
    {
        // Before the tier is claimed, so a refused reminder can go out later.
        // Whoever is signed in (nobody in the scheduled run, which checks first).
        $this->gate->ensure(SensitiveFeature::CustomerEmail, $company, Auth::user());

        $contact = $invoice->contact;
        $email = $contact?->email;

        // Order matters: the email guards short-circuit before the contact is
        // dereferenced, so a contactless invoice can never reach the opt-in check.
        if ($email === null || $email === '' || ! $invoice->reminders_enabled) {
            return false;
        }

        // Edited to 0.00 since it was listed: there is nothing to ask for.
        if ((int) $invoice->total_cents === 0) {
            return false;
        }

        if (! $bypassOptIn && ! $contact->reminder_emails_enabled) {
            return false;
        }

        // Never ask for what the customer's credit already covers. Checked before
        // the tier is claimed, so it can still go out if the credit is used up.
        $amountDue = $this->amountDue->byInvoice($company, [(int) $contact->id])[$invoice->id] ?? 0;

        if ($amountDue <= 0) {
            return false;
        }

        // The unique (invoice_id, tier_id) index is the hard idempotency guard;
        // claim the log first so a retry or a racing worker can't double-send.
        $log = InvoiceReminderLog::query()->firstOrCreate(
            ['invoice_id' => $invoice->id, 'reminder_tier_id' => $tier->id],
            ['company_id' => $company->id, 'sent_to' => $email, 'sent_at' => Carbon::now()],
        );

        if (! $log->wasRecentlyCreated) {
            return false;
        }

        $settings = $company->invoiceSettingsOrNew();

        // No link when the organization emails the PDF only (Settings → Invoices).
        $payUrl = $settings->email_include_link
            ? $this->tokens->handle($company, $contact, route('portal.invoices.show', [
                'company' => $company->slug,
                'invoice' => $invoice->id,
            ], absolute: false))
            : null;

        // No sender to fall back on: a scheduled reminder has nobody behind it.
        $cc = $settings->email_cc_self
            ? Recipients::withCopiesTo($company->businessEmailsFor(null), [], [$email])
            : [];

        $reminder = new InvoiceReminderNotification(
            invoice: $invoice,
            company: $company,
            payUrl: $payUrl,
            subject: $tier->renderSubject($invoice, $amountDue),
            body: $tier->renderBody($invoice, $amountDue),
            replyToAddress: $settings->email_from_address,
            senderName: $settings->email_from_name,
            cc: $cc,
        );
        $reminder->reminderLogId = (int) $log->id;
        $reminder->amountDueCents = $amountDue;

        Notification::route('mail', [$email])->notify($reminder);

        return true;
    }
}
