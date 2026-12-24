<?php

namespace App\Actions\Payroll;

use App\Actions\Accounting\EnsureRoleAccount;
use App\Enums\AccountRole;
use App\Enums\Country;
use App\Enums\PayrollAccount;
use App\Models\Account;
use App\Models\Company;
use App\Services\Accounting\PayrollAccountMarker;
use App\Services\Posting\PayrollAccountResolver;
use App\Support\Defaults\CanadianDefaults;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Ensures the system payroll accounts (CPP/EI/Income-Tax/Vacation/Net-Pay-Clearing
 * payables + employer-cost expenses) exist for a company. New Canadian companies
 * get them via {@see CanadianDefaults}; this backfills any
 * that are missing — used by the backfill command and when payroll is enabled on
 * an existing company. Returns the number of accounts created.
 *
 * An account that merely has one of payroll's codes doesn't count: a chart may use
 * 6200 for something else, and payroll then gets its own account under another
 * code. The exception is one that pay runs were already posted to: payroll keeps
 * using it ({@see PayrollAccountResolver}), because moving on to a new account by
 * itself would leave what is owed on the old one.
 */
final class EnsurePayrollAccounts
{
    public function __construct(
        private readonly PayrollAccountMarker $marker,
        private readonly EnsureRoleAccount $ensure,
    ) {}

    public function handle(Company $company): int
    {
        if ($company->jurisdiction !== Country::Canada) {
            return 0;
        }

        $this->marker->mark((int) $company->id);

        return count(array_filter(
            $this->missing($company),
            fn (AccountRole $role): bool => $this->ensure->handle($company, $role),
        ));
    }

    /**
     * The roles no account has, leaving out those whose account is shared().
     *
     * @param  array<int, AccountRole>  $marked  roles to count as held, for a dry run
     * @return list<AccountRole>
     */
    public function missing(Company $company, array $marked = []): array
    {
        $held = [
            ...Account::query()->withoutGlobalScopes()->where('company_id', $company->id)
                ->whereNull('deleted_at')->whereNotNull('system_role')->pluck('system_role')->all(),
            ...array_values($marked),
        ];
        $shared = $this->shared($company, $marked);

        return array_values(array_filter(
            array_map(AccountRole::forPayroll(...), PayrollAccount::cases()),
            fn (AccountRole $role): bool => ! in_array($role, $held, true) && ! $shared->has($role->seededCode()),
        ));
    }

    /**
     * Accounts without a payroll role that have a payroll code and that pay runs
     * were posted to.
     *
     * @param  array<int, AccountRole>  $marked  as missing()
     * @return Collection<string, Account> by code
     */
    public function shared(Company $company, array $marked = []): Collection
    {
        $accounts = Account::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereNull('system_role')
            ->whereNotIn('id', array_keys($marked))
            ->whereIn('code', array_map(fn (PayrollAccount $account): string => $account->code(), PayrollAccount::cases()))
            ->get();

        $used = DB::table('journal_lines as l')
            ->join('pay_runs as r', 'r.journal_entry_id', '=', 'l.journal_entry_id')
            ->where('r.company_id', $company->id)
            ->whereIn('l.account_id', $accounts->modelKeys())
            ->distinct()
            ->pluck('l.account_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return $accounts
            ->filter(fn (Account $account): bool => in_array((int) $account->id, $used, true))
            ->keyBy(fn (Account $account): string => (string) $account->code);
    }
}
