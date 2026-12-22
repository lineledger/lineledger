<?php

namespace App\Actions\Accounting;

use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\Company;

/**
 * Makes sure an organization has the account the app needs for a role. An
 * account of the same type its owner already named that is taken over; otherwise
 * it is created, under the code it is seeded with or, when another account has
 * that one, the next free code after it.
 */
final class EnsureRoleAccount
{
    /**
     * @return bool whether an account was created
     */
    public function handle(Company $company, AccountRole $role): bool
    {
        $accounts = fn () => Account::query()->withoutGlobalScopes()->where('company_id', $company->id);

        if ($accounts()->whereNull('deleted_at')->where('system_role', $role->value)->exists()) {
            return false;
        }

        $named = $accounts()
            ->whereNull('deleted_at')
            ->whereNull('system_role')
            ->where('subtype', $role->subtype()->value)
            ->where('name', $role->seededName())
            ->get();

        if ($named->count() === 1) {
            $named->sole()->forceFill(['is_system' => $role->isSystem(), 'system_role' => $role, 'is_active' => true])->save();

            return false;
        }

        // A deleted account still holds its code.
        $taken = $accounts()->pluck('code')->map(fn ($code): string => (string) $code)->all();
        $subtype = $role->subtype();

        Account::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'code' => $this->freeCode($role, $taken),
            'name' => $role->seededName(),
            'type' => $subtype->type(),
            'subtype' => $subtype,
            'normal_balance' => $subtype->type()->normalBalance(),
            'is_system' => $role->isSystem(),
            'system_role' => $role,
            'is_active' => true,
        ]);

        return true;
    }

    /**
     * @param  list<string>  $taken
     */
    private function freeCode(AccountRole $role, array $taken): string
    {
        $code = $role->seededCode();

        if (! in_array($code, $taken, true)) {
            return $code;
        }

        // The codes other roles are seeded with are left for them.
        $reserved = array_map(fn (AccountRole $other): string => $other->seededCode(), AccountRole::cases());

        do {
            $code = (string) ((int) $code + 1);
        } while (in_array($code, $taken, true) || in_array($code, $reserved, true));

        return $code;
    }
}
