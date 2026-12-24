<?php

namespace App\Services\Restore;

use App\Services\Backup\Verification\RowComparator;
use App\Support\Gifi\GifiCodeCorrections;

/**
 * Corrections some migrations made to rows organizations already had, made
 * again on a bundle written before them: a restore inserts the bundle's rows
 * and never replays a migration. **A migration that rewrites existing rows of a
 * backed-up table needs its correction here too.** Each one tells an older
 * bundle from a current one that holds the same value on purpose, by the
 * version that wrote the bundle or by a column the row doesn't have yet.
 *
 * {@see RowComparator} applies the same corrections when it works out what a
 * restored row should be. GIFI codes have their own ({@see GifiCodeCorrections}).
 */
final class OlderBundleFixups
{
    /** Until 1.2.0, organizations in these provinces were put on US Pacific time. */
    private const PROVINCE_TIMEZONES = [
        'BC' => 'America/Vancouver',
        'YT' => 'America/Whitehorse',
    ];

    private readonly bool $predatesProvinceTimezones;

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function __construct(array $manifest)
    {
        $version = $manifest['app_version'] ?? null;
        $version = is_string($version) && preg_match('/\A\d+\.\d/', $version) === 1 ? $version : null;

        $this->predatesProvinceTimezones = $version !== null && version_compare($version, '1.2.0', '<');
    }

    /**
     * One bundle row as the upgrades since would have left it.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function apply(string $table, array $row): array
    {
        return match ($table) {
            'companies' => $this->company($row),
            'payment_methods' => $this->paymentMethod($row),
            default => $row,
        };
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function company(array $row): array
    {
        // 2026_10_05_000002: only the old default moves, never a zone an owner chose.
        if ($this->predatesProvinceTimezones
            && ($row['address_country'] ?? null) === 'CA'
            && ($row['timezone'] ?? null) === 'America/Los_Angeles') {
            foreach (self::PROVINCE_TIMEZONES as $region => $timezone) {
                if (($row['address_region'] ?? null) === $region) {
                    $row['timezone'] = $timezone;
                }
            }
        }

        // 2026_09_07_120000: documents were in English before there was a choice.
        if (! array_key_exists('locale', $row)) {
            $row['locale'] = 'en';
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function paymentMethod(array $row): array
    {
        // 2026_10_29_000001: the US 1099 Summary leaves out payments made by card.
        if (! array_key_exists('is_card', $row)) {
            $name = $row['name'] ?? null;
            $row['is_card'] = is_string($name) && str_contains(mb_strtolower($name), 'card');
        }

        return $row;
    }
}
