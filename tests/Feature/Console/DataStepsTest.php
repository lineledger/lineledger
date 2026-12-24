<?php

use App\Support\Upgrade\DataStep;
use App\Support\Upgrade\DataSteps;
use Illuminate\Support\Facades\Artisan;

/*
 * app:upgrade and the restore of an older backup read one list of data steps.
 * A step added to the command alone would leave every older backup restoring
 * the data it corrects, so whoever adds one decides here what a restore does.
 */

it('runs the listed data steps and no others in app:upgrade', function () {
    $exitCode = Artisan::call('app:upgrade', ['--dry-run' => true, '--verify' => true]);
    preg_match_all('/^\d+\. (.+)$/m', Artisan::output(), $steps);

    expect($exitCode)->toBe(0)
        ->and(array_map('trim', $steps[1]))->toBe([
            'Migrations',
            ...array_map(static fn (DataStep $step): string => $step->title, DataSteps::all()),
            'Integrity check',
        ]);
});

it('says for every data step whether a restored backup needs it', function () {
    $left = [];

    foreach (DataSteps::all() as $step) {
        $command = Artisan::all()[$step->command] ?? null;

        expect($command)->not->toBeNull("{$step->command} is not a command.")
            ->and($command->getDefinition()->hasArgument('company'))->toBeTrue("{$step->command} must take a company: a restore runs it for the copy alone.")
            ->and($command->getDefinition()->hasOption('dry-run'))->toBeTrue("{$step->command} must take --dry-run.")
            ->and(trim($step->why))->not->toBe('', "{$step->command} must say why a restore does or doesn't need it.");

        if ($step->restoreBelow === null) {
            $left[] = $step->command;
        } else {
            expect($step->restoreBelow)->toMatch('/\A\d+\.\d+\.\d+\z/');
        }
    }

    // What a restore does itself: EncryptedColumnRoundTripTest, RolesRestoreTest
    // and BackupVerifierTest (the balances) prove it. Another step here needs a
    // proof like theirs.
    expect($left)->toBe(['backup:repair-encrypted-columns', 'access:sync-roles', 'contacts:recompute-balances']);
});

it('counts a release candidate as older than its release', function (mixed $version, bool $needed) {
    $step = new DataStep('Step', 'some:step', '1.6.0', 'Why.');

    expect($step->neededFor(['app_version' => $version]))->toBe($needed);
})->with([
    ['1.5.8', true], ['1.6.0-rc.1', true], ['1.6.0', false], ['1.6.1', false], ['1.10.0', false], ['2.0.0-rc.1', false],
    ['', true], ['nightly', true], [null, true], [['1.6.0'], true],
]);
