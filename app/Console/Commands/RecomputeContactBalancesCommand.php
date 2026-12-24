<?php

namespace App\Console\Commands;

use App\Console\Concerns\ResolvesCompanyArgument;
use App\Models\Company;
use App\Services\Posting\ContactBalances;
use Illuminate\Console\Command;

class RecomputeContactBalancesCommand extends Command
{
    use ResolvesCompanyArgument;

    protected $signature = 'contacts:recompute-balances
        {company? : Company ID or slug; all companies when omitted}
        {--dry-run : Report what would change without writing}';

    protected $description = 'Bring the customer and vendor balances shown in lists and reports back to the general ledger, where a journal entry, an expense or a change of customer left them behind.';

    public function __construct(private ContactBalances $balances)
    {
        parent::__construct();
    }

    public function handle(): int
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
                $this->info('No companies yet; nothing to recompute.');

                return self::SUCCESS;
            }

            $this->error('No matching company.');

            return self::FAILURE;
        }

        foreach ($companies as $company) {
            $this->line(sprintf(
                'Company %s — %s %d customer/vendor balance(s).',
                $company->slug,
                $dryRun ? 'would correct' : 'corrected',
                $dryRun ? count($this->balances->drift($company->id)) : $this->balances->refresh($company->id),
            ));
        }

        return self::SUCCESS;
    }
}
