<?php

namespace App\Actions\Companies\Joining;

use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Models\CompanyJoinDomain;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use App\Support\Sso\JoinableCompanies;

/**
 * Let people with the owner's email domain ask to join the organization, or
 * stop letting a domain's people. Only the owner may, and only for the domain
 * of their own verified address: anyone could otherwise put their organization
 * in front of another company's people.
 */
class SaveJoinDomain
{
    public function __construct(private readonly SecurityLogRecorder $recorder) {}

    public function add(Company $company, User $owner): void
    {
        abort_unless($owner->ownsCompany($company), 403);

        $domain = JoinableCompanies::domainOf($owner);
        abort_if($domain === null, 422);

        if (CompanyJoinDomain::query()->createOrFirst(['company_id' => $company->id, 'domain' => $domain])->wasRecentlyCreated) {
            $this->record($company, $owner, $domain, 'added');
        }
    }

    public function remove(Company $company, User $owner, string $domain): void
    {
        abort_unless($owner->ownsCompany($company), 403);

        if (CompanyJoinDomain::query()->where('company_id', $company->id)->where('domain', $domain)->delete() > 0) {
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
