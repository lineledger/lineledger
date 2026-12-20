<?php

namespace App\Services\Restore;

use App\Models\CompanyRestore;
use App\Support\Upgrade\DataStep;
use App\Support\Upgrade\DataSteps;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Runs, for an organization a restore has just made, the {@see DataSteps} of
 * `app:upgrade` its backup predates. {@see OlderBundleFixups} does the same for
 * corrections that migrations made to single rows.
 *
 * They run once the import has committed, so a correction that fails never
 * costs anyone the restore. The restore row lists them from the start
 * (`step_results._corrections`), each not `ok` until it has run, so one that
 * failed or was never reached shows up as such. Every step is safe to run
 * again, and the next `app:upgrade` does.
 */
final class OlderBundleCorrections
{
    /**
     * The steps a restore of this backup needs, as the restore row keeps them.
     *
     * @param  array<string, mixed>  $manifest
     * @return list<array{command: string, ok: bool}>
     */
    public function needed(array $manifest): array
    {
        return array_values(array_map(
            static fn (DataStep $step): array => ['command' => $step->command, 'ok' => false],
            array_filter(DataSteps::all(), static fn (DataStep $step): bool => $step->neededFor($manifest)),
        ));
    }

    /**
     * Run the corrections the restore still has to make. Leaves no company
     * bound, like `app:upgrade`; the caller binds its own again.
     *
     * @param  bool  $insideTransaction  Leave out the steps that can't run in one.
     */
    public function run(CompanyRestore $restore, bool $insideTransaction = false): void
    {
        $results = $restore->step_results ?? [];
        $fits = array_column(array_filter(DataSteps::all(), static fn (DataStep $step): bool => $step->fitsTransaction), 'command');

        foreach ($results['_corrections'] ?? [] as $index => $step) {
            if ($step['ok'] || ($insideTransaction && ! in_array($step['command'], $fits, true))) {
                continue;
            }

            app()->forgetInstance('current_company');

            try {
                $this->runStep($step['command'], (int) $restore->company_id);
                $results['_corrections'][$index]['ok'] = true;
            } catch (Throwable $e) {
                report($e);
            }
        }

        app()->forgetInstance('current_company');
        $restore->forceFill(['step_results' => $results])->save();
    }

    /**
     * Run the registered command with an output of its own: Artisan::call()
     * would replace the "last output" a caller may still want to read.
     */
    private function runStep(string $command, int $companyId): void
    {
        $output = new BufferedOutput;
        $exitCode = Artisan::all()[$command]->run(new ArrayInput(['command' => $command, 'company' => (string) $companyId]), $output);

        if ($exitCode !== 0) {
            throw new RuntimeException(sprintf('%s failed for restored organization #%d: %s', $command, $companyId, trim($output->fetch())));
        }
    }
}
