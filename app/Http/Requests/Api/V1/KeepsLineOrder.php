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
 * The order restored is the order of the request body, not of the keys:
 * `lines` sent as a JSON object (`{"3": …, "1": …}`) keeps the order its
 * members were written in, which is also the order the total checks read.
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
        $sent = $this->input('lines');

        if (is_array($validated['lines'] ?? null) && is_array($sent)) {
            $ordered = [];

            foreach (array_keys($sent) as $position) {
                if (array_key_exists($position, $validated['lines'])) {
                    $ordered[$position] = $validated['lines'][$position];
                }
            }

            // Nothing is validated that wasn't sent, but never drop a line.
            $validated['lines'] = $ordered + $validated['lines'];
        }

        return data_get($validated, $key, $default);
    }
}
