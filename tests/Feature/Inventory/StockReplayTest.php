<?php

use Illuminate\Support\Facades\Artisan;
use Tests\Support\Inventory\StockReplay;

$seeds = range(1, (int) (getenv('STOCK_REPLAY_SEEDS') ?: 10));

it('keeps stock and ledger equal through any sequence of edits, voids and deletes', function (string $method, int $seed) {
    $replay = StockReplay::start($method, $seed);

    foreach (range(1, 90) as $_) {
        $replay->step();
        $problem = $replay->problem();

        expect($problem)->toBeNull("{$problem}\n".implode("\n", $replay->log));
    }

    $replay->sellOut();

    expect($replay->problem())->toBeNull()
        ->and($replay->left())->toMatchArray(['inventory' => 0, 'otherInventory' => 0])
        ->and(Artisan::call('integrity:check', ['company' => app('current_company')->id, '--no-alert' => true]))->toBe(0)
        ->and(Artisan::output())->not->toContain('Warning');

    $replay->voidEverything();

    expect($replay->left())->toBe(['inventory' => 0, 'otherInventory' => 0, 'costOfGoodsSold' => 0]);
})->with(['weighted_average', 'fifo'])->with($seeds);

it('goes on with books from before 1.6.0', function (string $method, int $seed) {
    $replay = StockReplay::start($method, $seed);
    $log = fn (?string $problem): string => "{$problem}\n".implode("\n", $replay->log);

    $replay->startInOldVersion(60);

    // Neither correcting a memo nor undoing an old sale posts anything the document doesn't explain.
    expect($problem = $replay->rewordEverything())->toBeNull($log($problem))
        ->and($problem = $replay->voidsExplained())->toBeNull($log($problem));

    foreach (range(1, 40) as $_) {
        $replay->step();

        expect($problem = $replay->oldProblem())->toBeNull($log($problem));
    }

    $replay->voidEverything();

    expect($replay->left())->toBe(['inventory' => 0, 'otherInventory' => 0, 'costOfGoodsSold' => 0], $log('not all of it came back'));
})->with(['weighted_average', 'fifo'])->with($seeds);
