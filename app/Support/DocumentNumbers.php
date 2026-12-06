<?php

namespace App\Support;

use App\Enums\MoneyFormat;
use App\Models\Company;
use Closure;
use Illuminate\Support\Facades\App;

/**
 * Numbers on documents, in the organization's money format.
 *
 * A document is rendered inside using(): PdfExporter does it for every PDF,
 * and Locales::forContactDocument()/forOrganizationDocument() do it for the
 * whole build of a document, so figures formatted before the template runs
 * follow the same format. Inside, numbers use the organization's chosen
 * MoneyFormat or, when it has none, the format of the document's language.
 * Outside (every screen), numbers keep 1,234.56: the setting is for
 * documents only.
 */
final class DocumentNumbers
{
    /**
     * Open document scopes, innermost last. null = no format chosen, so
     * follow the language the document renders in.
     *
     * @var list<MoneyFormat|null>
     */
    private static array $scopes = [];

    /**
     * Run $callback as a document of $company. Without a company (a contact
     * document with no organization in hand), an enclosing document's format
     * carries on.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function using(?Company $company, Closure $callback): mixed
    {
        self::$scopes[] = $company instanceof Company
            ? $company->money_format
            : (self::$scopes === [] ? null : self::$scopes[array_key_last(self::$scopes)]);

        try {
            return $callback();
        } finally {
            array_pop(self::$scopes);
        }
    }

    public static function format(): MoneyFormat
    {
        if (self::$scopes === []) {
            return MoneyFormat::CommaPeriod;
        }

        return self::$scopes[array_key_last(self::$scopes)] ?? MoneyFormat::forLanguage(App::getLocale());
    }

    /** Drop-in for number_format($value, $decimals) on a document. */
    public static function number(int|float $value, int $decimals = 0): string
    {
        return self::format()->number($value, $decimals);
    }

    /**
     * A quantity without trailing zeros ("2", "1.5" or "1,5"), up to four
     * places and at least $minDecimals once it has a fraction. Grouped
     * quantities get thousands separators.
     */
    public static function quantity(int|float|string $value, int $minDecimals = 0, bool $grouped = false): string
    {
        $value = (float) $value;
        $plain = rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
        $decimals = str_contains($plain, '.') ? max($minDecimals, strlen($plain) - strpos($plain, '.') - 1) : 0;
        $format = self::format();

        return number_format($value, $decimals, $format->decimalSeparator(), $grouped ? $format->thousandsSeparator() : '');
    }

    /** "$1,234.56" or "1 234,56 $": put $symbol on an amount number() formatted. */
    public static function withSymbol(string $amount, string $symbol): string
    {
        return self::format()->withSymbol($amount, $symbol);
    }

    /** "9.975%" or "9,975 %" from a rate written with a decimal point. */
    public static function percent(string $rate): string
    {
        return self::format()->percent($rate);
    }
}
