<?php

namespace App\Actions\Companies\Joining;

use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Models\CompanyJoinDomain;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use App\Support\Mail\EmailDomain;
use App\Support\Mail\PublicMailDomains;
use App\Support\Sso\JoinableCompanies;
use Illuminate\Validation\ValidationException;

/**
 * Let people with the owner's email domain ask to join the organization, or
 * stop letting a domain's people. Only the owner may, and only for the domain
 * of their own verified address: anyone could otherwise put their organization
 * in front of another company's people. A domain where anyone can get an
 * address is nobody's own, so it is refused.
 */
class SaveJoinDomain
{
    public function __construct(private readonly SecurityLogRecorder $recorder) {}

    /**
     * @throws ValidationException when anyone can get an address at the domain
     */
    public function add(Company $company, User $owner): void
    {
        abort_unless($owner->ownsCompany($company), 403);

        $domain = JoinableCompanies::domainOf($owner);
        abort_if($domain === null, 422);

        if (PublicMailDomains::includes($domain)) {
            throw ValidationException::withMessages(['domain' => [PublicMailDomains::refusal($domain)]]);
        }

        $saved = CompanyJoinDomain::query()->where('company_id', $company->id)->get()
            ->contains(fn (CompanyJoinDomain $accepted): bool => EmailDomain::normalize($accepted->domain) === $domain);

        if ($saved) {
            return;
        }

        if (CompanyJoinDomain::query()->createOrFirst(['company_id' => $company->id, 'domain' => $domain])->wasRecentlyCreated) {
            $this->record($company, $owner, $domain, 'added');
        }
    }

    public function remove(Company $company, User $owner, string $domain): void
    {
        abort_unless($owner->ownsCompany($company), 403);

        // Compared here: MySQL would also find one that differs by an accent.
        $saved = CompanyJoinDomain::query()->where('company_id', $company->id)->get()->firstWhere('domain', $domain);

        if ($saved?->delete()) {
            $this->record($company, $owner, $domain, 'removed');
        }
    }

    private function record(Company $company, User $owner, string $domain, string $action): void
    {
        $this->recorder->record(SecurityEvent::CompanyJoinDomainChanged, $owner, metadata: [
            'company_id' => $company->id,
            'domain' => $domain,
            'action' => $action,
        ], company: $company);
    }
}
