<?php

namespace App\Services\Restore;

use App\Services\Restore\Exceptions\BundleValidationException;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/**
 * Unpacks a backup bundle onto local disk, safely. Shared by the importer and
 * the backup verifier so both read a bundle the same way.
 *
 * Anyone who can restore can build the ZIP, so it is unpacked against a budget
 * (`backup.restore_max_unpacked_mb`, `backup.restore_max_entries`). The sizes
 * the ZIP declares are checked first; the bytes written are counted as well,
 * since a ZIP can declare less than it holds.
 */
final class BundleExtractor
{
    /** A bundle may always unpack to this many times its own size. */
    private const UNPACK_RATIO = 20;

    /**
     * Extract `$zipAbsolute` into `$extractedDir` and return the directory that
     * holds `manifest.json`. Throws on an unreadable archive or an unsafe entry.
     */
    public function extract(string $zipAbsolute, string $extractedDir): string
    {
        $zip = new ZipArchive;
        $openResult = $zip->open($zipAbsolute);

        if ($openResult !== true) {
            throw new RuntimeException(
                "Unable to open backup ZIP at {$zipAbsolute} (ZipArchive error code: {$openResult})."
            );
        }

        try {
            $this->assertSafeZipEntries($zip);
            $this->unpack($zip, $extractedDir, $this->budget($zip, $zipAbsolute, $extractedDir));
        } finally {
            $zip->close();
        }

        return $this->contentRoot($extractedDir);
    }

    /**
     * Recursively delete a directory. Best-effort: warnings are suppressed
     * because the caller has already done the meaningful work and a stat error
     * must not mask a real exception.
     */
    public function remove(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }

        @rmdir($dir);
    }

    /**
     * Reject a hostile archive *before* extraction. An entry with an absolute
     * path, a `..` traversal segment, or a drive/UNC prefix could otherwise make
     * `ZipArchive::extractTo()` write outside the extraction directory (a "zip
     * slip"). Modern libzip guards this internally, but the bundle is fully
     * attacker-controlled (any authenticated user can upload one), so we make
     * the boundary explicit and version-independent.
     */
    private function assertSafeZipEntries(ZipArchive $zip): void
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $normalized = str_replace('\\', '/', $name);

            if ($normalized === ''
                || str_starts_with($normalized, '/')
                || preg_match('#^[a-zA-Z]:#', $normalized) === 1
                || in_array('..', explode('/', $normalized), true)
            ) {
                throw new BundleValidationException(
                    __('Refusing to extract unsafe archive entry: :name', ['name' => $name])
                );
            }
        }
    }

    /**
     * How many bytes this bundle may unpack to.
     *
     * @throws BundleValidationException when what it declares is already more
     */
    private function budget(ZipArchive $zip, string $zipAbsolute, string $extractedDir): int
    {
        self::assertEntryCount($zip);

        $budget = max(
            max(1, (int) config('backup.restore_max_unpacked_mb')) * 1024 * 1024,
            (int) filesize($zipAbsolute) * self::UNPACK_RATIO,
        );

        $declared = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $declared += max(0, (int) ($zip->statIndex($i)['size'] ?? 0));
        }

        $free = @disk_free_space($extractedDir);

        if ($declared > $budget || ($free !== false && $declared > $free)) {
            throw self::tooLarge();
        }

        return $budget;
    }

    /**
     * @throws BundleValidationException
     */
    public static function assertEntryCount(ZipArchive $zip): void
    {
        if ($zip->numFiles > max(1, (int) config('backup.restore_max_entries'))) {
            throw self::tooLarge();
        }
    }

    public static function tooLarge(): BundleValidationException
    {
        return new BundleValidationException(__('This backup unpacks to more than this site accepts.'));
    }

    /**
     * Write every entry as a plain file, stopping once `$budget` bytes are out.
     */
    private function unpack(ZipArchive $zip, string $extractedDir, int $budget): void
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            $target = $extractedDir.'/'.$name;
            $directory = str_ends_with($name, '/') ? $target : dirname($target);

            if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
                throw new RuntimeException("Failed to extract backup ZIP to {$extractedDir}.");
            }

            if (str_ends_with($name, '/')) {
                continue;
            }

            $source = $zip->getStreamIndex($i);
            $sink = @fopen($target, 'wb');

            if ($source === false || $sink === false) {
                throw new RuntimeException("Failed to extract backup ZIP to {$extractedDir}.");
            }

            try {
                // One byte past the budget is enough to know it was passed.
                $written = stream_copy_to_stream($source, $sink, $budget + 1);
            } finally {
                fclose($source);
                fclose($sink);
            }

            if ($written !== false && $written > $budget) {
                throw self::tooLarge();
            }

            // A damaged entry reads short; one that lied about its size, long.
            if ($written === false || $written !== (int) ($zip->statIndex($i)['size'] ?? -1)) {
                throw new BundleValidationException(__('The backup is damaged: :name could not be read in full.', ['name' => $name]));
            }

            $budget -= $written;
        }
    }

    /**
     * Return the directory that actually holds `manifest.json`. Handles a bundle
     * that was extracted then re-compressed by macOS Finder, which wraps every
     * entry in a single folder alongside a `__MACOSX/` sidecar. Falls back to the
     * extraction root when there is no single wrapping folder, leaving the
     * downstream manifest checks to report the problem.
     */
    private function contentRoot(string $extractedDir): string
    {
        if (is_file($extractedDir.'/manifest.json')) {
            return $extractedDir;
        }

        foreach (glob($extractedDir.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (basename($dir) === '__MACOSX') {
                continue;
            }

            if (is_file($dir.'/manifest.json')) {
                return $dir;
            }
        }

        return $extractedDir;
    }
}
