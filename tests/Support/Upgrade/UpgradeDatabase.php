<?php

namespace Tests\Support\Upgrade;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/**
 * A SQLite file of the test's own, whatever the suite runs on: the database of
 * an installation on 1.5.8, taken through the migrations since, one at a time.
 *
 * Every table has two rows. Each number in row n is n, so row n of one table
 * belongs to row n of every other, and a row that went missing or came back
 * changed shows.
 */
final class UpgradeDatabase
{
    public const string CONNECTION = 'upgrade_database';

    /** The first new migration is dated here; 1.5.8 has only these from then on. */
    private const string NEW_FROM = '2026_12_13_100000';

    private const array RELEASED = [
        '2026_12_13_100000_add_default_secondary_tax_code_id_to_accounts_table',
        '2026_12_13_110000_add_contract_contact_and_registration_number_position',
        '2026_12_13_120000_add_number_suffix_to_invoice_settings',
        '2026_12_14_100000_add_prior_depreciation_cents_to_assets_table',
        '2026_12_14_120000_add_business_use_percent',
        '2026_12_15_100000_add_invoice_email_message_to_contacts',
        '2026_12_16_100000_create_estimate_emails_table',
        '2026_12_16_110000_add_invoice_matching_to_bank_statement_lines_table',
        '2026_12_18_100000_add_email_include_link_to_invoice_settings',
        '2026_12_18_110000_add_default_secondary_tax_code_id_to_contacts_and_membership_levels',
    ];

    private static ?string $path = null;

    private static ?string $default = null;

    /** @var array<string, string> files holding the database before each migration, by its name */
    private static array $before = [];

    /** The database after the last migration in $before. */
    private static ?string $latest = null;

    /** @var list<string> every file made, but for those gone already */
    private static array $files = [];

    /** @var list<string> the files stops() made for this test */
    private static array $stops = [];

