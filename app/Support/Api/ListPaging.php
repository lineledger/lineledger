<?php

namespace App\Support\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\ValidationException;

/**
 * The paging parameters every v1 list reads. A page or cursor no list could
 * have given is the client's mistake: a 422 naming the parameter, where the
 * database would otherwise fail on it.
 */
final class ListPaging
{
    /**
     * The most digits a page number may have, so that the offset it comes to,
     * at the largest page size (500), still fits the database's integers.
     */
    private const int MAX_PAGE_DIGITS = 16;

    /**
     * `page` and `per_page`. Text that is no number keeps its lenient reading
     * (the first page).
     *
     * @throws ValidationException
     */
    public static function check(Request $request): void
    {
        SingleValueParameters::refuseArrays($request, 'page', 'per_page');

        $page = ltrim(trim((string) $request->query('page', '')), '+0');

        if (ctype_digit($page) && strlen($page) > self::MAX_PAGE_DIGITS) {
            throw ValidationException::withMessages(['page' => __('The page parameter is too large.')]);
        }
    }

    /**
     * `cursor`, on a list ordered by a timestamp and then the id: it must be
     * one such a list returned, which carries both.
     *
     * @throws ValidationException
     */
    public static function checkCursor(Request $request, string $timestampColumn, string $idColumn): void
    {
        SingleValueParameters::refuseArrays($request, 'cursor');

        $raw = (string) $request->query('cursor', '');

        if ($raw === '') {
            return;
        }

        $position = Cursor::fromEncoded($raw)?->toArray() ?? [];

        if (! self::isTimestamp($position[$timestampColumn] ?? null) || ! is_int($position[$idColumn] ?? null)) {
            throw ValidationException::withMessages([
                'cursor' => __('The cursor parameter is not valid. Send the next_cursor of the previous page unchanged.'),
            ]);
        }
    }

    private static function isTimestamp(mixed $value): bool
    {
        return is_string($value) && CarbonImmutable::hasFormat($value, 'Y-m-d H:i:s');
    }
}
