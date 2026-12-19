<?php

namespace App\Support\Api;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Query parameters the API reads as one value (`?status=`, `?bill_type=`,
 * `?since=`). Sent as an array (`?status[]=posted`) one can't be read as text,
 * which used to end in a 500. It is the client's mistake: a 422 naming the
 * parameter. A single value is left to the parameter's own rules, lenient or not.
 */
final class SingleValueParameters
{
    /**
     * @throws ValidationException
     */
    public static function refuseArrays(Request $request, string ...$names): void
    {
        foreach ($names as $name) {
            if (is_array($request->query($name))) {
                throw ValidationException::withMessages([
                    $name => __('The :parameter parameter takes a single value.', ['parameter' => $name]),
                ]);
            }
        }
    }
}
