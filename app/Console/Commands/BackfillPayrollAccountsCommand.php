<?php

namespace App\Console\Commands;

use App\Actions\Payroll\EnsurePayrollAccounts;
use App\Console\Concerns\ResolvesCompanyArgument;
use App\Enums\Country;
use App\Enums\PayrollAccount;
use App\Models\Company;
use App\Services\Accounting\PayrollAccountFinder;
use Illuminate\Console\Command;

class BackfillPayrollAccountsCommand extends Command
{
    use ResolvesCompanyArgument;

    protected $signature = 'payroll:backfill-accounts
        {company? : Company ID or slug; all Canadian companies when omitted}
        {--payroll-on : Only organizations that have Payroll turned on}
        {--dry-run : Count what would be created without writing}';

    protected $description = 'Create the system payroll accounts (CPP/EI/Income Tax Payable, Net Pay Clearing, Wages & employer-cost expenses) on existing Canadian companies so pay runs can post.';

    public function handle(EnsurePayrollAccounts $ensure, PayrollAccountFinder $finder): int
    {
        $arg = $this->argument('company');

        $companies = $arg !== null
            ? $this->whereCompanyArgument(Company::query()->withoutGlobalScopes(), $arg)->get()
            : Company::query()->withoutGlobalScopes()->orderBy('id')->get();

        // A new installation has no organizations yet; app:upgrade runs there too.
        if ($arg !== null && $companies->isEmpty()) {
            $this->error('No matching company.');

            return self::FAILURE;
        }

        foreach ($companies as $company) {
            if ($company->jurisdiction !== Country::Canada || ($this->option('payroll-on') && ! $company->usesPayroll())) {
                continue;
            }

            $dryRun = (bool) $this->option('dry-run');
            $created = $dryRun ? count($ensure->missing($company)) : $ensure->handle($company);

            $this->line(sprintf('Company %s — %s %d payroll account(s).', $company->slug, $dryRun ? 'would create' : 'created', $created));

            foreach ($finder->shared($company) as $code => $account) {
                $this->warn(sprintf(
                    '  Pay runs post %s to "%s %s", because it has the number payroll used to look for. Nothing was moved. To give payroll its own account, change that account\'s number under Accounts, then save the organization under Settings → Organizations; move what payroll already posted there with a journal entry.',
                    PayrollAccount::from((string) $code)->accountName(), $code, $account->name,
                ));
            }
        }

        return self::SUCCESS;
    }
}
