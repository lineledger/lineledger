<?php

namespace App\Support\Desktop;

/**
 * Whether this is the desktop edition (config/desktop.php).
 */
final class Desktop
{
    public static function enabled(): bool
    {
        return (bool) config('desktop.enabled');
    }

    /** Whether this build has somewhere to get updates from. */
    public static function updates(): bool
    {
        return self::enabled() && filled(config('desktop.update_url'));
    }
}