    /**
     * The migrations 1.5.8 doesn't have, in the order they run.
     *
     * @return array<string, string> file paths by name
     */
    public static function migrations(): array
    {
        return array_filter(
            self::allMigrations(),
            fn (string $name): bool => $name >= self::NEW_FROM && ! in_array($name, self::RELEASED, true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /** Make the database of an installation about to run this migration the default connection. */
    public static function openBefore(string $migration): void
    {
        self::open();

        foreach (self::migrations() as $name => $file) {
            if (! isset(self::$before[$name])) {
                self::put(self::$latest ?? self::release());
                self::fillEmptyTables();
                self::$before[$name] = self::save();

                (require $file)->up();
                DB::purge(self::CONNECTION);
                self::$latest = self::save();
            }

            if ($name === $migration) {
                self::put(self::$before[$name]);

                return;
            }
        }

        throw new RuntimeException("There is no new migration called {$migration}.");
    }

    /** The database of an installation on 1.5.8 with nothing entered yet, as the default connection. */
    public static function openRelease(): void
    {
        self::open();
        self::put(self::release());
    }

    /** Back to the suite's database; must run before the test is torn down. */
    public static function close(): void
    {
        if (self::$default !== null) {
            DB::purge(self::CONNECTION);
            DB::setDefaultConnection(self::$default);
            self::$default = null;
        }

        array_map(unlink(...), self::$stops);
        self::$files = array_diff(self::$files, self::$stops);
        self::$stops = [];
    }

    /**
     * Run something, keeping the database as it was after each statement that
     * changed it: what is there if the process is killed at that moment. Inside
     * a transaction that is what was there before it began, as SQLite takes the
     * rest back.
     *
     * @return list<string> the files, the finished one last
     */
    public static function stops(Closure $run): array
    {
        $stops = [];
        $change = self::changeCounter();

        DB::connection()->beforeExecuting(function (string $query, array $bindings, Connection $connection) use (&$stops, &$change): void {
            if ($connection->transactionLevel() === 0 && self::changeCounter() !== $change) {
                $change = self::changeCounter();
                self::$stops[] = $stops[] = self::save();
            }
        });

        $run();
        DB::purge(self::CONNECTION);
        self::$stops[] = $stops[] = self::save();

        return $stops;
    }

    /** Put a saved database in place, as a new process would find it. */
    public static function put(string $file): void
    {
        DB::purge(self::CONNECTION);
        self::copy($file, (string) self::$path);
    }

    /** Save the database as it is now. */
    private static function save(): string
    {
        self::copy((string) self::$path, $file = self::file());

        return $file;
    }

    /**
     * Every table with its columns, indexes, foreign keys and rows, and the
     * triggers. Columns are in their order, the rest by name.
     *
     * @return array<string, mixed>
     */
    public static function contents(): array
    {
        $pdo = DB::connection()->getPdo();
        $all = fn (string $query): array => $pdo->query($query)->fetchAll(PDO::FETCH_ASSOC);
        $grouped = fn (string $query): array => $pdo->query($query)->fetchAll(PDO::FETCH_ASSOC | PDO::FETCH_GROUP);

        $tables = "from sqlite_master t, %s where t.type = 'table' and t.name not like 'sqlite_%%'";

        return [
            'columns' => $grouped('select t.name as "table", c.name, c.type, c."notnull", c.dflt_value, c.pk '.sprintf($tables, 'pragma_table_xinfo(t.name) c').' order by t.name, c.cid'),
            'indexes' => $grouped('select t.name as "table", i.name, i."unique", group_concat(c.name) '.sprintf($tables, 'pragma_index_list(t.name) i, pragma_index_info(i.name) c').' group by t.name, i.name order by t.name, i.name'),
            'foreign keys' => $grouped('select t.name as "table", k."from", k."table" as "on", k."to", k.on_update, k.on_delete '.sprintf($tables, 'pragma_foreign_key_list(t.name) k').' order by t.name, k."from", k."table"'),
            'triggers' => $all("select name, tbl_name, sql from sqlite_master where type in ('trigger', 'view') order by name"),
            'rows' => array_combine($names = self::tables(), array_map(
                fn (string $table): array => array_map(self::comparable(...), $all("select * from \"{$table}\" order by rowid")),
                $names,
            )),
        ];
    }

    /** One more row in every table, with nothing in it that may be left out. */
    public static function addBareRows(): void
    {
        self::insert(3, self::tables(), bare: true);
    }

    private static function fillEmptyTables(): void
    {
        $empty = array_values(array_filter(self::tables(), fn (string $table): bool => ! DB::table($table)->exists()));

        self::insert(1, $empty);
        self::insert(2, $empty);
    }

    /** @param list<string> $tables */
    private static function insert(int $n, array $tables, bool $bare = false): void
    {
        $pdo = DB::connection()->getPdo();
        $pdo->exec('pragma foreign_keys = 0');
        $pdo->exec('pragma ignore_check_constraints = 1');

        foreach ($tables as $table) {
            $row = [];

            foreach ($pdo->query("select name, lower(type) as type, \"notnull\", pk from pragma_table_xinfo('{$table}') where hidden = 0")->fetchAll(PDO::FETCH_ASSOC) as $column) {
                if ($bare && ! $column['notnull'] && ! $column['pk']) {
                    continue;
                }

                $row[$column['name']] = match (true) {
                    str_contains($column['type'], 'int'), str_contains($column['type'], 'numeric'), str_contains($column['type'], 'float') => $n,
                    $column['type'] === 'date' => "2026-01-0{$n}",
                    $column['type'] === 'datetime' => "2026-01-0{$n} 12:00:00",
                    default => "{$column['name']} {$n}",
                };
            }

            DB::table($table)->insert($row);
        }

        DB::purge(self::CONNECTION);
    }

    /** @return list<string> */
    private static function tables(): array
    {
        return DB::connection()->getPdo()
            ->query("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' and name != 'migrations' order by name")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Hashing a password and encrypting a value come out different every time.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function comparable(array $row): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            ! is_string($value) => $value,
            str_starts_with($value, '$2y$') => 'a password',
            str_starts_with($value, 'eyJpdiI6') => 'encrypted: '.Crypt::decryptString($value),
            default => $value,
        }, $row);
    }

    /** The database 1.5.8 migrates to, built once per process. */
    private static function release(): string
    {
        static $file = null;

        if ($file === null) {
            DB::purge(self::CONNECTION);
            file_put_contents((string) self::$path, '');

            Artisan::call('migrate', [
                '--database' => self::CONNECTION,
                '--path' => array_values(array_diff_key(self::allMigrations(), self::migrations())),
                '--realpath' => true,
                '--force' => true,
            ]);
            DB::purge(self::CONNECTION);

            $file = self::save();
        }

        return $file;
    }

    private static function open(): void
    {
        if (self::$path === null) {
            self::$path = self::file();
            register_shutdown_function(fn () => array_map(unlink(...), self::$files));
        }

        self::$default ??= DB::getDefaultConnection();

        config(['database.connections.'.self::CONNECTION => [
            'driver' => 'sqlite', 'database' => self::$path, 'prefix' => '', 'foreign_key_constraints' => true, 'synchronous' => 'off',
        ]]);

        DB::setDefaultConnection(self::CONNECTION);
    }

    /** @return array<string, string> */
    private static function allMigrations(): array
    {
        $files = glob(dirname(__DIR__, 3).'/database/migrations/*.php') ?: [];

        return array_combine(array_map(fn (string $file): string => basename($file, '.php'), $files), $files);
    }

    /** SQLite counts the transactions that changed a file in its header. */
    private static function changeCounter(): string
    {
        return (string) file_get_contents((string) self::$path, offset: 24, length: 4);
    }

    private static function file(): string
    {
        return self::$files[] = tempnam(sys_get_temp_dir(), 'lineledger-upgrade-') ?: throw new RuntimeException('No temporary file for the test database.');
    }

    private static function copy(string $from, string $to): void
    {
        copy($from, $to) || throw new RuntimeException("Couldn't copy the test database.");
    }
}
