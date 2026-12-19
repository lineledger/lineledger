<?php

namespace App\Http\Api;

use Illuminate\Validation\ValidationException;

/**
 * The kinds of exact-match filter a /api/v1 list declares in ListConfig, and
 * how each reads its query value. Unlike `status` and `sort`, which ignore
 * what they don't recognise, a filter refuses a value it can't use (422 on
 * that parameter): a lookup such as `?email=` that silently matched every
 * record would hand a sync the wrong one.
 */
enum ListFilter: string
{
    /** One of an enum's values, or several separated by commas. */
    case Enum = 'enum';

    /** `true` or `false` (`1` and `0` are read the same way). */
    case Boolean = 'boolean';

    /** A record id. */
    case Id = 'id';

    /** The whole value, ignoring letter case. */
    case Text = 'text';

    /**
     * The query value as the filter compares it: a list of enum values, a
     * boolean, an id or a string.
     *
     * @param  list<string>  $allowed  the enum's values (Enum only)
     * @return list<string>|bool|int|string
     *
     * @throws ValidationException
     */
    public function parse(string $name, mixed $raw, array $allowed = []): array|bool|int|string
    {
        // Query strings arrive as text; `?type[]=…` is an array and no filter takes one.
        $value = is_scalar($raw) ? trim((string) $raw) : (is_array($raw) ? null : '');

        return match ($this) {
            self::Enum => $this->enumValues($name, $value, $allowed),
            self::Boolean => match ($value === null ? '' : strtolower($value)) {
                'true', '1' => true,
                'false', '0' => false,
                default => throw self::invalid($name, __('The :filter filter must be true or false.', ['filter' => $name])),
            },
            self::Id => $value !== null && ctype_digit($value) && strlen($value) <= 18 && (int) $value > 0
                ? (int) $value
                : throw self::invalid($name, __('The :filter filter must be a record id: a whole number above zero.', ['filter' => $name])),
            self::Text => match (true) {
                $value === null => throw self::invalid($name, __('The :filter filter takes a single value.', ['filter' => $name])),
                $value === '' => throw self::invalid($name, __('The :filter filter needs a value to match. Leave it out to list everything.', ['filter' => $name])),
                default => $value,
            },
        };
    }

    /**
     * @param  list<string>  $allowed
     * @return list<string>
     */
    private function enumValues(string $name, ?string $value, array $allowed): array
    {
        $values = $value === null ? [] : array_map(trim(...), explode(',', $value));

        if ($values === [] || array_diff($values, $allowed) !== []) {
            throw self::invalid($name, __('The :filter filter must be one of: :values. Separate several with commas.', [
                'filter' => $name,
                'values' => implode(', ', $allowed),
            ]));
        }

        return array_values(array_unique($values));
    }

    private static function invalid(string $name, string $message): ValidationException
    {
        return ValidationException::withMessages([$name => $message]);
    }
}
