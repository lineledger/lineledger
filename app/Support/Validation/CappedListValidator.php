<?php

namespace App\Support\Validation;

use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationRuleParser;
use Illuminate\Validation\Validator;

/**
 * The validator the whole app uses, which refuses a list longer than its own
 * rules allow before it looks at what is in the list.
 *
 * Laravel works the other way round. Given `'lines' => ['array', 'max:1000']`
 * and `'lines.*.account_id' => […]`, it first writes out the second rule once
 * for every line sent, and only then finds there are too many: 50,000 empty
 * invoice lines, 150 KB of JSON, took 600 MB and fifteen seconds to be refused,
 * or a 500 where PHP may not use that much.
 *
 * Here the cap is read from the list's own rules (`max`, `size` or `between`)
 * and compared first. Over it, the rules for what is inside the list are left
 * out, and so are the after() hooks, which go through the lines as well. The
 * list then fails its cap as it always has, with the same field, message and
 * status. Within it, nothing differs from Laravel's validator.
 *
 * AppServiceProvider makes the validation factory build this one, so a form
 * request, `$request->validate()` and a Livewire form are all covered without
 * doing anything. What they have to do is give the list a cap:
 * CappedListRulesTest fails on an API request that checks the items of a list
 * without one.
 */
class CappedListValidator extends Validator
{
    /** Whether a list in the data is over its cap. */
    private bool $overCap = false;

    /** @var array<array-key, mixed> The rules for what is inside a list over its cap, not applied so far. */
    private array $leftOut = [];

    /**
     * The most items $rules let a list have, or null when they set no limit.
     *
     * @param  mixed  $rules  one attribute's rules: a string, an array, or a rule object
     */
    public static function capOf(mixed $rules): ?int
    {
        $caps = [];

        foreach (is_string($rules) ? explode('|', $rules) : Arr::wrap($rules) as $rule) {
            if (! is_string($rule) && ! is_array($rule)) {
                continue;
            }

            [$name, $parameters] = ValidationRuleParser::parse($rule);

            $cap = match ($name) {
                'Max', 'Size' => $parameters[0] ?? null,
                'Between' => $parameters[1] ?? null,
                default => null,
            };

            if (is_numeric($cap)) {
                $caps[] = (int) $cap;
            }
        }

        return $caps === [] ? null : min($caps);
    }

    /**
     * @return $this
     */
    public function setRules(array $rules)
    {
        $this->overCap = false;
        $this->leftOut = [];

        return parent::setRules($rules);
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $rules
     */
    public function addRules($rules)
    {
        foreach (ValidationRuleParser::filterConditionalRules($this->rulesOfLists($rules), $this->data) as $list => $listRules) {
            $cap = self::capOf($listRules);

            if ($cap === null || ! $this->isLongerThan((string) $list, $cap)) {
                continue;
            }

            $this->overCap = true;
            $inside = array_filter($rules, fn (int|string $attribute): bool => str_starts_with((string) $attribute, $list.'.'), ARRAY_FILTER_USE_KEY);
            $rules = array_diff_key($rules, $inside);
            $this->leftOut += $inside;
        }

        parent::addRules($rules);
    }

    public function passes()
    {
        if (! $this->overCap) {
            return parent::passes();
        }

        $after = $this->after;
        $this->after = [];

        try {
            if (! parent::passes()) {
                return false;
            }
        } finally {
            $this->after = $after;
        }

        // Over its cap and still no error: another rule excluded the list, which
        // is out of the data now. Where it was one of several (`orders.*.lines`)
        // the others stay, so the rules left out for all of them apply again.
        parent::addRules($this->leftOut);
        $this->overCap = false;
        $this->leftOut = [];

        return parent::passes();
    }

    /**
     * The rules of every attribute that other rules look inside.
     *
     * @param  array<array-key, mixed>  $rules
     * @return array<array-key, mixed>
     */
    private function rulesOfLists(array $rules): array
    {
        $parents = [];

        foreach (array_keys($rules) as $attribute) {
            $attribute = (string) $attribute;

            for ($dot = strpos($attribute, '.'); $dot !== false; $dot = strpos($attribute, '.', $dot + 1)) {
                $parents[substr($attribute, 0, $dot)] = true;
            }
        }

        return array_intersect_key($rules, $parents);
    }

    /**
     * Whether what was sent for $list has more than $cap items. A list inside
     * another (`orders.*.lines`) is too long when any of them is.
     */
    private function isLongerThan(string $list, int $cap): bool
    {
        $values = str_contains($list, '*') ? data_get($this->data, $list, []) : [Arr::get($this->data, $list)];

        foreach (is_array($values) ? $values : [] as $value) {
            if (is_array($value) && count($value) > $cap) {
                return true;
            }
        }

        return false;
    }
}
