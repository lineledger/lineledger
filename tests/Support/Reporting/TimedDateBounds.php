<?php

namespace Tests\Support\Reporting;

use DateTimeInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Watches the queries that run and collects those comparing a date column with
 * a time of day in a way SQLite and MySQL answer differently. A date column
 * holds '2026-03-01'; a Carbon value is bound as '2026-03-01 00:00:00'. MySQL
 * reads both as the same day, SQLite compares the text and puts the date first,
 * so ">= start" loses the first day and "< start" gains it.
 *
 * Upper bounds ("<= end") may carry a time: both databases then keep the day.
 */
final class TimedDateBounds
{
    /** @var list<string> */
    public array $found = [];

    /** @var array<string, true> */
    private array $dateColumns = [];

    public static function watch(): self
    {
        $watch = new self;

        // Read before listening, so the schema queries aren't looked at.
        $watch->dateColumns = self::dateColumns();

        DB::listen(fn (QueryExecuted $query) => $watch->look($query));

        return $watch;
    }

    private function look(QueryExecuted $query): void
    {
        $offset = 0;

        foreach (array_values($query->bindings) as $binding) {
            $position = strpos($query->sql, '?', $offset);

            if ($position === false) {
                return;
            }

            $before = substr($query->sql, 0, $position);
            $offset = $position + 1;

            if (! self::hasTimeOfDay($binding) || preg_match('/["`]?(\w+)["`]?\s*(>=|<|=|between)\s*$/i', $before, $match) !== 1) {
                continue;
            }

            // An UPDATE's "set x = ?" stores a value; it compares nothing.
            if (isset($this->dateColumns[$match[1]]) && ! (str_starts_with($query->sql, 'update') && ! str_contains($before, ' where '))) {
                $value = $binding instanceof DateTimeInterface ? $binding->format('Y-m-d H:i:s') : $binding;
                $this->found[] = "{$match[1]} {$match[2]} '{$value}' in: {$query->sql}";
            }
        }
    }

    private static function hasTimeOfDay(mixed $binding): bool
    {
        return $binding instanceof DateTimeInterface
            || (is_string($binding) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $binding) === 1);
    }

    /**
     * Columns of type date, by name, leaving out any name that is a date and
     * time in another table.
     *
     * @return array<string, true>
     */
    private static function dateColumns(): array
    {
        $dates = [];
        $others = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            foreach (Schema::getColumns($table) as $column) {
                if ($column['type_name'] === 'date') {
                    $dates[$column['name']] = true;
                } else {
                    $others[$column['name']] = true;
                }
            }
        }

        return array_diff_key($dates, $others);
    }
}
