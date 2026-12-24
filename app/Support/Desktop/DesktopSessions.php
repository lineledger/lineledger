<?php

namespace App\Support\Desktop;

use Illuminate\Support\Facades\File;

/**
 * The desktop app's sign-in lasts as long as its window. NativePHP keeps
 * sessions in files, and cookies outlive the app, so the files are what goes.
 */
final class DesktopSessions
{
    public static function endAll(): void
    {
        $folder = (string) config('session.files');

        if (config('session.driver') !== 'file' || ! is_dir($folder)) {
            return;
        }

        // files() leaves out dotfiles, so the folder's .gitignore stays.
        File::delete(File::files($folder));
    }
}
