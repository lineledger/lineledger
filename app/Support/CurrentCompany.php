<?php

namespace App\Support;

use App\Models\Company;
use Closure;

/**
 * The organization tenant-scoped models read and write, outside a request.
 * Requests get theirs from middleware; jobs and console code bind one for as
 * long as they need it and put back whatever was bound before.
 */
final class CurrentCompany
{
    /**
     * Run `$callback` with `$company` bound as the current organization.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function during(Company $company, Closure $callback): mixed
    {
        $previous = app()->bound('current_company') ? app('current_company') : null;
        app()->instance('current_company', $company);

        try {
            return $callback();
        } finally {
            if ($previous !== null) {
                app()->instance('current_company', $previous);
            } else {
                app()->forgetInstance('current_company');
            }
        }
    }

    /** Unbind it: nothing carries over from one queued job to the next. */
    public static function forget(): void
    {
        app()->forgetInstance('current_company');
    }
}
