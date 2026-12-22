<?php

namespace App\Support\Text;

/**
 * Tidies a sentence that names something. A name that ends in a period
 * ("Demo Company Inc.") closes the sentence it ends by itself, so the
 * sentence's own period after it is dropped: "Inc.", not "Inc..".
 *
 * It works on the finished, translated sentence, since a translation may put
 * the name somewhere else. The result is plain text, not yet escaped.
 */
final class Sentence
{
    public static function naming(string $name, string $sentence): string
    {
        return str_ends_with($name, '.')
            ? str_replace($name.'.', $name, $sentence)
            : $sentence;
    }
}
