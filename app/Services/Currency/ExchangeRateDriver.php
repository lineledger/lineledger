<?php

namespace App\Services\Currency;

/**
 * Whether this installation fetches exchange rates, from EXCHANGE_RATE_DRIVER.
 *
 * `null`, `none` and an empty value turn fetching off. Laravel's env() reads
 * the word null as a real null, so off can reach the config as either; an
 * unset variable never does, because config/services.php gives it a default.
 */
final class ExchangeRateDriver
{
    public static function fetches(): bool
    {
        $driver = mb_strtolower(trim((string) config('services.exchange_rates.driver')));

        return ! in_array($driver, ['', 'null', 'none'], true);
    }
}
