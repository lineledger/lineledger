<?php

namespace App\Support\Translation;

use Closure;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Support\Stringable;
use Illuminate\Translation\Translator;

/**
 * Laravel's translator, except that a value ending in a period closes the
 * sentence it ends: "Log in to :company." with "Demo Company Inc." reads
 * "Log in to Demo Company Inc.", not "Inc..".
 *
 * Only the period written straight after the placeholder is dropped, and only
 * when nothing but the end, a space or closing punctuation follows it, so an
 * ellipsis or a dotted name (":host.example") keeps its own. The value itself
 * is never touched: it may be escaped, or HTML.
 */
class SentenceTranslator extends Translator
{
    /**
     * @param  string  $line
     * @param  array<string, mixed>  $replace
     * @return string
     */
    protected function makeReplacements($line, array $replace)
    {
        foreach ($replace as $key => $value) {
            if ($value instanceof Closure || ! $this->endsInPeriod($value)) {
                continue;
            }

            $forms = array_map(
                static fn (string $form): string => preg_quote($form, '/'),
                [(string) $key, Str::ucfirst((string) $key), Str::upper((string) $key)],
            );

            $line = preg_replace('/(:(?:'.implode('|', $forms).'))\.(?![\w.])/u', '$1', $line) ?? $line;
        }

        return parent::makeReplacements($line, $replace);
    }

    /** Closing tags after the period don't hide it: "<strong>Demo Inc.</strong>". */
    private function endsInPeriod(mixed $value): bool
    {
        return (is_string($value) || $value instanceof HtmlString || $value instanceof Stringable)
            && preg_match('/\.(?:<\/[a-z][a-z0-9]*>)*$/iD', (string) $value) === 1;
    }
}
