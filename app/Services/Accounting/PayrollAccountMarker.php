<?php

namespace App\Services\Accounting;

use App\Enums\AccountRole;
use App\Enums\PayrollAccount;
use App\Models\Account;
use Illuminate\Support\Facades\DB;

/**
 * Gives an organization's payroll accounts their roles where they have none:
 * until 1.6.0 they were found by their codes, so one that had been renumbered
 * was lost.
 *
 * The account that still has the code comes first, as it is the one payroll has
 * been using; then the only one that still has the name. An account that has the
 * code but was never payroll's (a chart may use 6200 for something else) is not
 * marked.
 */
final class PayrollAccountMarker
{
    /**
     * @return array<int, AccountRole> the accounts given a role: account id => role
     */
    public function mark(int $companyId, bool $dryRun = false): array
    {
        $accounts = Account::query()->withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->whereIn('subtype', array_unique(array_map(fn (PayrollAccount $account): string => $account->subtype()->value, PayrollAccount::cases())))
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'subtype', 'is_system', 'system_role']);

        $free = $accounts->whereNull('system_role')->keyBy('id');
        $held = $accounts->pluck('system_role')->filter()->all();
        $roles = array_filter(
            array_map(AccountRole::forPayroll(...), PayrollAccount::cases()),
            fn (AccountRole $role): bool => ! in_array($role, $held, true),
        );
        $marked = [];

        $give = function (AccountRole $role, ?Account $account) use (&$marked, &$roles, $free): void {
            if ($account !== null) {
                $marked[(int) $account->id] = $role;
                $free->forget($account->id);
                $roles = array_filter($roles, fn (AccountRole $other): bool => $other !== $role);
            }
        };

        foreach ($roles as $role) {
            $give($role, $free->first(fn (Account $account): bool => (string) $account->code === $role->seededCode()
                && $role->fits($account)
                && ($role->isSystem() || $account->name === $role->seededName())));
        }

        foreach ($roles as $role) {
            $named = $free->filter(fn (Account $account): bool => $account->name === $role->seededName() && $role->fits($account));
            $give($role, $named->count() === 1 ? $named->first() : null);
        }

        if (! $dryRun) {
            foreach ($marked as $id => $role) {
                DB::table('accounts')->where('id', $id)->update(['system_role' => $role->value]);
            }
        }

        return $marked;
    }
}
