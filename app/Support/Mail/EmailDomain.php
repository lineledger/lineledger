<?php

namespace App\Support\Mail;

use Illuminate\Support\Str;

/**
 * The domain of an email address in one spelling, so two can be compared with
 * ===. Accented and other international names are written as DNS has them
 * (acmé.example is xn--acm-dma.example): the database's own comparison ignores
 * accents on MySQL, and would take that one for acme.example.
 */
final class EmailDomain
{
    /**
     * The domain of an address, normalized, or null when it has none.
     */
    public static function of(string $email): ?string
    {
        return str_contains($email, '@') ? self::normalize(Str::afterLast($email, '@')) : null;
    }

    /**
     * Lower-cased, in its DNS (punycode) form, or null for what can't be a
     * domain name.
     */
    public static function normalize(string $domain): ?string
    {
        $domain = rtrim(trim($domain), '.');

        if ($domain === '') {
            return null;
        }

        $ascii = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        return $ascii === false || $ascii === '' ? null : strtolower($ascii);
    }

    /**
     * The ways a normalized domain may have been stored: as DNS has it, and as
     * people write it. For a query only; compare what it finds normalized.
     *
     * @return list<string>
     */
    public static function spellings(string $domain): array
    {
        $written = idn_to_utf8($domain, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46);

        return array_values(array_unique([$domain, $written === false ? $domain : $written]));
    }
}
