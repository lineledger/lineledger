<?php

namespace App\Services\Posting;

use Illuminate\Database\Eloquent\Model;

/**
 * The number a form suggested for the document it is about to save, when the
 * person left it as it was. {@see DocumentNumberGenerator} hands that one out
 * if it is still free, and otherwise the next.
 *
 * One per request, and each number is asked for once.
 */
final class SuggestedNumbers
{
    /** @var array<class-string<Model>, string> */
    private array $numbers = [];

    /** @param class-string<Model> $modelClass */
    public function prefer(string $modelClass, string $number): void
    {
        $this->numbers[$modelClass] = $number;
    }

    /** @param class-string<Model> $modelClass */
    public function take(string $modelClass): ?string
    {
        $number = $this->numbers[$modelClass] ?? null;
        unset($this->numbers[$modelClass]);

        return $number;
    }
}
