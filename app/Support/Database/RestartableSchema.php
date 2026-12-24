<?php

namespace App\Support\Database;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Schema facade for a migration, which has to survive being stopped half
 * way: the same, except for create() and table(). (Larastan learns a model's
 * columns from the calls on that facade, and takes these for them.)
 *
 * A migration is several statements, more on MySQL than it looks (a new table's
 * foreign keys and indexes are each one), and neither MySQL nor SQLite takes
 * them back when the process is killed: a deploy timeout, a full disk, a
 * restart. The migration is not recorded as run, so the next `migrate` starts
 * it again, and Laravel's own two then stop at the first column that is already
 * there. These leave out whatever is done ({@see RestartableBlueprint}), so it
 * goes on from where it stopped.
 *
 * Every migration since 1.5.8 is stopped and run again after each of its
 * statements in RestartableMigrationsTest, which a new one joins by itself. The
 * rest of a migration has to bear repeating too: write a data step so that it
 * finds nothing left to do the second time.
 */
final class RestartableSchema extends Schema
{
    /**
     * @param  Closure(Blueprint): void  $definition
     */
    public static function create(string $table, Closure $definition): void
    {
        self::table($table, function (Blueprint $blueprint) use ($definition): void {
            $blueprint->create();
            $definition($blueprint);
        });
    }

    /**
     * @param  Closure(Blueprint): void  $changes
     */
    public static function table(string $table, Closure $changes): void
    {
        (new RestartableBlueprint(self::getConnection(), $table, $changes))->build();
    }
}
