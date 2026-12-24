<?php

namespace App\Support\Sso;

use App\Models\Company;
use App\Models\CompanyJoinDomain;
use App\Models\User;
use App\Support\Mail\EmailDomain;
use App\Support\Mail\PublicMailDomains;
use Illuminate\Support\Collection;

/**
 * Which organizations someone may ask to join: those that accept the domain of
 * their email address. Only for people the installation's identity provider
 * vouches for, with a verified address, because the answer names organizations
 * to somebody who belongs to none of them. A domain where anyone can get an
 * address ({@see PublicMailDomains}) counts for nothing, even one saved earlier.
 */
final class JoinableCompanies
{
    /**
     * Those the person doesn't already belong to, by name.
     *
     * @return Collection<int, Company>
     */
    public static function for(User $user): Collection
    {
        $domain = self::domainOf($user);

        if ($domain === null || $user->isDisabled() || SsoSettings::identityOf($user) === null) {
            return new Collection;
        }

        return Company::query()
            ->whereIn('id', self::companyIdsAccepting($domain))
            ->whereNotIn('id', $user->companies()->pluck('companies.id'))
            ->orderBy('name')
            ->get()
            ->toBase();
    }

    /**
     * Whether an organization takes requests from the person's address, as both
     * stand now.
     */
    public static function accepts(Company $company, User $user): bool
    {
        $domain = self::domainOf($user);

        return $domain !== null && self::companyIdsAccepting($domain)->contains((int) $company->id);
    }

    /**
     * The organizations that accept exactly this domain. The query may find
     * more: MySQL compares without regard to accents, so each is compared here.
     *
     * @return Collection<int, int>
     */
    private static function companyIdsAccepting(string $domain): Collection
    {
        if (PublicMailDomains::includes($domain)) {
            return new Collection;
        }

        return CompanyJoinDomain::query()
            ->whereIn('domain', EmailDomain::spellings($domain))
            ->get()
            ->toBase()
            ->filter(fn (CompanyJoinDomain $accepted): bool => EmailDomain::normalize($accepted->domain) === $domain)
            ->map(fn (CompanyJoinDomain $accepted): int => (int) $accepted->company_id)
            ->values();
    }

    /**
     * The domain of the person's verified address, normalized
     * ({@see EmailDomain}), or null.
     */
    public static function domainOf(User $user): ?string
    {
        return $user->hasVerifiedEmail() ? EmailDomain::of((string) $user->email) : null;
    }
}
