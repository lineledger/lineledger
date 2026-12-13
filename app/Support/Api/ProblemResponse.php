<?php

namespace App\Support\Api;

use App\Support\Http\CanonicalUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Builds every /api/v1 error as an RFC 9457 problem object, keeping v1's
 * `message` member (always equal to `detail`) for clients written before it:
 *
 *   { "type": "https://…/docs/api/problems/period-locked", "title": "Period locked",
 *     "status": 422, "detail": "…", "message": "…" }
 *
 * Extension members (`errors`, `blockers`) come after. The type URI is built on
 * APP_URL, never the request's host. The response is application/problem+json
 * only when the client's Accept asks for it, so v1 clients that check for
 * application/json keep working; v2 makes problem+json the default.
 */
final class ProblemResponse
{
    public const string MEDIA_TYPE = 'application/problem+json';

    /**
     * @param  array<string, mixed>  $extensions  e.g. ['errors' => …] or ['blockers' => …]
     * @param  array<string, string>  $headers
     */
    public static function make(ProblemType $type, string $detail, array $extensions = [], array $headers = [], ?int $status = null, ?Request $request = null): JsonResponse
    {
        $status ??= $type->status();
        $request ??= request();

        $body = [
            'type' => self::typeUri($type),
            'title' => $type->title(),
            'status' => $status,
            'detail' => $detail,
            'message' => $detail,
        ] + $extensions;

        $response = new JsonResponse($body, $status, $headers, JSON_UNESCAPED_SLASHES);

        if (self::wantsProblemJson($request)) {
            $response->headers->set('Content-Type', self::MEDIA_TYPE);
        }

        return $response;
    }

    public static function typeUri(ProblemType $type): string
    {
        return CanonicalUrl::route('docs.api.problem', ['problem' => $type->value]);
    }

    private static function wantsProblemJson(Request $request): bool
    {
        return str_contains(strtolower((string) $request->headers->get('Accept', '')), self::MEDIA_TYPE);
    }
}
