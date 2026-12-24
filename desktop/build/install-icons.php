<?php

/*
 * NativePHP takes the app icon from public/icon.*. Runs before a desktop build
 * (desktop/nativephp.php), so the server never carries these files.
 */
foreach (['png', 'ico', 'icns'] as $type) {
    if (! copy(__DIR__."/../icons/icon.{$type}", __DIR__."/../../public/icon.{$type}")) {
        fwrite(STDERR, "Could not copy icon.{$type}\n");
        exit(1);
    }
}
