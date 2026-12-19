<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionAction;
use App\Models\ApiTombstone;
use App\Models\CompanyApiKey;
use App\Services\Access\PermissionResolver;
use App\Support\Access\ApiRoutePermissionMap;
use App\Support\Api\IsoTimestamp;
use App\Support\Api\SingleValueParameters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /deletions?since=: records deleted at or after `since`, oldest first,
 * paged by cursor — the other half of an `updated_since` sync. Any key may
 * call it; each row is shown only if the key could read that resource (its
 * scopes, and its creator's View permission), so a key never learns about
 * deletions outside what it can see.
 */
class DeletionController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $query = ApiTombstone::query()
            ->whereIn('resource', $this->readableResources())
            ->orderBy('deleted_at')
            ->orderBy('id');

        // `?since[]=…` can't be read as a timestamp: a 422 on since.
        SingleValueParameters::refuseArrays($request, 'since');

        if ($request->has('since')) {
            $query->where('deleted_at', '>=', IsoTimestamp::toDatabase((string) $request->query('since', ''), 'since'));
        }

        $perPage = max(1, min((int) $request->integer('per_page', 100), 500));
        $page = $query->cursorPaginate($perPage)->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (ApiTombstone $tombstone): array => [
                'resource' => $tombstone->resource,
                'id' => $tombstone->resource_id,
                'document_number' => $tombstone->document_number,
                'deleted_at' => $tombstone->deleted_at->copy()->utc()->toIso8601String(),
            ])->all(),
            'meta' => [
                'path' => $page->path(),
                'per_page' => $page->perPage(),
                'next_cursor' => $page->nextCursor()?->encode(),
                'prev_cursor' => $page->previousCursor()?->encode(),
            ],
            'links' => [
                'first' => null,
                'last' => null,
                'prev' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
        ]);
    }

    /**
     * @return list<string>
     */
    private function readableResources(): array
    {
        /** @var CompanyApiKey $key */
        $key = app('current_api_key');
        $permissions = app(PermissionResolver::class)->forApiKey($key, app('current_company'));

        $readable = [];
        foreach (ApiRoutePermissionMap::RESOURCES as $resource => $activity) {
            if ($key->hasAbility("{$resource}:read") && ($permissions === null || $permissions->allows($activity, PermissionAction::View))) {
                $readable[] = $resource;
            }
        }

        return $readable;
    }
}
