<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Contact;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\App;

/**
 * Application locales. UI language is per-user (or a guest cookie); customer
 * documents use the contact's locale, then the organization's, then English.
 *
 * Stored codes are short (`en`, `fr`). ICU / NumberFormatter / Carbon get
 * the regional tag (`en_CA`, `fr_CA`) via {@see icu()}.
 */
final class Locales
{
    public const COOKIE = 'll_locale';

    public const QUERY = 'lang';

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        /** @var list<string> $codes */
        $codes = config('app.supported_locales', ['en', 'fr']);

        return $codes;
    }

    public static function isSupported(?string $locale): bool
    {
        return $locale !== null && $locale !== '' && in_array($locale, self::codes(), true);
    }

    public static function canonicalize(?string $locale): string
    {
        return self::isSupported($locale) ? $locale : (string) config('app.fallback_locale', 'en');
    }

    /**
     * Native-script label for pickers (not wrapped in __() — the name of a
     * language should stay in that language).
     */
    public static function label(string $locale): string
    {
        return match ($locale) {
            'en' => 'English',
            'fr' => 'Français',
            default => $locale,
        };
    }

    /**
     * @return array<string, string> code => label
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::codes() as $code) {
            $options[$code] = self::label($code);
        }

        return $options;
    }

    public static function icu(string $locale): string
    {
        return match (self::canonicalize($locale)) {
            'fr' => 'fr_CA',
            default => 'en_CA',
        };
    }

    /**
     * Contact override → organization default → fallback.
     */
    public static function forDocument(?Contact $contact, ?Company $company): string
    {
        foreach ([$contact?->locale, $company?->locale] as $locale) {
            if (self::isSupported($locale)) {
                return $locale;
            }
        }

        return self::canonicalize((string) config('app.default_locale', 'en'));
    }

    public static function apply(string $locale): void
    {
        $locale = self::canonicalize($locale);

        // Carbon's en_CA overrides relative-time wording ("in 2 days" instead of
        // "2 days from now"), so English keeps Carbon's plain `en` like main does.
        $carbon = $locale === 'en' ? 'en' : self::icu($locale);

        App::setLocale($locale);
        Carbon::setLocale($carbon);
        CarbonImmutable::setLocale($carbon);
    }

    /**
     * Render a customer/vendor document in that contact's document language,
     * with its organization's money format (DocumentNumbers).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function forContactDocument(?Contact $contact, ?Company $company, Closure $callback): mixed
    {
        return self::using(self::forDocument($contact, $company), fn () => DocumentNumbers::using($company, $callback));
    }

    /**
     * Render an organization's own document (a report, a report package) in
     * its document language, whoever is viewing: the same language its
     * invoices go out in, and the same whether it is downloaded or emailed
     * on a schedule from the queue. Numbers follow its money format.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function forOrganizationDocument(Company $company, Closure $callback): mixed
    {
        return self::using(self::forDocument(null, $company), fn () => DocumentNumbers::using($company, $callback));
    }

    /**
     * Render staff mail in the recipient's UI language when they have one.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function forRecipient(mixed $notifiable, Closure $callback, ?Company $company = null): mixed
    {
        $locale = null;
        if (is_object($notifiable) && isset($notifiable->locale) && self::isSupported((string) $notifiable->locale)) {
            $locale = (string) $notifiable->locale;
        } elseif ($notifiable instanceof Contact) {
            $locale = self::forDocument($notifiable, $company);
        } elseif ($company !== null) {
            $locale = self::forDocument(null, $company);
        }

        return self::using(self::canonicalize($locale), $callback);
    }

    /**
     * Run $callback with $locale active, then restore the previous locale.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function using(string $locale, Closure $callback): mixed
    {
        $previous = App::getLocale();

        self::apply($locale);

        try {
            return $callback();
        } finally {
            self::apply($previous);
        }
    }

    /**
     * A document date. English keeps each template's own format;
     * every other locale prints ISO 8601 so dates match across documents,
     * except a day-first format (the UK's 04/03/2026), which a French
     * reader takes the same way and so keeps.
     */
    public static function formatDate(?CarbonInterface $date, string $english = 'n/j/Y'): string
    {
        if ($date === null) {
            return '—';
        }

        $immutable = CarbonImmutable::parse($date);

        if (App::getLocale() === 'en' || str_starts_with($english, 'd') || str_starts_with($english, 'j')) {
            return $immutable->format($english);
        }

        return $immutable->format('Y-m-d');
    }

    /**
     * Translate a stored name for display, passing it through unchanged when the
     * catalog has no string for it. A name such as "validation" or "auth" matches
     * one of Laravel's grouped translation files, where __() returns an array.
     */
    public static function name(?string $value): string
    {
        $value = (string) $value;
        $translated = __($value);

        return is_string($translated) ? $translated : $value;
    }

    /**
     * Why something stopped, to keep on a record: a paused schedule, a dropped
     * delivery. Others read it later, so it is not written in the language of
     * whoever set it off but kept in English, for name() to translate.
     *
     * Only for fixed words. A reason that quotes a name, a date or an amount
     * can't be looked up later: build it under forDocument()'s language, which
     * everyone in the organization shares.
     *
     * @param  Closure(): string  $reason
     */
    public static function storedReason(Closure $reason): string
    {
        return self::using('en', $reason);
    }

    /**
     * A refusal caught while doing someone's work for them, to keep on a record
     * the same way. Do the work under forDocument()'s language and pass it here:
     * fixed words become the English name() translates from, and a message that
     * quotes something stays in the language it was written in.
     */
    public static function storedMessage(string $message, string $language): string
    {
        $english = array_search($message, app('translator')->getLoader()->load($language, '*', '*'), true);

        return is_string($english) ? $english : $message;
    }

    public static function formatMoney(int $cents, string $currency): string
    {
        return Money::fromCents($cents, $currency)->format();
    }
}
