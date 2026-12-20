<?php

namespace App\Rules;

use App\Support\Security\IdentityConfirmation;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;

/**
 * The signed-in person's own password, as asked for when they change it. Laravel's
 * `current_password` compares as often as it is asked; this one shares the tries
 * of every other password prompt ({@see IdentityConfirmation::knowsPassword()}).
 */
class CurrentPassword implements ValidationRule
{
    public function validate(string $attribute, #[\SensitiveParameter] mixed $value, Closure $fail): void
    {
        if (! IdentityConfirmation::knowsPassword(Auth::user(), is_string($value) ? $value : '')) {
            $fail(IdentityConfirmation::passwordRefusal(Auth::user()));
        }
    }
}
