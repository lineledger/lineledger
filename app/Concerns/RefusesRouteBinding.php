<?php

namespace App\Concerns;

/**
 * For a model that belongs to an organization only through its parent, so no
 * scope stands between an id and another organization's row. Route parameters
 * and model-typed Livewire method parameters resolve a client's value through
 * resolveRouteBinding(); here that finds nothing. Reach the row through its
 * parent instead.
 */
trait RefusesRouteBinding
{
    /**
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): null
    {
        return null;
    }
}
