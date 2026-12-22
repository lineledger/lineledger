<?php

namespace App\Services\Accounting;

use App\Enums\PayrollAccount;
use App\Models\Account;
use App\Models\Company;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tells which of an organization's accounts are payroll's. The number alone
 * doesn't: a chart may use 6200 for something else, as most of the setup
 * wizard's industry charts do.
 *
 * The account with the number comes first, whatever its name, if the app made it
 * (or, for the deduction accounts that aren't system accounts, if it has the name
 * too); then the only one with the name, which may have another number.
 */
final class PayrollAccountFinder
{
    /**
     * @return array<int, Account> by {@see PayrollAccount} value; missing ones are left out
     */
    public function own(Company $company): array
    {
        return $this->pick($this->accounts($company));
    }

    /**
     * Accounts that aren't payroll's but have the number of a payroll account the
     * organization lacks, and that pay runs were posted to. Payroll goes on using
     * them: moving to a new account by itself would leave what is owed on the old one.
     *
     * @return array<int, Account> by {@see PayrollAccount} value
     */
    public function shared(Company $company): array
    {
        $accounts = $this->accounts($company);
        $own = $this->pick($accounts);
        $ownIds = array_map(fn (Account $account): int => (int) $account->id, $own);

        $candidates = $accounts->filter(fn (Account $account): bool => PayrollAccount::tryFrom((string) $account->code) !== null
            && ! isset($own[(int) $account->code])
            && ! in_array((int) $account->id, $ownIds, true));

        if ($candidates->isEmpty()) {
            return [];
        }

        $used = DB::table('journal_lines as l')
            ->join('pay_runs as r', 'r.journal_entry_id', '=', 'l.journal_entry_id')
            ->where('r.company_id', $company->id)
            ->whereIn('l.account_id', $candidates->modelKeys())
            ->distinct()
            ->pluck('l.account_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $shared = [];

        foreach ($candidates as $account) {
            if (in_array((int) $account->id, $used, true)) {
                $shared[(int) $account->code] = $account;
            }
        }

        return $shared;
    }

    /**
     * @return Collection<int, Account>
     */
    private function accounts(Company $company): Collection
    {
        return Account::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @return array<int, Account>
     */
    private function pick(Collection $accounts): array
    {
        $found = [];
        $taken = [];

        foreach (PayrollAccount::cases() as $payroll) {
            $account = $accounts->first(fn (Account $account): bool => (string) $account->code === $payroll->code()
                && $this->fits($account, $payroll, $taken)
                && ($payroll->isSystem() || $account->name === $payroll->accountName()));

            if ($account !== null) {
                $found[(int) $payroll->value] = $account;
                $taken[] = (int) $account->id;
            }
        }

        foreach (PayrollAccount::cases() as $payroll) {
            if (isset($found[(int) $payroll->value])) {
                continue;
            }

            $named = $accounts->filter(fn (Account $account): bool => $account->name === $payroll->accountName() && $this->fits($account, $payroll, $taken));

            if ($named->count() === 1) {
                $found[(int) $payroll->value] = $named->sole();
                $taken[] = (int) $named->sole()->id;
            }
        }

        return $found;
    }

    /**
     * @param  list<int>  $taken  ids of accounts that already are another payroll account
     */
    private function fits(Account $account, PayrollAccount $payroll, array $taken): bool
    {
        return ! in_array((int) $account->id, $taken, true)
            && $account->getAttribute('subtype') === $payroll->subtype()
            && (! $payroll->isSystem() || $account->is_system);
    }
}
