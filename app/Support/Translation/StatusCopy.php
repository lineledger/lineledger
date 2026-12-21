<?php

namespace App\Support\Translation;

use Illuminate\Support\Facades\App;

/**
 * Words English uses for two things that French tells apart. "Void" is a button
 * (the verb, "Annuler") and a status ("Annulé"), which also agrees with its
 * document: une facture annulée, un chèque annulé. The second meaning has keys
 * of its own, and English prints the plain word.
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

    /**
     * The key names its context, as in __('Void (status)'), so English prints
     * the plain word instead.
     */
    public static function inContext(string $english, string $translated): string
    {
        return str_starts_with(App::getLocale(), 'fr') ? $translated : $english;
    }
}
