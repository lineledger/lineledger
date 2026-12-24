<?php

namespace App\Support\Upgrade;

use App\Services\Deletion\TransactionDeleter;

/**
 * One data correction a release makes to organizations that already exist: an
 * artisan command that takes a company and `--dry-run`, and changes nothing
 * the second time. See {@see DataSteps}.
 */
final readonly class DataStep
{
    /**
     * @param  string  $title  What `app:upgrade` calls the step.
     * @param  ?string  $restoreBelow  A restore runs the step for a backup made by a version
     *                                 below this one (the release that introduced it). Null when
     *                                 a restore never needs it.
     * @param  string  $why  What an older backup would bring back without it, or why a restore can do without.
     * @param  bool  $fitsTransaction  Whether the step may run inside an open transaction, as the
     *                                 trial restore of `backup:verify` does. False for anything that
     *                                 deletes documents: {@see TransactionDeleter}.
     */
    public function __construct(
        public string $title,
        public string $command,
        public ?string $restoreBelow,
        public string $why,
        public bool $fitsTransaction = true,
    ) {}

    /**
     * Whether a restore of the backup with this manifest has to run the step.
     * A version nobody can read counts as an old one: the step changes nothing
     * where there is nothing to correct.
     *
     * @param  array<string, mixed>  $manifest
     */
    public function neededFor(array $manifest): bool
    {
        if ($this->restoreBelow === null) {
            return false;
        }

        $version = $manifest['app_version'] ?? null;

        return ! is_string($version)
            || preg_match('/\A\d+\.\d/', $version) !== 1
            || version_compare($version, $this->restoreBelow, '<');
    }
}
