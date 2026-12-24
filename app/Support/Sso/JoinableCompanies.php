<?php

namespace App\Support\Sso;

use App\Models\Company;
use App\Models\CompanyJoinDomain;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Which organizations someone may ask to join: those that accept the domain of
 * their email address. Only for people the installation's identity provider
 * vouches for, with a verified address, because the answer names organizations
 * to somebody who belongs to none of them.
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
            ->whereIn('id', CompanyJoinDomain::query()->where('domain', $domain)->pluck('company_id'))
            ->whereNotIn('id', $user->companies()->pluck('companies.id'))
            ->orderBy('name')
            ->get()
            ->toBase();
    }

    /**
     * The domain of the person's verified address, lower-cased, or null.
     */
    public static function domainOf(User $user): ?string
    {
        if (! $user->hasVerifiedEmail()) {
            return null;
        }

        $domain = Str::lower(Str::afterLast((string) $user->email, '@'));

        return $domain !== '' ? $domain : null;
    }
}
