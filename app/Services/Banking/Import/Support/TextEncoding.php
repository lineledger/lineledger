<?php

namespace App\Services\Banking\Import\Support;

/**
 * Brings the text of a statement file to UTF-8. Banks and Excel also write
 * Windows-1252 ("Café" as single bytes) and UTF-16, and a line that isn't valid
 * UTF-8 can't be saved at all.
 */
final class TextEncoding
{
    public static function toUtf8(string $content): string
    {
        $encoding = self::detect($content);

        $text = $encoding === 'UTF-8' ? $content : (string) mb_convert_encoding($content, 'UTF-8', $encoding);

        return str_starts_with($text, "\u{FEFF}") ? substr($text, strlen("\u{FEFF}")) : $text;
    }

    private static function detect(string $content): string
    {
        if (str_starts_with($content, "\xFF\xFE")) {
            return 'UTF-16LE';
        }

        if (str_starts_with($content, "\xFE\xFF")) {
            return 'UTF-16BE';
        }

        // UTF-16 without a byte-order mark: every other byte of plain text is zero.
        if (preg_match('/\A(?:[^\0]\0){4}/s', $content) === 1) {
            return 'UTF-16LE';
        }

        if (preg_match('/\A(?:\0[^\0]){4}/s', $content) === 1) {
            return 'UTF-16BE';
        }

        return mb_check_encoding($content, 'UTF-8') ? 'UTF-8' : 'Windows-1252';
    }
}
