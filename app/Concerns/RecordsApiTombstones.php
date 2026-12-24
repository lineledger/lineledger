<?php

namespace App\Concerns;

use App\Support\Api\ApiTombstones;
use Illuminate\Database\Eloquent\Model;

/**
 * Leaves a tombstone for GET /api/v1/deletions when the record is deleted
 * (soft or hard), and takes it back if a soft-deleted record is restored.
 */
trait RecordsApiTombstones
{
    public static function bootRecordsApiTombstones(): void
    {
        static::deleted(function (Model $model): void {
            ApiTombstones::record($model);
        });

        if (method_exists(static::class, 'restored')) {
            static::restored(function (Model $model): void {
                ApiTombstones::forget($model);
            });
        }
    }
}
