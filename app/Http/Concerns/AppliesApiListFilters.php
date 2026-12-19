<?php

namespace App\Http\Concerns;

use App\Support\Api\IsoTimestamp;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Shared list-endpoint behavior: status / date-range / search filtering,
 * whitelisted sorting, and capped pagination. Configured per resource via the
 * `$config` array:
 *
 *   [
 *     'date_column'    => 'invoice_date',          // for ?from / ?to
 *     'status_column'  => 'status',                // for ?status
 *     'search'         => ['invoice_no', 'memo'],  // for ?search (LIKE)
 *     'search_scopes'  => ['memo' => fn (Builder $q) => …],  // optional: the
 *                         rows a search column may match on, when the caller
 *                         can't read that column on every row
 *     'sortable'       => ['invoice_date', 'invoice_no', 'total_cents'],
 *     'default_sort'   => ['id', 'desc'],
 *   ]
 *
 * `?updated_since=<ISO 8601>` turns a list into a sync feed: only records
 * changed at or after that moment, oldest change first (updated_at, then id),
 * paged by an opaque `cursor` instead of page numbers; `sort` is ignored.
 */
trait AppliesApiListFilters
{
    /** Request attribute: this list is an updated_since feed, paged by cursor. */
    private const string SYNC_ATTRIBUTE = 'api.list.sync';

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, mixed>  $config
     * @return Builder<TModel>
     */
    protected function applyApiListFilters(Builder $query, Request $request, array $config): Builder
    {
        if (($statusColumn = $config['status_column'] ?? 'status') && $request->filled('status')) {
            $query->where($statusColumn, $request->string('status'));
        }

        if (($dateColumn = $config['date_column'] ?? null)) {
            if ($request->filled('from')) {
                $query->whereDate($dateColumn, '>=', $request->date('from'));
            }
            if ($request->filled('to')) {
                $query->whereDate($dateColumn, '<=', $request->date('to'));
            }
        }

        $searchColumns = $config['search'] ?? [];
        if ($searchColumns !== [] && $request->filled('search')) {
            $term = '%'.$request->string('search').'%';
            $scopes = $config['search_scopes'] ?? [];
            $query->where(function (Builder $q) use ($searchColumns, $scopes, $term): void {
                foreach ($searchColumns as $column) {
                    $scope = $scopes[$column] ?? null;

                    if ($scope === null) {
                        $q->orWhere($column, 'like', $term);
                    } else {
                        $q->orWhere(fn (Builder $readable) => $scope($readable->where($column, 'like', $term)));
                    }
                }
            });
        }

        if ($request->has('updated_since')) {
            $since = IsoTimestamp::toDatabase((string) $request->query('updated_since', ''), 'updated_since');
            $model = $query->getModel();

            $query->where($model->qualifyColumn('updated_at'), '>=', $since)
                ->orderBy($model->qualifyColumn('updated_at'))
                ->orderBy($model->qualifyColumn('id'));

            $request->attributes->set(self::SYNC_ATTRIBUTE, true);

            return $query;
        }

        $sortable = $config['sortable'] ?? [];
        $sort = $request->string('sort')->toString();
        if ($sort !== '' && in_array($sort, $sortable, true)) {
            $direction = strtolower($request->string('direction')->toString()) === 'asc' ? 'asc' : 'desc';
            $query->orderBy($sort, $direction);
        } else {
            [$column, $direction] = $config['default_sort'] ?? ['id', 'desc'];
            $query->orderBy($column, $direction);
        }

        return $query;
    }

    /**
     * Paginate with a caller-controlled, capped page size: by page number, or
     * by cursor for an `updated_since` sync feed.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return LengthAwarePaginator<int, TModel>|CursorPaginator<int, TModel>
     */
    protected function paginateApi(Builder $query, Request $request, int $default = 25, int $max = 100): LengthAwarePaginator|CursorPaginator
    {
        $perPage = (int) $request->integer('per_page', $default);
        $perPage = max(1, min($perPage, $max));

        if ($request->attributes->get(self::SYNC_ATTRIBUTE) === true) {
            return $query->cursorPaginate($perPage)->withQueryString();
        }

        return $query->paginate($perPage)->withQueryString();
    }
}
