<?php

$versionFile = base_path('VERSION');

return [

    /*
    |--------------------------------------------------------------------------
    | Application version
    |--------------------------------------------------------------------------
    |
    | Read from the VERSION file at the repository root so the two can never
    | drift. This value is stamped into every backup manifest and read back by
    | the restore bundle inspector, so a stale literal mislabels real archives.
    | The fallback only applies when VERSION is missing (e.g. a partial deploy).
    |
    */

    'app' => is_file($versionFile)
        ? trim((string) file_get_contents($versionFile))
        : '1.6.0-rc.1',

    /*
    |--------------------------------------------------------------------------
    | Release date
    |--------------------------------------------------------------------------
    |
    | The date on this version's CHANGELOG.md heading, shown under Settings →
    | About. It is kept here because the Docker image leaves CHANGELOG.md out;
    | AppVersionTest fails when the two differ.
    |
    */

    'released' => '2026-12-20',

    /*
    |--------------------------------------------------------------------------
    | Release channel and update check
    |--------------------------------------------------------------------------
    |
    | "channel" is stable or next, and decides which release About compares this
    | install with. A Droplet sets it with `lineledger channel`. Unset, a release
    | candidate counts as next and a final release as stable.
    |
    | "update_check" lets About ask GitHub for the newest releases. The request
    | carries nothing about the install, its organizations or its users.
    |
    */

    'channel' => env('LINELEDGER_CHANNEL'),

    'update_check' => (bool) env('UPDATE_CHECK_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Backup bundle schema version
    |--------------------------------------------------------------------------
    |
    | Bumped only when the shape of an exported bundle changes in a way the
    | restore path has to reason about. Independent of the app version.
    |
    */

    'schema' => 1,

];
