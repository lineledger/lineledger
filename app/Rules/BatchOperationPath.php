<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The `path` of one operation in a POST /api/v1/batch: what follows /api/v1
 * in the address of the request it stands for, query string included.
 *
 * This is the check on how a path is written: a full URL and `..` are
 * refused, and so is the batch itself (operations would nest without end).
 * The router matches a path after decoding its percent escapes once, so the
 * checks decode it the same way: `/%62atch` is the batch.
 *
 * What a path reaches is not decided here. BatchRunner asks the router when
 * the operation runs, and refuses one that leaves /api/v1 or lands on a route
 * that takes no API key, however it was spelt.
 */
class BatchOperationPath implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        if (! str_starts_with($value, '/') || str_starts_with($value, '//')) {
            $fail('The path must be relative to /api/v1 and start with one slash, such as /invoices or /invoices/901/void. A full URL isn\'t accepted.');

            return;
        }

        if (preg_match('/[\s\x00-\x1F\x7F#\\\\]/', $value) === 1) {
            $fail('The path can\'t contain a space, a control character, a backslash or a # fragment. Percent-encode it as you would in a URL.');

            return;
        }

        $path = rawurldecode(explode('?', $value, 2)[0]);

        if (str_contains($path, '..')) {
            $fail('The path can\'t contain "..".');

            return;
        }

        if ('/'.trim($path, '/') === '/batch') {
            $fail('A batch can\'t contain another batch.');
        }
    }
}
