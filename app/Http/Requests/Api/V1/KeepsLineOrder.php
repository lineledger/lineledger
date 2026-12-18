<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Keeps a document's lines in the order the client sent them.
 *
 * Laravel builds validated() one rule at a time, so a line that leaves out the
 * first rule's field (a line with no `description`, say) is only added once a
 * later rule names it, after every line that did send that field. The Actions
 * number lines in the order they arrive, so the document was saved with its
 * lines shuffled; with a Subtotal or a percentage Discount line, which work on
 * the lines above them, that changed its amounts too.
 *
 * @mixin FormRequest
 */
trait KeepsLineOrder
{
    /**
     * @param  array<int, string>|int|string|null  $key
     * @param  mixed  $default
     * @return mixed
     */
    public function validated($key = null, $default = null)
    {
        $validated = parent::validated();

        if (is_array($validated['lines'] ?? null)) {
            ksort($validated['lines']);
        }

        return data_get($validated, $key, $default);
    }
}
