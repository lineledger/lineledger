<?php

namespace App\Rules;

use App\Http\Requests\Api\V1\SalesLineRules;
use App\Support\Money;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Validates a form line's quantity against its unit price: together they may
 * come to no more than the API lets one line come to. A price on its own can
 * pass {@see MoneyString} and still be too large to multiply by a quantity in
 * the integers the line maths is done in. The forms ask problem() while the
 * line is typed too (LineAmountCheck), before it is worked out.
 */
class LineAmountFits implements DataAwareRule, ValidationRule
{
    /** The largest quantity any document's quantity column holds. */
    private const float MAX_QUANTITY = 99_999_999_999.9999;

    /** @var array<string, mixed> */
    private array $data = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $price = data_get($this->data, preg_replace('/quantity$/', 'unit_price', $attribute));
        $problem = self::problem((string) $value, Money::tryFromString(trim((string) $price))->cents ?? 0);

        if ($problem !== null) {
            $fail($problem);
        }
    }

    /**
     * What is wrong with the size of a line, or null. The quantity is read as
     * TaxCalculator reads it, to four decimals; the amount is worked out from
     * there in decimals, so it is exact and can't overflow.
     */
    public static function problem(string $quantity, int $unitPriceCents, int $mostCents = SalesLineRules::MAX_LINE_CENTS): ?string
    {
        $read = (float) $quantity;

        [$quantityTooLarge, $amountTooLarge] = self::messages();

        if (abs($read) > self::MAX_QUANTITY) {
            return $quantityTooLarge;
        }

        $amount = ltrim(bcmul(number_format($read, 4, '.', ''), (string) $unitPriceCents, 4), '-');

        return bccomp($amount, (string) $mostCents, 4) === 1 ? $amountTooLarge : null;
    }

    /**
     * The messages problem() gives, to tell them from a field's other errors.
     *
     * @return array{0: string, 1: string}
     */
    public static function messages(): array
    {
        return [
            __('The quantity is too large.'),
            __('Quantity times price comes to more than 9,999,999,999.99, the most one line can be.'),
        ];
    }
}
