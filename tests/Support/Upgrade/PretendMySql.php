<?php

namespace Tests\Support\Upgrade;

use Closure;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\MySqlBuilder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A MySQL without a server: it gets the statements Laravel writes for MySQL,
 * which are others than SQLite's and more of them, keeps track of what tables,
 * columns, indexes and foreign keys there are by then, and refuses what MySQL
 * would refuse. It holds no rows.
 */
final class PretendMySql extends MySqlConnection
{
    private const string NAME = 'pretend_mysql';

    /**
     * By table: its columns in order and its indexes and foreign keys by name,
     * each with its definition.
     *
     * @var array<string, array{columns: array<string, string>, indexes: array<string, string>, foreign: array<string, string>}>
     */
    public array $tables = [];

    /** How many more statements it runs before the process "is killed"; null for all. */
    public ?int $stopAfter = null;

    /** How many it has run. */
    public int $statements = 0;

    private static ?string $default = null;

    /** Make one with the tables of the current default connection the default connection. */
    public static function openWithTablesOfCurrent(): self
    {
        $schema = DB::connection()->getSchemaBuilder();
        $mysql = new self(fn () => throw new RuntimeException('There is no MySQL server here.'), 'pretend', '', [
            'name' => self::NAME, 'driver' => 'mysql', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]);

        foreach ($schema->getTableListing(schemaQualified: false) as $table) {
            $foreign = array_map(fn (array $key): string => implode(',', $key['columns']), $schema->getForeignKeys($table));

            $mysql->tables[$table] = [
                'columns' => array_fill_keys($schema->getColumnListing($table), 'as it was'),
                'indexes' => array_map(fn (array $columns): string => implode(',', $columns), array_column($schema->getIndexes($table), 'columns', 'name')),
                'foreign' => array_combine(array_map(fn (string $columns): string => "{$table}_".str_replace(',', '_', $columns).'_foreign', $foreign), $foreign),
            ];
        }

        self::$default ??= DB::getDefaultConnection();
        config(['database.connections.'.self::NAME => ['driver' => self::NAME]]);
        DB::extend(self::NAME, fn (): self => $mysql);
        DB::purge(self::NAME);
        DB::setDefaultConnection(self::NAME);

        return $mysql;
    }

    /** Back to the connection it was opened from. */
    public static function close(): void
    {
        if (self::$default !== null) {
            DB::purge(self::NAME);
            DB::setDefaultConnection(self::$default);
            self::$default = null;
        }
    }

    public function statement($query, $bindings = []): bool
    {
        if ($this->stopAfter !== null && $this->stopAfter-- === 0) {
            throw new Killed;
        }

        $this->statements++;
        $this->apply($query);

        return true;
    }

    public function affectingStatement($query, $bindings = []): int
    {
        $this->statement($query);

        return 0;
    }

