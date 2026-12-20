<?php

namespace App\Support\Translation;

use Illuminate\Support\Facades\App;

/**
 * Words that are both a button (the verb) and a status. English uses one word
 * for the two; French needs "Annuler" for the Void button and "Annulé" for the
 * status, which also agrees with its document: une facture annulée, un chèque
 * annulé. The status has keys of its own here, and English prints the plain word.
 */
final class StatusCopy
{
    /**
     * @param  bool  $feminine  the document's gender in French (facture, dépense, déclaration…)
     */
    public static function void(bool $feminine = false): string
    {
        return self::inContext('Void', $feminine ? __('Void (status, feminine)') : __('Void (status)'));
    }

    /**
     * A bank line that is already in the books. "Duplicate" on its own is the
     * button that copies a document, "Dupliquer".
     */
    public static function duplicate(): string
    {
        return self::inContext('Duplicate', __('Duplicate (status)'));
    }

    /**
     * Reasons stored in English on a record and translated when they are shown.
     *
     * @return list<string>
     */
    public static function storedReasons(): array
    {
        return [
            // App\Actions\Membership\SaveMember
            __('Membership auto-renew turned off.'),
        ];
    }

    /** The key names its context, so English prints the plain word. */
    private static function inContext(string $english, string $translated): string
    {
        return str_starts_with(App::getLocale(), 'fr') ? $translated : $english;
    }
}
