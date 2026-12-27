<?php

namespace App\Support\Desktop;

use App\Support\AppVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use LogicException;
use Throwable;

/**
 * A whole copy of the desktop app's database, made before an update replaces
 * the app, and again before a new version's first launch migrates the books,
 * which is the only copy when someone installs the new version by hand.
 */
final class DatabaseCopy
{
    private const KEEP = 3;

    /**
     * @return string where the copy is
     */
    public static function make(): string
    {
        $data = config('desktop.data_path');

        if (! is_string($data) || $data === '') {
            throw new LogicException('There is no data folder to copy the database to.');
        }

        $folder = $data.DIRECTORY_SEPARATOR.'before-update';
        File::ensureDirectoryExists($folder, 0700);

        $file = $folder.DIRECTORY_SEPARATOR.now()->format('Ymd-His').'-'.AppVersion::current().'.sqlite';

        // One consistent copy, with what is still in the write-ahead log.
        try {
            DB::statement('VACUUM INTO ?', [$file]);
        } catch (Throwable $e) {
            // A full disk leaves half a copy, which must not pass for a whole one.
            File::delete($file);

            throw $e;
        }
        chmod($file, 0600);

        return $file;
    }

    /**
     * Drops all but the newest copies. Only once the books are upgraded: an
     * upgrade that keeps failing copies them at every launch, and must not push
     * out the copy from before it first ran.
     */
    public static function prune(): void
    {
        // Names start with the time, so the newest sort last.
        $copies = File::glob(config('desktop.data_path').DIRECTORY_SEPARATOR.'before-update'.DIRECTORY_SEPARATOR.'*.sqlite');
        sort($copies);
        File::delete(array_slice($copies, 0, -self::KEEP));
    }
}
