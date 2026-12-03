<?php

use App\Jobs\ExportCompanyDataJob;
use App\Jobs\ProcessBankStatementImport;
use App\Jobs\ReplayGeneralLedgerImport;
use App\Jobs\RestoreCompanyDataJob;
use App\Models\CompanyBackup;
use App\Models\CompanyRestore;

/*
 * Long jobs can have a queue of their own, so one organization's import or
 * backup doesn't hold up everybody's mail.
 */

it('puts long jobs on the heavy queue when one is configured, and the default otherwise', function (?string $queue) {
    config(['queue.heavy' => $queue]);

    $jobs = [
        new ExportCompanyDataJob(new CompanyBackup),
        new RestoreCompanyDataJob(new CompanyRestore),
        new ReplayGeneralLedgerImport(1, 1, [], 'csv', true, true),
        new ProcessBankStatementImport(1),
    ];

    foreach ($jobs as $job) {
        expect($job->queue)->toBe($queue);
    }
})->with(['heavy', null]);

it('does not retry a job that can run for an hour', function () {
    expect((new ReplayGeneralLedgerImport(1, 1, [], 'csv', true, true))->tries)->toBe(1);
});
