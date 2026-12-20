<?php

namespace App\Jobs;

use App\Contracts\CompanyAccess;
use App\Models\Company;
use App\Models\RecurringDocument;
use App\Models\RecurringJournalEntry;
use App\Scopes\CompanyScope;
use App\Services\Recurring\RecurringDocumentGenerator;
use App\Services\Recurring\RecurringJournalEntryGenerator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Generates all due recurring documents and journal entries for one company.
 * Isolated per company so a slow or erroring tenant cannot block the others.
 * "Today" is evaluated in the company's own timezone so a schedule anchored to a
 * calendar day fires on that company's day, not UTC's.
 */
class GenerateRecurringDocumentsForCompany implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $companyId) {}

    public function handle(RecurringDocumentGenerator $generator, RecurringJournalEntryGenerator $journalGenerator): void
    {
        $company = Company::query()->find($this->companyId);

        // Deleted between dispatch and execution: nothing to do, and not a
        // failure worth a failed_jobs row and an ops alert.
        if (! $company) {
            Log::info('Skipping recurring documents: company no longer exists.', ['company_id' => $this->companyId]);

            return;
        }

        // Read-only (CompanyAccess) since the command queued it: skipped, not failed.
        if (app(CompanyAccess::class)->isReadOnly($company)) {
            Log::info('Skipping recurring documents: the organization is read-only.', ['company_id' => $company->id]);

            return;
        }

        $failed = $this->generateDue($company, $generator, $journalGenerator)['failed'];

        // Each error is in the log already. The job still fails, so the failed
        // jobs alert tells the operator; running it again repeats nothing.
        if ($failed !== []) {
            throw new RuntimeException(sprintf('Recurring generation failed for company %d: %s.', $company->id, implode(', ', $failed)));
        }
    }

    /**
     * Generate everything due today for one organization. Each schedule stands
     * alone: when one fails unexpectedly its work is undone, the error is
     * reported, and the rest go on. It is still due, so the next run tries again.
     *
     * @return array{generated: int, failed: list<string>}
     */
    public function generateDue(Company $company, RecurringDocumentGenerator $generator, RecurringJournalEntryGenerator $journalGenerator): array
    {
        $today = $company->currentDateTime()->startOfDay();
        $generated = 0;
        $failed = [];

        RecurringDocument::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->due($today->toDateString())
            ->eachById(function (RecurringDocument $document) use ($generator, $today, &$generated, &$failed): void {
                try {
                    $generated += $generator->generateDue($document, $today)->count();
                } catch (Throwable $e) {
                    report($e);
                    $failed[] = 'recurring document '.$document->id;
                }
            });

        RecurringJournalEntry::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->due($today->toDateString())
            ->eachById(function (RecurringJournalEntry $schedule) use ($journalGenerator, $today, &$generated, &$failed): void {
                try {
                    $generated += $journalGenerator->generateDue($schedule, $today)->count();
                } catch (Throwable $e) {
                    report($e);
                    $failed[] = 'recurring journal entry '.$schedule->id;
                }
            });

        return ['generated' => $generated, 'failed' => $failed];
    }
}
