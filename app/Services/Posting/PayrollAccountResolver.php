<?php

namespace App\Services\Posting;

use App\Enums\PayrollAccount;
use App\Models\Account;
use App\Models\Company;
use App\Services\Accounting\PayrollAccountFinder;
use RuntimeException;

/**
 * Resolves the system payroll accounts the pay-run posting recipe needs
 * ({@see PayrollAccountFinder}). Sibling of {@see ControlAccountResolver}; throws
 * when an account is missing rather than posting to the wrong place.
 */
class PayrollAccountResolver
{
    /** @var array<string, Account> */
    private array $cache = [];

    public function __construct(private readonly PayrollAccountFinder $finder) {}

    public function resolve(Company $company, PayrollAccount $account): Account
    {
        $key = $company->id.':'.$account->value;

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $model = $this->finder->own($company)[(int) $account->value] ?? $this->finder->shared($company)[(int) $account->value] ?? null;

        if ($model === null) {
            throw new RuntimeException(__('This organization has no “:account” account, which payroll needs. If you renamed it, change its name back. Otherwise open the organization under Settings → Organizations and save it to add the missing payroll accounts.', ['account' => $account->accountName()]));
        }

        return $this->cache[$key] = $model;
    }
}
