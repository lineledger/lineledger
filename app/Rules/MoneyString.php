<?php

namespace App\Rules;

use App\Support\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Validates that a string can be parsed by {@see Money::fromString} so that
 * persistence paths never hand unparseable input to the strict parser and 500.
 * An empty string passes (use alongside `required`/`nullable` to control that);
 * anything non-empty must parse cleanly, e.g. "100", "1,234.56", "-12.34".
 * MoneyString::notNegative() also refuses the last one, for a field where an
 * amount below zero means nothing.
 */
class MoneyString implements ValidationRule
{
    public function __construct(private readonly bool $allowsNegative = true) {}

    public static function notNegative(): self
    {
        return new self(allowsNegative: false);
    }

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ((string) $value === '') {
            return;
        }

        $money = Money::tryFromString((string) $value);

        if ($money === null) {
            $fail(__('Enter a valid amount, e.g. 100.00.'));
        } elseif (! $this->allowsNegative && $money->isNegative()) {
            $fail(__('Enter an amount of zero or more.'));
        }
    }
}
