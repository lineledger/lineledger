<?php

namespace App\Console\Commands;

use App\Actions\Accounting\EnsureRoleAccount;
use App\Actions\Payroll\EnsurePayrollAccounts;
use App\Console\Concerns\ResolvesCompanyArgument;
use App\Enums\AccountRole;
use App\Enums\PayrollAccount;
use App\Models\Account;
use App\Models\Company;
use App\Services\Accounting\PayrollAccountMarker;
use App\Services\Accounting\ReimbursementAccountMarker;
use Illuminate\Console\Command;

class MarkSystemAccountRolesCommand extends Command
{
    use ResolvesCompanyArgument;

    protected $signature = 'accounts:mark-system-roles
        {company? : Company ID or slug; all companies when omitted}
        {--dry-run : Report what would change without writing}';

    protected $description = 'Mark the accounts payroll and employee reimbursements post to, so that they are found whatever their number and name, and add any that are missing. Numbers and names are not changed.';

    public function handle(PayrollAccountMarker $payroll, ReimbursementAccountMarker $reimbursements, EnsureRoleAccount $ensureRole, EnsurePayrollAccounts $ensurePayroll): int
    {
        $arg = $this->argument('company');
        $dryRun = (bool) $this->option('dry-run');

        $companies = $arg !== null
            ? $this->whereCompanyArgument(Company::query()->withoutGlobalScopes(), $arg)->get()
            : Company::query()->withoutGlobalScopes()->orderBy('id')->get();

        // A named company that matches nothing is an operator error; no companies
        // at all (a fresh install, which app:upgrade runs on first boot) is not.
        if ($companies->isEmpty()) {
            if ($arg === null) {
                $this->info('No companies yet; nothing to mark.');

                return self::SUCCESS;
            }

            $this->error('No matching company.');

            return self::FAILURE;
        }

        foreach ($companies as $company) {
            $payrollMarked = $payroll->mark((int) $company->id, $dryRun);
            $result = $reimbursements->mark((int) $company->id, $dryRun);

            $this->line(sprintf('Company %s — %s %d account(s).', $company->slug, $dryRun ? 'would mark' : 'marked', count($payrollMarked) + count($result['marked'])));

            if ($result['unclear']) {
                $this->warn('  Can\'t tell which account employee reimbursements are owed on. If this organization uses them, rename that account to "Employee Reimbursements Payable" under Accounts; after that it can have any name.');
            }

            $this->addMissing($company, $ensureRole, $ensurePayroll, $payrollMarked, $result, $dryRun);
        }

        return self::SUCCESS;
    }

    /**
     * Accounts an organization needs for a feature it has on, and never got.
     *
     * @param  array<int, AccountRole>  $payrollMarked
     * @param  array{marked: list<int>, unclear: bool}  $reimbursements
     */
    private function addMissing(Company $company, EnsureRoleAccount $ensure, EnsurePayrollAccounts $payroll, array $payrollMarked, array $reimbursements, bool $dryRun): void
    {
        $roles = $company->usesPayroll() ? $payroll->missing($company, $payrollMarked) : [];
        $has = fn (): bool => Account::query()->withoutGlobalScopes()->where('company_id', $company->id)->employeeReimbursementsPayable()->exists();

        if ($company->features_employees && $reimbursements['marked'] === [] && ! $reimbursements['unclear'] && ! $has()) {
            $roles[] = AccountRole::EmployeeReimbursements;
        }

        foreach ($roles as $role) {
            if ($dryRun) {
                $this->line(sprintf('  Would add the missing account "%s".', $role->seededName()));
            } elseif ($ensure->handle($company, $role)) {
                $this->line(sprintf('  Added the missing account "%s".', $role->seededName()));
            }
        }

        if ($company->usesPayroll()) {
            foreach ($payroll->shared($company, $payrollMarked) as $code => $account) {
                $this->warn(sprintf(
                    '  Pay runs post %s to "%s %s", because it has the number payroll used to look for. Nothing was moved. To give payroll its own account, change that account\'s number under Accounts, then save the organization under Settings → Organizations; move what payroll already posted there with a journal entry.',
                    PayrollAccount::from((string) $code)->accountName(), $code, $account->name,
                ));
            }
        }
    }
}
