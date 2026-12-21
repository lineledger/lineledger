<?php

namespace Tests\Support\Reporting;

use App\Support\Reporting\DateBounds;
use DateTimeInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Watches the queries that run and collects those comparing a date column in a
 * way SQLite and MySQL answer differently. On SQLite a date column holds either
 * '2026-03-01' or, given a date object, '2026-03-01 00:00:00', and compares them
 * as text, where the plain date comes first. MySQL reads both as the same day.
 *
 * - A bound with a time of day loses the first day of ">= start" and adds it to
 *   "< start", for rows that hold the plain date.
 * - A plain date loses the last day of "<= end" and adds it to "> end", for rows
 *   that hold a time of day.
 *
 * {@see DateBounds} gives bounds that hold for both.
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

            $pattern = match (true) {
                self::hasTimeOfDay($binding) => '/["`]?(\w+)["`]?\s*(>=|<|=|between)\s*$/i',
                self::isPlainDate($binding) => '/["`]?(\w+)["`]?\s*(<=|>|between \? and)\s*$/i',
                default => null,
            };

            if ($pattern === null || preg_match($pattern, $before, $match) !== 1) {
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

    private static function isPlainDate(mixed $binding): bool
    {
        return is_string($binding) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $binding) === 1;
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
