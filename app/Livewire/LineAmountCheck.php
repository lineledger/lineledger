<?php

namespace App\Livewire;

use App\Rules\LineAmountFits;
use Livewire\Component;

/**
 * For forms that work out a line's amount as it is typed: says on the line that
 * its quantity times its price is too much for one line, and takes that back
 * once it fits. A line that doesn't fit must not be worked out. The save checks
 * it again with the LineAmountFits rule on lines.*.quantity, whose error has the
 * same key; <x-line-amount-error /> shows either.
 */
final class LineAmountCheck
{
    public static function fits(Component $form, int $line, string $quantity, int $unitPriceCents): bool
    {
        $key = "lines.{$line}.quantity";
        $problem = LineAmountFits::problem($quantity, $unitPriceCents);
        $shown = array_values($form->getErrorBag()->get($key));
        $errors = array_values(array_diff($shown, LineAmountFits::messages()));

        if ($problem !== null) {
            $errors[] = $problem;
        }

        if ($shown !== $errors) {
            $form->resetErrorBag($key);

            foreach ($errors as $error) {
                $form->addError($key, $error);
            }
        }

        return $problem === null;
    }
}
