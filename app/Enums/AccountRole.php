<?php

namespace App\Enums;

use App\Models\Account;

/**
 * What the app itself uses an account for, where the subtype alone can't say:
 * several share one. Stored on `accounts.system_role`, so the account is found
 * whatever its code and name have been changed to, and an account that only has
 * a code the app once seeded is never taken for it.
 */
enum AccountRole: string
{
    case EmployeeReimbursements = 'employee_reimbursements';

    // One for each PayrollAccount, named after it.
    case PayrollWagesExpense = 'payroll_wages_expense';
    case PayrollEmployerCppExpense = 'payroll_employer_cpp_expense';
    case PayrollEmployerEiExpense = 'payroll_employer_ei_expense';
    case PayrollEmployerQpipExpense = 'payroll_employer_qpip_expense';
    case PayrollVacationExpense = 'payroll_vacation_expense';
    case PayrollQhsfExpense = 'payroll_qhsf_expense';
    case PayrollCnesstExpense = 'payroll_cnesst_expense';
    case PayrollEmployerBenefitsExpense = 'payroll_employer_benefits_expense';
    case PayrollEmployerRppExpense = 'payroll_employer_rpp_expense';
    case PayrollWorkersCompExpense = 'payroll_workers_comp_expense';
    case PayrollCppPayable = 'payroll_cpp_payable';
    case PayrollEiPayable = 'payroll_ei_payable';
    case PayrollIncomeTaxPayable = 'payroll_income_tax_payable';
    case PayrollQuebecIncomeTaxPayable = 'payroll_quebec_income_tax_payable';
    case PayrollQppPayable = 'payroll_qpp_payable';
    case PayrollQpipPayable = 'payroll_qpip_payable';
    case PayrollQhsfPayable = 'payroll_qhsf_payable';
    case PayrollCnesstPayable = 'payroll_cnesst_payable';
    case PayrollWorkersCompPayable = 'payroll_workers_comp_payable';
    case PayrollVacationPayable = 'payroll_vacation_payable';
    case PayrollBankedTimePayable = 'payroll_banked_time_payable';
    case PayrollNetPayClearing = 'payroll_net_pay_clearing';
    case PayrollRrspPayable = 'payroll_rrsp_payable';
    case PayrollGarnishmentsPayable = 'payroll_garnishments_payable';
    case PayrollBenefitsPayable = 'payroll_benefits_payable';

    public static function forPayroll(PayrollAccount $account): self
    {
        return constant(self::class.'::Payroll'.$account->name);
    }

    /** The payroll account this role is for, or null for another role. */
    public function payrollAccount(): ?PayrollAccount
    {
        foreach (PayrollAccount::cases() as $account) {
            if (self::forPayroll($account) === $this) {
                return $account;
            }
        }

        return null;
    }

    /** The subtype the account has. */
    public function subtype(): AccountSubtype
    {
        return $this->payrollAccount()?->subtype() ?? AccountSubtype::CurrentLiability;
    }

    /** The name the account is seeded with. */
    public function seededName(): string
    {
        return $this->payrollAccount()?->accountName() ?? 'Employee Reimbursements Payable';
    }

    /** The code the account is seeded with, when no other account has it. */
    public function seededCode(): string
    {
        return $this->payrollAccount()?->code() ?? '2300';
    }

    /** Whether the account is a system account: locked type, never deleted. */
    public function isSystem(): bool
    {
        return $this->payrollAccount()?->isSystem() ?? true;
    }

    /** Whether an account of this kind can have the role at all. */
    public function fits(Account $account): bool
    {
        return $account->getAttribute('subtype') === $this->subtype()
            && (! $this->isSystem() || $account->getAttribute('is_system'));
    }

    /**
     * The role an account with this subtype and name is given: one that is
     * seeded, or one whose owner has named it that.
     */
    public static function named(Account $account): ?self
    {
        foreach (self::cases() as $role) {
            if ($account->getAttribute('name') === $role->seededName() && $role->fits($account)) {
                return $role;
            }
        }

        return null;
    }
}
