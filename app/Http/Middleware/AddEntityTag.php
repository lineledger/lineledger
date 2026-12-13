<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `ETag: "<row_version>"` on every successful API response that carries one
 * record (`data` is an object with a row_version): show, create, update and
 * actions. Send it back as If-Match to make a write conditional
 * (CheckIfMatch). Lists carry each row's row_version in the body instead.
 */
class AddEntityTag
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->isSuccessful() && ! $response->headers->has('ETag') && str_contains((string) $response->headers->get('Content-Type'), 'json')) {
            // Any JSON body: a JsonResponse, or an idempotent replay's stored one.
            $body = $response instanceof JsonResponse ? $response->getData(true) : json_decode((string) $response->getContent(), true);
            $data = is_array($body) ? ($body['data'] ?? null) : null;

            if (is_array($data) && ! array_is_list($data) && is_int($data['row_version'] ?? null)) {
                $response->headers->set('ETag', self::tag($data['row_version']));
            }
        }

        return $response;
    }

    public static function tag(int $rowVersion): string
    {
        return '"'.$rowVersion.'"';
    }
}
