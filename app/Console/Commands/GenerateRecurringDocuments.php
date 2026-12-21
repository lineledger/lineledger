<?php

namespace App\Console\Commands;

use App\Console\Concerns\ResolvesCompanyArgument;
use App\Console\Concerns\SkipsReadOnlyCompanies;
use App\Jobs\GenerateRecurringDocumentsForCompany;
use App\Models\Company;
use App\Services\Recurring\RecurringDocumentGenerator;
use App\Services\Recurring\RecurringJournalEntryGenerator;
use Illuminate\Console\Command;

class GenerateRecurringDocuments extends Command
{
    use ResolvesCompanyArgument;
    use SkipsReadOnlyCompanies;

    protected $signature = 'recurring:generate {company? : Company ID or slug; all companies when omitted} {--sync : Generate inline instead of dispatching a queued job per company}';

    protected $description = 'Generate Draft invoices, bills, and journal entries from recurring schedules whose next run date has arrived.';

    public function handle(RecurringDocumentGenerator $generator, RecurringJournalEntryGenerator $journalGenerator): int
    {
        $arg = $this->argument('company');

        // Live companies only: Company's one global scope is soft-deletion, so
        // enumerating without scopes queued work for deleted tenants that the
        // per-company job could then never load (nightly failed jobs).
        $companies = $arg !== null
            ? $this->whereCompanyArgument(Company::query(), $arg)->get()
            : Company::query()->orderBy('id')->get();

        if ($companies->isEmpty()) {
            $this->error('No matching company.');

            return self::FAILURE;
        }

        $status = self::SUCCESS;

        foreach ($companies as $company) {
            if ($this->skipsReadOnly($company)) {
                continue;
            }

            if (! $this->option('sync')) {
                GenerateRecurringDocumentsForCompany::dispatch($company->id);
                $this->line(sprintf('%s — queued.', $company->slug));

                continue;
            }

            $result = (new GenerateRecurringDocumentsForCompany($company->id))->generateDue($company, $generator, $journalGenerator);

            $this->line(sprintf('%s — generated %d draft(s).', $company->slug, $result['generated']));

            if ($result['failed'] !== []) {
                $this->error(sprintf('%s — failed, see the log: %s.', $company->slug, implode(', ', $result['failed'])));
                $status = self::FAILURE;
            }
        }

        return $status;
    }
}
