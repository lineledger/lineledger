<?php

namespace App\Actions\Sales;

use App\Actions\Portal\IssuePortalLoginToken;
use App\Enums\SensitiveFeature;
use App\Exceptions\Security\TwoFactorRequiredException;
use App\Models\Company;
use App\Models\Invoice;
use App\Notifications\Sales\InvoiceSharedNotification;
use App\Support\Mail\Recipients;
use App\Support\Security\SensitiveFeatureGate;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;

/**
 * Emails an invoice to a customer: mints a one-click magic link that deep-links to
 * the invoice in the portal, then sends it (with the PDF) to the confirmed address.
 * An organization that emails the PDF only (Settings → Invoices) gets no link, and
 * none is minted.
 * The recipient address and message are passed in from the send modal — the From
 * identity comes from the company's invoice settings.
 *
 * Automated callers (recurring "post and email" schedules) are gated on the
 * customer's `invoice_emails_enabled` consent. A human clicking Send passes
 * $bypassOptIn, because that click is the explicit act the flag stands in for.
 */
final class SendInvoiceToCustomer
{
    public function __construct(
        protected IssuePortalLoginToken $tokens,
        protected SensitiveFeatureGate $gate,
    ) {}

    /**
     * @param  list<string>  $to  Primary recipients — each gets the magic link.
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     * @param  bool  $bypassOptIn  Set only on human-initiated sends.
     * @return bool Whether the invoice was sent (false when the customer has not
     *              opted in to invoice emails).
     *
     * @throws TwoFactorRequiredException when the installation keeps customer
     *                                    email behind two-factor authentication and it isn't on
     */
    public function handle(Company $company, Invoice $invoice, array $to, string $message, array $cc = [], array $bcc = [], bool $bypassOptIn = false): bool
    {
        // Whoever is signed in (nobody in a queued job, where only the owner counts).
        $this->gate->ensure(SensitiveFeature::CustomerEmail, $company, Auth::user());

        Recipients::ensureWithinLimit('recipients', $to, $cc, $bcc);

        $contact = $invoice->contact;

        // Gate before minting a portal token, so a suppressed send costs nothing.
        if (! $bypassOptIn && ! $contact?->invoice_emails_enabled) {
            return false;
        }

        $settings = $company->invoiceSettingsOrNew();

        $payUrl = $settings->email_include_link
            ? $this->tokens->handle($company, $contact, route('portal.invoices.show', [
                'company' => $company->slug,
                'invoice' => $invoice->id,
            ], absolute: false))
            : null;

        Notification::route('mail', $to)->notify(new InvoiceSharedNotification(
            invoice: $invoice,
            company: $company,
            payUrl: $payUrl,
            message: $message,
            replyToAddress: $settings->email_from_address,
            senderName: $settings->email_from_name,
            cc: $cc,
            bcc: $bcc,
        ));

        return true;
    }
}
