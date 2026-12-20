<?php

namespace App\Support\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use LogicException;

/**
 * A blueprint that leaves out the steps the table shows are already done: a
 * column, index or foreign key that is there isn't added again, and one that is
 * gone isn't dropped again. Changing a column does no harm twice, so it always
 * runs. Used through {@see RestartableSchema}.
 *
 * On MySQL each step that is left is one statement, which happens or doesn't.
 * SQLite changes a column or a foreign key by copying the table, dropping it
 * and renaming the copy, so there the whole blueprint is one transaction.
 */
final class RestartableBlueprint extends Blueprint
{
    public function build(): void
    {
        $this->leaveOutWhatIsDone();

        if ($this->commands === []) {
            return;
        }

        $this->connection->getDriverName() === 'sqlite'
            ? $this->buildInOneTransaction()
            : parent::build();
    }

    /**
     * Takes the steps in order and keeps track of what the table has by then,
     * so that dropping an index and adding it again with other columns works as
     * written.
     */
    private function leaveOutWhatIsDone(): void
    {
        // ->unique() and ->index() on a column become steps of their own.
        $this->addFluentIndexes();

        $has = $this->whatTheTableHas();
        $creating = ! isset($has['table']) && $this->creating();
        $left = [];

        foreach ($this->commands as $command) {
            $name = $command instanceof ColumnDefinition
                ? ($command->get('change') ? 'change' : 'add')
                : $command->get('name');

            if ($name === 'change') {
                $left[] = $command;

                continue;
            }

            if ($name === 'dropColumn') {
                $columns = array_filter($command->get('columns'), fn (string $column): bool => isset($has[self::key('column', $column)]));

                foreach ($columns as $column) {
                    unset($has[self::key('column', $column)]);
                }

                if ($columns !== []) {
                    $left[] = $command->set('columns', array_values($columns));
                }

                continue;
            }

            [$adds, $what] = match ($name) {
                'create' => [true, 'table'],
                'add' => [true, self::key('column', $command->get('name'))],
                'primary' => [true, 'primary'],
                'index', 'unique' => [true, self::key('index', $command->get('index'))],
                'dropIndex', 'dropUnique' => [false, self::key('index', $command->get('index'))],
                // By their columns: SQLite's foreign keys have no names.
                'foreign' => [true, self::key('foreign', ...$command->get('columns'))],
                'dropForeign' => [false, self::key('foreign', ...$command->get('columns'))],
                default => throw new LogicException("RestartableBlueprint can't tell whether {$name} has been done. Teach it, or guard that step in the migration."),
            };

            if ($adds === isset($has[$what])) {
                continue;
            }

            $left[] = $command;

            if ($adds) {
                $has[$what] = true;
            } else {
                unset($has[$what]);
            }
        }

        $this->commands = $left;

        if (! $creating) {
            $this->columns = array_values(array_filter($left, fn ($command): bool => $command instanceof ColumnDefinition));
        }
    }

    /**
     * @return array<string, true>
     */
    private function whatTheTableHas(): array
    {
        $schema = $this->connection->getSchemaBuilder();

        if (! $schema->hasTable($this->table)) {
            return [];
        }

        $indexes = $schema->getIndexes($this->table);

        return array_fill_keys([
            'table',
            ...array_map(fn (string $column): string => self::key('column', $column), $schema->getColumnListing($this->table)),
            ...array_map(fn (array $index): string => self::key('index', $index['name']), $indexes),
            ...(in_array(true, array_column($indexes, 'primary'), true) ? ['primary'] : []),
            ...array_map(fn (array $key): string => self::key('foreign', ...$key['columns']), $schema->getForeignKeys($this->table)),
        ], true);
    }

    private static function key(string $kind, string ...$names): string
    {
        return $kind.' '.strtolower(implode(',', $names));
    }

    /**
     * SQLite can only stop checking foreign keys outside a transaction, and has
     * to: dropping the old copy of a table would otherwise cascade to the rows
     * that refer to it.
     */
    private function buildInOneTransaction(): void
    {
        $checked = (bool) $this->connection->scalar('pragma foreign_keys');

        if ($checked) {
            $this->connection->statement('pragma foreign_keys = 0');
        }

        try {
            $this->connection->transaction(fn () => parent::build());
        } finally {
            if ($checked) {
                $this->connection->statement('pragma foreign_keys = 1');
            }
        }
    }
}