    /** @return list<never> */
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        return [];
    }

    public function transaction(Closure $callback, $attempts = 1): mixed
    {
        return $callback($this);
    }

    public function isMaria(): bool
    {
        return false;
    }

    public function getServerVersion(): string
    {
        return '8.4.0';
    }

    public function getSchemaBuilder(): MySqlBuilder
    {
        $this->useDefaultSchemaGrammar();

        return new class($this) extends MySqlBuilder
        {
            public function hasTable($table): bool
            {
                return isset($this->connection->tables[$table]);
            }

            public function getColumns($table): array
            {
                return array_map(fn (string $name): array => ['name' => $name], array_keys($this->connection->tables[$table]['columns'] ?? []));
            }

            public function getIndexes($table): array
            {
                $indexes = $this->connection->tables[$table]['indexes'] ?? [];

                return array_map(fn (string $name, string $columns): array => [
                    'name' => $name, 'columns' => explode(',', $columns), 'primary' => $name === 'primary',
                ], array_keys($indexes), $indexes);
            }

            public function getForeignKeys($table): array
            {
                $keys = $this->connection->tables[$table]['foreign'] ?? [];

                return array_map(fn (string $name, string $columns): array => ['name' => $name, 'columns' => explode(',', $columns)], array_keys($keys), $keys);
            }
        };
    }

    private function apply(string $query): void
    {
        if (preg_match('/^(insert|update|delete) /', $query) === 1) {
            return;
        }

        if (preg_match('/^create table `(\w+)` \((.*)\) default character set/s', $query, $m) === 1) {
            isset($this->tables[$m[1]]) && throw new RuntimeException("Table '{$m[1]}' already exists: {$query}");

            preg_match_all('/(?:^|, )`(\w+)` ((?:[^,(]|\([^)]*\))+)/', $m[2], $columns);
            $primary = preg_match('/primary key(?: \((.+?)\))?/', $m[2], $key) === 1 ? ['primary' => str_replace('`', '', $key[1] ?? $columns[1][0])] : [];
            $this->tables[$m[1]] = ['columns' => array_combine($columns[1], $columns[2]), 'indexes' => $primary, 'foreign' => []];

            return;
        }

        if (preg_match('/^drop table (if exists )?`(\w+)`$/', $query, $m) === 1) {
            isset($this->tables[$m[2]]) || $m[1] !== '' || throw new RuntimeException("Unknown table '{$m[2]}': {$query}");
            unset($this->tables[$m[2]]);

            return;
        }

        if (preg_match('/^alter table `(\w+)` (.+)$/s', $query, $m) !== 1) {
            throw new RuntimeException("PretendMySql doesn't know this statement yet: {$query}");
        }

        isset($this->tables[$m[1]]) || throw new RuntimeException("Table '{$m[1]}' doesn't exist: {$query}");
        $this->alter($this->tables[$m[1]], $m[2], $query);
    }

    /** @param array{columns: array<string, string>, indexes: array<string, string>, foreign: array<string, string>} $table */
    private function alter(array &$table, string $change, string $query): void
    {
        $add = function (string $what, string $name, string $definition, ?string $after = null) use (&$table, $query): void {
            isset($table[$what][$name]) && throw new RuntimeException("Duplicate name '{$name}': {$query}");
            $at = $after === null ? count($table[$what]) : array_search($after, array_keys($table[$what]), true);
            $at === false && throw new RuntimeException("Unknown column '{$after}': {$query}");
            $at = $after === null ? $at : $at + 1;
            $table[$what] = [...array_slice($table[$what], 0, $at), $name => $definition, ...array_slice($table[$what], $at)];
        };
        $drop = function (string $what, string $name) use (&$table, $query): void {
            isset($table[$what][$name]) || throw new RuntimeException("Can't DROP '{$name}'; check that column/key exists: {$query}");
            unset($table[$what][$name]);
        };
        $columns = fn (string $list): string => str_replace(['`', ' '], '', $list);

        if (preg_match('/^add constraint `(\w+)` foreign key \((.+?)\) references/', $change, $m) === 1) {
            $add('foreign', $m[1], $columns($m[2]));
        } elseif (preg_match('/^add (?:unique|index) `(\w+)`\((.+)\)$/', $change, $m) === 1) {
            $add('indexes', $m[1], $columns($m[2]));
        } elseif (preg_match('/^add `(\w+)` (.+?)(?: after `(\w+)`)?$/', $change, $m) === 1) {
            $add('columns', $m[1], $m[2], $m[3] ?? null);
        } elseif (preg_match('/^modify `(\w+)` (.+)$/', $change, $m) === 1) {
            isset($table['columns'][$m[1]]) || throw new RuntimeException("Unknown column '{$m[1]}': {$query}");
            $table['columns'][$m[1]] = $m[2];
        } elseif (preg_match('/^drop foreign key `(\w+)`$/', $change, $m) === 1) {
            $drop('foreign', $m[1]);
        } elseif (preg_match('/^drop index `(\w+)`$/', $change, $m) === 1) {
            $drop('indexes', $m[1]);
        } elseif (preg_match('/^drop `\w+`(?:, drop `\w+`)*$/', $change) === 1) {
            preg_match_all('/`(\w+)`/', $change, $m);

            foreach ($m[1] as $column) {
                in_array($column, $table['foreign'], true) && throw new RuntimeException("Cannot drop column '{$column}': needed in a foreign key constraint: {$query}");
                $drop('columns', $column);

                foreach ($table['indexes'] as $name => $list) {
                    $left = implode(',', array_diff(explode(',', $list), [$column]));
                    $table['indexes'][$name] = $left;

                    if ($left === '') {
                        unset($table['indexes'][$name]);
                    }
                }
            }
        } else {
            throw new RuntimeException("PretendMySql doesn't know this statement yet: {$query}");
        }
    }
}
