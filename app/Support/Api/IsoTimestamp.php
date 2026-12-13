<?php

namespace App\Support\Api;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * A sync timestamp from a query string (`updated_since`, `since`): an ISO 8601
 * date or date-time, UTC unless it carries an offset. Anything else is a
 * validation error on that field. Returned in the app's timezone, formatted
 * as the database stores timestamps, so comparisons behave the same on MySQL
 * and SQLite.
 */
final class IsoTimestamp
{
    private const string PATTERN = '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?)?$/';

    public static function toDatabase(string $value, string $field): string
    {
        try {
            if (preg_match(self::PATTERN, $value) !== 1) {
                throw new \InvalidArgumentException;
            }

            return CarbonImmutable::parse($value, 'UTC')
                ->setTimezone((string) config('app.timezone'))
                ->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            $label = str_replace('_', ' ', $field);

            throw ValidationException::withMessages([
                $field => "The {$label} field must be an ISO 8601 date or date-time, such as 2026-05-20T15:04:05Z.",
            ]);
        }
    }
}
