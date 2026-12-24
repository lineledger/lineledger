<?php

namespace App\Services\Posting;

use App\Enums\AccountRole;
use App\Enums\PayrollAccount;
use App\Models\Account;
use App\Models\Company;
use RuntimeException;

/**
 * Resolves the system payroll accounts the pay-run posting recipe needs, by the
 * {@see AccountRole} each one has whatever its code and name. An organization
 * where no account has the role yet falls back to the one with the code of the
 * {@see PayrollAccount}, as before roles, unless that account is another one of
 * the app's. Sibling of {@see ControlAccountResolver}; throws when an account is
 * missing rather than posting to the wrong place.
 */
class PayrollAccountResolver
{
    /** @var array<string, Account> */
    private array $cache = [];

    public function resolve(Company $company, PayrollAccount $account): Account
    {
        $key = $company->id.':'.$account->value;

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $accounts = fn () => Account::withoutGlobalScopes()->where('company_id', $company->id)->whereNull('deleted_at');

        $model = $accounts()->where('system_role', AccountRole::forPayroll($account)->value)->orderBy('id')->first()
            ?? $accounts()->whereNull('system_role')->where('code', $account->code())->first();

        if ($model === null) {
            throw new RuntimeException(
                __('This organization has no “:account” account, which payroll needs. Open the organization under Settings → Organizations and save it to add the missing payroll accounts.', ['account' => $account->accountName()])
            );
        }

        return $this->cache[$key] = $model;
    }
}
