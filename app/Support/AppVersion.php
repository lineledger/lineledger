<?php

namespace App\Support;

/**
 * The version this install runs, the release channel it follows, and where
 * GitHub documents a version.
 */
final class AppVersion
{
    public const REPOSITORY = 'lineledger/lineledger';

    /** A release tag or version. The same rule as SEMVER_JQ in the release scripts. */
    public const PATTERN = '/^v?[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$/D';

    public static function current(): string
    {
        return (string) config('version.app');
    }

    /**
     * 'stable' or 'next': LINELEDGER_CHANNEL when it names one, otherwise next
     * for a release candidate and stable for a final release.
     */
    public static function channel(): string
    {
        $channel = config('version.channel');

        if (in_array($channel, ['stable', 'next'], true)) {
            return $channel;
        }

        return str_contains(self::current(), '-') ? 'next' : 'stable';
    }

    public static function repositoryUrl(): string
    {
        return 'https://github.com/'.self::REPOSITORY;
    }

    public static function releaseUrl(string $version): string
    {
        return self::repositoryUrl().'/releases/tag/v'.$version;
    }

    public static function upgradeGuideUrl(string $version): string
    {
        return self::repositoryUrl().'/blob/v'.$version.'/UPGRADING.md';
    }

    /**
     * The changelog as it stood at the running version, opened at its section.
     * GitHub builds the anchor from the heading, "[1.5.9] - 2026-12-22".
     */
    public static function changelogUrl(): string
    {
        $anchor = str_replace('.', '', mb_strtolower(self::current())).'---'.config('version.released');

        return self::repositoryUrl().'/blob/v'.self::current().'/CHANGELOG.md#'.$anchor;
    }
}
