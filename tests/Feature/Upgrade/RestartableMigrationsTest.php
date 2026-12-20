<?php

use Tests\Support\Upgrade\Killed;
use Tests\Support\Upgrade\PretendMySql;
use Tests\Support\Upgrade\UpgradeDatabase;

/*
 * An upgrade that is stopped half way (a deploy timeout, a full disk, a
 * restart) has to go on when it is run again: the Docker container runs
 * app:upgrade each time it starts. Neither MySQL nor SQLite takes a migration's
 * finished statements back, so every migration has to find its own way past
 * them. RestartableSchema does that for schema changes.
 *
 * Every migration 1.5.8 doesn't have is here by itself. When one fails, make it
 * with RestartableSchema, and write its data steps so that they find nothing
 * left to do the second time.
 */

afterEach(function () {
    PretendMySql::close();
    UpgradeDatabase::close();
});

dataset('new migrations', fn (): array => array_combine($names = array_keys(UpgradeDatabase::migrations()), array_map(fn (string $name): array => [$name], $names)));

test('a migration stopped after any of its statements goes on from there', function (string $name) {
    $migration = require UpgradeDatabase::migrations()[$name];

    UpgradeDatabase::openBefore($name);
    $stops = UpgradeDatabase::stops(fn () => $migration->up());
    $finished = UpgradeDatabase::contents();

    foreach ($stops as $n => $stop) {
        UpgradeDatabase::put($stop);
        $migration->up();

        expect(UpgradeDatabase::contents() === $finished)->toBeTrue("run again after statement {$n}, it ends up different");
    }

    UpgradeDatabase::put(end($stops));
    UpgradeDatabase::addBareRows();
    $stops = UpgradeDatabase::stops(fn () => $migration->down());
    $undone = UpgradeDatabase::contents();

    foreach ($stops as $n => $stop) {
        UpgradeDatabase::put($stop);
        $migration->down();

        expect(UpgradeDatabase::contents() === $undone)->toBeTrue("undone again after statement {$n}, it ends up different");
    }
})->with('new migrations');

test('on MySQL, where it is more statements, it goes on from there too', function (string $name) {
    $migration = require UpgradeDatabase::migrations()[$name];

    UpgradeDatabase::openBefore($name);
    $mysql = PretendMySql::openWithTablesOfCurrent();

    foreach (['up', 'down'] as $direction) {
        $before = $mysql->tables;
        $mysql->statements = 0;
        $migration->{$direction}();
        [$finished, $statements] = [$mysql->tables, $mysql->statements];

        foreach (range(0, $statements) as $n) {
            [$mysql->tables, $mysql->stopAfter] = [$before, $n];

            try {
                $migration->{$direction}();
            } catch (Killed) {
            }

            $mysql->stopAfter = null;
            $migration->{$direction}();

            expect($mysql->tables === $finished)->toBeTrue("{$direction}() run again after statement {$n} ends up different");
        }

        $mysql->tables = $finished;
    }
})->with('new migrations');
