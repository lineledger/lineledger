<?php

namespace App\Support\Api;

use App\Exceptions\Api\ProblemException;
use App\Http\Middleware\AddEntityTag;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * If-Match on API writes. CheckIfMatch compares the header with the record's
 * row_version when the request starts (a fast 412) and leaves the expectation
 * on the request; ApiController::posting() checks it again inside the write's
 * transaction with the row locked, so a change committed in between can't
 * slip through.
 */
final class Preconditions
{
    /** Request attribute: [Model, list<int>|null] — null means `*`. */
    public const string EXPECTED = 'api.if_match';

    /**
     * The versions an If-Match header accepts: null for `*`, otherwise the
     * strong `"<int>"` tags it lists (weak tags never match, per RFC 9110).
     *
     * @return list<int>|null
     */
    public static function parse(string $header): ?array
    {
        if (trim($header) === '*') {
            return null;
        }

        preg_match_all('/(W\/)?"([^"]*)"/', $header, $matches, PREG_SET_ORDER);

        $versions = [];
        foreach ($matches as $match) {
            if ($match[1] === '' && ctype_digit($match[2])) {
                $versions[] = (int) $match[2];
            }
        }

        return $versions;
    }

    /**
     * @param  list<int>|null  $accepted
     */
    public static function matches(?array $accepted, int $current): bool
    {
        return $accepted === null || in_array($current, $accepted, true);
    }

    public static function failed(int $current): ProblemException
    {
        return new ProblemException(
            ProblemType::PreconditionFailed,
            'The record has changed since you read it: If-Match doesn\'t match its current version. Read it again and reapply your change.',
            headers: ['ETag' => AddEntityTag::tag($current)],
        );
    }

    /**
     * Inside the write's transaction: lock the record and check If-Match again.
     * A deposit's receipts are locked by then (ApiController::posting()).
     */
    public static function recheck(?Request $request = null): void
    {
        $request ??= request();
        $expected = $request->attributes->get(self::EXPECTED);

        if (! is_array($expected)) {
            return;
        }

        [$model, $accepted] = $expected;

        if (! $model instanceof Model || $accepted === null) {
            return;
        }

        self::ensureMet($request, $model, (int) $model->newQueryWithoutScopes()->whereKey($model->getKey())->lockForUpdate()->value('row_version'));
    }

    /**
     * Refuse (412) when the request's If-Match is for $model and doesn't accept
     * the version it has now.
     */
    public static function ensureMet(Request $request, Model $model, int $current): void
    {
        [$expected, $accepted] = $request->attributes->get(self::EXPECTED) ?? [null, null];

        if ($expected instanceof Model && $expected->is($model) && ! self::matches($accepted, $current)) {
            throw self::failed($current);
        }
    }
}
