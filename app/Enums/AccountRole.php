<?php

namespace App\Enums;

use App\Models\Account;

/**
 * What the app itself uses a system account for, where the subtype alone can't
 * say: several system accounts share one. Stored on `accounts.system_role`, so
 * the account is found whatever its code and name have been changed to.
 */
enum AccountRole: string
{
    case EmployeeReimbursements = 'employee_reimbursements';

    /** The subtype the account has; fixed on a system account. */
    public function subtype(): AccountSubtype
    {
        return match ($this) {
            self::EmployeeReimbursements => AccountSubtype::CurrentLiability,
        };
    }

    /** The name the account is seeded with. */
    public function seededName(): string
    {
        return match ($this) {
            self::EmployeeReimbursements => 'Employee Reimbursements Payable',
        };
    }

    /**
     * The role a system account with this subtype and name is given: one that is
     * seeded, or one whose owner has named it that.
     */
    public static function named(Account $account): ?self
    {
        foreach (self::cases() as $role) {
            if ($account->getAttribute('subtype') === $role->subtype() && $account->getAttribute('name') === $role->seededName()) {
                return $role;
            }
        }

        return null;
    }
}
