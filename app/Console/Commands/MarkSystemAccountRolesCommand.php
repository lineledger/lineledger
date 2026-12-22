<?php

namespace App\Console\Commands;

use App\Console\Concerns\ResolvesCompanyArgument;
use App\Models\Company;
use App\Services\Accounting\ReimbursementAccountMarker;
use Illuminate\Console\Command;

class MarkSystemAccountRolesCommand extends Command
{
    use ResolvesCompanyArgument;

    protected $signature = 'accounts:mark-system-roles
        {company? : Company ID or slug; all companies when omitted}
        {--dry-run : Report what would change without writing}';

    protected $description = 'Find the account employee reimbursements are owed on where it was renamed, so that they can be posted and paid again. Names are not changed.';

    public function handle(ReimbursementAccountMarker $marker): int
    {
        $arg = $this->argument('company');
        $dryRun = (bool) $this->option('dry-run');

        $companies = $arg !== null
            ? $this->whereCompanyArgument(Company::query()->withoutGlobalScopes(), $arg)->get(['id', 'slug'])
            : Company::query()->withoutGlobalScopes()->orderBy('id')->get(['id', 'slug']);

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
            $result = $marker->mark((int) $company->id, $dryRun);

            $this->line(sprintf('Company %s — %s %d account(s).', $company->slug, $dryRun ? 'would mark' : 'marked', count($result['marked'])));

            if ($result['unclear']) {
                $this->warn('  Can\'t tell which account employee reimbursements are owed on. If this organization uses them, rename that account to "Employee Reimbursements Payable" under Accounts; after that it can have any name.');
            }
        }

        return self::SUCCESS;
    }
}
