<?php

namespace App\Actions\Payroll;

use App\Enums\SensitiveFeature;
use App\Exceptions\Security\TwoFactorRequiredException;
use App\Models\Company;
use App\Models\Contact;
use App\Models\PayRun;
use App\Models\PayRunLine;
use App\Notifications\Payroll\PayStatementNotification;
use App\Support\Security\SensitiveFeatureGate;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Emails employees their own pay statement for a posted pay run: one message
 * each, only ever to the address on that employee's record. What it carries, the
 * PDF, a link to the employee portal or both, is the organization's choice
 * (Settings → Payroll).
 */
final class EmailPayStatements
{
    public function __construct(private readonly SensitiveFeatureGate $gate) {}

    /**
     * @param  list<int>  $lineIds  Pay run lines to email. Another run's are ignored.
     * @return int How many statements were queued.
     *
     * @throws TwoFactorRequiredException when the installation keeps customer
     *                                    email behind two-factor authentication and it isn't on
     * @throws ValidationException when the run isn't posted, or a chosen employee can't be emailed
     */
    public function handle(Company $company, PayRun $payRun, array $lineIds): int
    {
        $this->gate->ensure(SensitiveFeature::CustomerEmail, $company, Auth::user());

        if (! $payRun->fresh()?->isPosted()) {
            throw ValidationException::withMessages(['emailLineIds' => __('Post the pay run before emailing its pay statements.')]);
        }

        $lines = $payRun->lines()->whereKey($lineIds)->with('contact.payrollProfile')->get();

        // Check everyone first, so a refusal sends nothing.
        foreach ($lines as $line) {
            if (($problem = $this->problemWith($company, $line)) !== null) {
                throw ValidationException::withMessages(['emailLineIds' => $line->contact->display_name.': '.$problem]);
            }
        }

        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['emailLineIds' => __('Choose at least one employee.')]);
        }

        $contents = $company->payStatementEmailContents();

        foreach ($lines as $line) {
            $line->contact->notify(new PayStatementNotification(
                $line,
                $company,
                attachPdf: $contents['pdf'],
                includeLink: $contents['link'] && $this->canUsePortal($line),
            ));

            $line->update(['statement_emailed_at' => now(), 'statement_emailed_to' => $line->contact->email]);
        }

        return $lines->count();
    }

    /**
     * Why this employee can't be emailed their statement, or null when they can.
     */
    public function problemWith(Company $company, PayRunLine $line): ?string
    {
        return match (true) {
            ! filter_var(trim((string) $line->contact->email), FILTER_VALIDATE_EMAIL) => __('No email address on file'),
            ! $company->payStatementEmailContents()['pdf'] && ! $this->canUsePortal($line) => __('Can’t sign in to the employee portal, and the PDF isn’t attached'),
            default => null,
        };
    }

    /**
     * Whether the employee could sign in to the portal ({@see Contact::scopeEmployeePortalEligible()}).
     * Someone who has left still gets their last statement, without a dead link.
     */
    private function canUsePortal(PayRunLine $line): bool
    {
        return $line->contact->is_employee && $line->contact->is_active && (bool) $line->contact->payrollProfile?->is_active;
    }
}
