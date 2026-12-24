<?php

namespace Tests\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;

/**
 * SQLite has no FOR UPDATE and its grammar leaves it out. This writes it as a
 * comment, so the query log shows which reads lock. On MySQL the log has the
 * real thing.
 */
final class ShowsLocks
{
    public static function inQueryLog(): void
    {
        $connection = DB::connection();

        if ($connection->getDriverName() === 'sqlite') {
            $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
            {
                protected function compileLock(Builder $query, $value): string
                {
                    return is_string($value) ? "/* {$value} */" : ($value ? '/* for update */' : '');
                }
            });
        }
    }
}
