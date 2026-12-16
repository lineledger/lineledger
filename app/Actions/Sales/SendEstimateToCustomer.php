<?php

namespace App\Actions\Sales;

use App\Enums\SensitiveFeature;
use App\Exceptions\Security\TwoFactorRequiredException;
use App\Models\Company;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\User;
use App\Notifications\Sales\EstimateSharedNotification;
use App\Support\Http\CanonicalUrl;
use App\Support\Mail\Recipients;
use App\Support\Security\SensitiveFeatureGate;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Emails an estimate to a customer with the PDF attached and a link to a page
 * where they can accept or reject it, and records the send on the estimate.
 * The recipients, subject and message come from the send dialog; the From
 * identity comes from the company's invoice settings.
 *
 * Every send is a human clicking Send, so there is no opt-in gate (as with
 * {@see SendCustomerStatement}).
 */
final class SendEstimateToCustomer
{
    public function __construct(protected SensitiveFeatureGate $gate) {}

    /**
     * @param  list<string>  $to
     * @param  list<string>  $cc
     * @param  list<string>  $bcc
     *
     * @throws TwoFactorRequiredException when the installation keeps customer
     *                                    email behind two-factor authentication and it isn't on
     */
    public function handle(Company $company, Estimate $estimate, array $to, string $subject, string $message, array $cc = [], array $bcc = []): EstimateEmail
    {
        $user = Auth::user();

        $this->gate->ensure(SensitiveFeature::CustomerEmail, $company, $user);

        Recipients::ensureWithinLimit('recipients', $to, $cc, $bcc);

        $token = Str::random(48);
        $settings = $company->invoiceSettingsOrNew();

        // Together, so an email that couldn't be queued leaves no record of a send.
        return DB::transaction(function () use ($company, $estimate, $to, $subject, $message, $cc, $bcc, $user, $token, $settings): EstimateEmail {
            $email = EstimateEmail::create([
                'company_id' => $company->id,
                'estimate_id' => $estimate->id,
                'user_id' => $user instanceof User ? $user->id : null,
                'sent_to' => implode(', ', $to),
                'cc' => $cc === [] ? null : implode(', ', $cc),
                'bcc' => $bcc === [] ? null : implode(', ', $bcc),
                'subject' => $subject,
                'token_hash' => EstimateEmail::hashToken($token),
            ]);

            Notification::route('mail', $to)->notify(new EstimateSharedNotification(
                estimate: $estimate,
                company: $company,
                viewUrl: CanonicalUrl::route('portal.estimates.show', ['company' => $company->slug, 'token' => $token]),
                subject: $subject,
                message: $message,
                replyToAddress: $settings->email_from_address,
                senderName: $settings->email_from_name,
                cc: $cc,
                bcc: $bcc,
            ));

            return $email;
        });
    }
}
