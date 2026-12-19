<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A migrated SQLite database of the test's own, outside the transaction
 * RefreshDatabase wraps every test in. For what only happens in an outermost
 * transaction: a commit that is real, a deadlock that is run again.
 *
 * open() makes it the default connection until close(). It is a file, so its
 * state can be saved and put back within a test.
 */
final class OwnDatabase
{
    private const string CONNECTION = 'own_database';

    /** A freshly migrated file, copied for each test: one migration per process. */
    private static ?string $template = null;

    private static ?string $path = null;

    private static ?string $default = null;

    /** @var list<string> */
    private static array $snapshots = [];

    public static function open(): void
    {
        self::$default = DB::getDefaultConnection();
        self::$path = self::file();

        config(['database.connections.'.self::CONNECTION => [
            'driver' => 'sqlite', 'database' => self::$path, 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);

        if (self::$template === null) {
            Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true]);
            DB::purge(self::CONNECTION);
            self::$template = self::file();
            self::copy(self::$path, self::$template);
            register_shutdown_function(fn () => @unlink((string) self::$template));
        }

        self::copy(self::$template, self::$path);
        DB::setDefaultConnection(self::CONNECTION);
    }

    /** Back to the suite's database; must run before the test is torn down. */
    public static function close(): void
    {
        if (self::$path === null) {
            return;
        }

        DB::purge(self::CONNECTION);
        DB::setDefaultConnection((string) self::$default);
        array_map(unlink(...), [self::$path, ...self::$snapshots]);
        self::$path = null;
        self::$snapshots = [];
    }

    /** Save the database as it is now; the closure returned puts it back, as often as it is called. */
    public static function snapshot(): callable
    {
        DB::purge(self::CONNECTION);
        $saved = self::$snapshots[] = self::file();
        self::copy((string) self::$path, $saved);

        return function () use ($saved): void {
            DB::purge(self::CONNECTION);
            self::copy($saved, (string) self::$path);
        };
    }

    /**
     * Every row of every table.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function rows(): array
    {
        $tables = array_column(DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name"), 'name');

        return array_combine($tables, array_map(
            fn (string $table): array => array_map(fn (object $row): array => (array) $row, DB::select("select * from \"{$table}\" order by rowid")),
            $tables,
        ));
    }

    private static function file(): string
    {
        return tempnam(sys_get_temp_dir(), 'lineledger-own-') ?: throw new RuntimeException('No temporary file for the test database.');
    }

    private static function copy(string $from, string $to): void
    {
        copy($from, $to) || throw new RuntimeException("Couldn't copy the test database.");
    }
}
