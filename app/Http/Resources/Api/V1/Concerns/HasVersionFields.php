<?php

namespace App\Http\Resources\Api\V1\Concerns;

use Carbon\CarbonInterface;

/**
 * The fields every API resource ends with: `row_version` (also the ETag) and
 * the record's created_at / updated_at in UTC. updated_at moves with
 * row_version, which is what `updated_since` syncs on.
 */
trait HasVersionFields
{
    /**
     * @return array{row_version: int, created_at: ?string, updated_at: ?string}
     */
    protected function versionFields(): array
    {
        return [
            'row_version' => (int) ($this->resource->row_version ?? 1),
            'created_at' => self::utcTimestamp($this->resource->created_at),
            'updated_at' => self::utcTimestamp($this->resource->updated_at),
        ];
    }

    private static function utcTimestamp(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->copy()->utc()->toIso8601String() : null;
    }
}
