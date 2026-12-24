<?php

namespace App\Http\Concerns;

use App\Http\Api\ListFilter;
use App\Support\Api\IsoTimestamp;
use App\Support\Api\ListPaging;
use App\Support\Api\SingleValueParameters;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Shared list-endpoint behavior: status / date-range / search filtering,
 * exact-match filters, whitelisted sorting, and capped pagination. Configured
 * per resource via the `$config` array (see App\Http\Api\ListConfig):
 *
 *   [
 *     'date_column'    => 'invoice_date',          // for ?from / ?to
 *     'status_column'  => 'status',                // for ?status
 *     'search'         => ['invoice_no', 'memo'],  // for ?search (LIKE)
 *     'filters'        => ['contact_id' => ['kind' => ListFilter::Id, 'values' => []]],
 *     'search_scopes'  => ['memo' => fn (Builder $q) => …],  // optional: the
 *                         rows a search column may match on, when the caller
 *                         can't read that column on every row
 *     'sortable'       => ['invoice_date', 'invoice_no', 'total_cents'],
 *     'default_sort'   => ['id', 'desc'],
 *   ]
 *
 * A filter is named after its column and matches it exactly; a value it can't
 * use is a 422 on that parameter, where `status` and `sort` stay lenient.
 *
 * `?updated_since=<ISO 8601>` turns a list into a sync feed: only records
 * changed at or after that moment, oldest change first (updated_at, then id),
 * paged by an opaque `cursor` instead of page numbers; `sort` is ignored.
 */
trait AppliesApiListFilters
{
    /** Request attribute: this list is an updated_since feed, paged by cursor. */
    private const string SYNC_ATTRIBUTE = 'api.list.sync';

    /** The parameters every list reads as one value. */
    private const array SINGLE_VALUE_PARAMETERS = ['status', 'from', 'to', 'search', 'sort', 'direction', 'updated_since', 'per_page'];

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, mixed>  $config
     * @return Builder<TModel>
     */
    protected function applyApiListFilters(Builder $query, Request $request, array $config): Builder
    {
        $this->refuseArrayParameters($request);
        $this->applyExactFilters($query, $request, $config['filters'] ?? []);

        if (($statusColumn = $config['status_column'] ?? 'status') && $request->filled('status')) {
            $query->where($statusColumn, $request->string('status'));
        }

        if (($dateColumn = $config['date_column'] ?? null)) {
            if ($request->filled('from')) {
                $query->whereDate($dateColumn, '>=', $this->listDate($request, 'from'));
            }
            if ($request->filled('to')) {
                $query->whereDate($dateColumn, '<=', $this->listDate($request, 'to'));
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
     * `?status[]=posted` and the like: these parameters are read as text, so
     * an array used to end in a 500. It is the client's mistake: a 422 naming
     * the parameter. A single value keeps each parameter's own, lenient rules.
     */
    private function refuseArrayParameters(Request $request): void
    {
        SingleValueParameters::refuseArrays($request, ...self::SINGLE_VALUE_PARAMETERS);
    }

    /**
     * ?from / ?to as a date. Whatever read as a date before still does; text
     * that doesn't (`from=soon`) used to end in a 500 and is a 422 naming it.
     */
    private function listDate(Request $request, string $name): ?CarbonInterface
    {
        try {
            return $request->date($name);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                $name => __('The :parameter parameter must be a date, such as 2026-05-20.', ['parameter' => $name]),
            ]);
        }
    }

    /**
     * Narrow the list by each declared filter present in the query string.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, array{kind: ListFilter, values: list<string>}>  $filters
     */
    private function applyExactFilters(Builder $query, Request $request, array $filters): void
    {
        foreach ($filters as $name => $filter) {
            // Present but empty (`?email=`) is still a filter, and an invalid one.
            if (! $request->query->has($name)) {
                continue;
            }

            $value = $filter['kind']->parse($name, $request->query($name), $filter['values']);
            $column = $query->qualifyColumn($name);

            match ($filter['kind']) {
                ListFilter::Enum => $query->whereIn($column, $value),
                // LOWER on the column and ASCII-lowercase on the value: the
                // same answer on MySQL (whose collation already ignores case)
                // and on SQLite (which otherwise compares bytes).
                ListFilter::Text => $query->whereRaw('LOWER('.$query->getGrammar()->wrap($column).') = ?', [strtolower((string) $value)]),
                ListFilter::Boolean, ListFilter::Id => $query->where($column, $value),
            };
        }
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
        ListPaging::check($request);

        $perPage = (int) $request->integer('per_page', $default);
        $perPage = max(1, min($perPage, $max));

        if ($request->attributes->get(self::SYNC_ATTRIBUTE) === true) {
            ListPaging::checkCursor($request, $query->qualifyColumn('updated_at'), $query->qualifyColumn('id'));

            return $query->cursorPaginate($perPage)->withQueryString();
        }

        return $query->paginate($perPage)->withQueryString();
    }
}
