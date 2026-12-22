<?php

namespace App\Actions\Payroll;

use App\Enums\Country;
use App\Enums\PayrollAccount;
use App\Models\Account;
use App\Models\Company;
use App\Services\Accounting\PayrollAccountFinder;
use App\Support\Defaults\CanadianDefaults;

/**
 * Ensures the system payroll accounts (CPP/EI/Income-Tax/Vacation/Net-Pay-Clearing
 * payables + employer-cost expenses) exist for a company. New Canadian companies
 * get them via {@see CanadianDefaults}; this backfills any
 * that are missing — used by the backfill command and when payroll is enabled on
 * an existing company. Returns the number of accounts created.
 *
 * An account that merely has one of payroll's numbers doesn't count
 * ({@see PayrollAccountFinder}): payroll then gets its own under the next free
 * one, unless pay runs were already posted to it.
 */
final class EnsurePayrollAccounts
{
    public function __construct(private readonly PayrollAccountFinder $finder) {}

    /**
     * @return list<PayrollAccount>
     */
    public function missing(Company $company): array
    {
        if ($company->jurisdiction !== Country::Canada) {
            return [];
        }

        $have = $this->finder->own($company) + $this->finder->shared($company);

        return array_values(array_filter(PayrollAccount::cases(), fn (PayrollAccount $account): bool => ! isset($have[(int) $account->value])));
    }

    public function handle(Company $company): int
    {
        $created = 0;

        foreach ($this->missing($company) as $payrollAccount) {
            $subtype = $payrollAccount->subtype();
            $accounts = fn () => Account::query()->withoutGlobalScopes()->where('company_id', $company->id);

            // One its owner already added under that name becomes payroll's.
            $named = $accounts()->whereNull('deleted_at')
                ->where('subtype', $subtype->value)
                ->where('name', $payrollAccount->accountName())
                ->get();

            if ($named->count() === 1) {
                $named->sole()->forceFill(['is_system' => $payrollAccount->isSystem(), 'is_active' => true])->save();

                continue;
            }

            Account::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                // A deleted account still holds its number.
                'code' => $this->freeCode($payrollAccount, $accounts()->pluck('code')->map(fn ($code): string => (string) $code)->all()),
                'name' => $payrollAccount->accountName(),
                'type' => $subtype->type(),
                'subtype' => $subtype,
                'normal_balance' => $subtype->type()->normalBalance(),
                'is_system' => $payrollAccount->isSystem(),
                'is_active' => true,
            ]);

            $created++;
        }

        return $created;
    }

    /**
     * @param  list<string>  $taken
     */
    private function freeCode(PayrollAccount $account, array $taken): string
    {
        $code = $account->code();

        // The numbers of the other payroll accounts are left for them.
        while (in_array($code, $taken, true) || ($code !== $account->code() && PayrollAccount::tryFrom($code) !== null)) {
            $code = (string) ((int) $code + 1);
        }

        return $code;
    }
}
