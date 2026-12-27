<?php

/*
 * Runs before Laravel boots, only inside the packaged desktop app.
 * Gives this install its own APP_KEY, kept in the user's data folder and never
 * in the app bundle. No APP_KEY ships in .env; a real environment value wins.
 * Keeps Laravel's caches out of the bundle too.
 */
if (! filter_var(getenv('NATIVEPHP_RUNNING'), FILTER_VALIDATE_BOOL)) {
    return;
}

$dir = getenv('NATIVEPHP_USER_DATA_PATH');
if (! $dir) {
    throw new RuntimeException('NATIVEPHP_USER_DATA_PATH is not set; refusing to start without a place for the key.');
}

$file = $dir.DIRECTORY_SEPARATOR.'app.key';
$handle = fopen($file, 'c+');
flock($handle, LOCK_EX);
$key = trim((string) stream_get_contents($handle));
if ($key === '') {
    $key = 'base64:'.base64_encode(random_bytes(32));
    fwrite($handle, $key);
    fflush($handle);
    chmod($file, 0600);
}
flock($handle, LOCK_UN);
fclose($handle);

putenv("APP_KEY=$key");
$_ENV['APP_KEY'] = $_SERVER['APP_KEY'] = $key;

// NativePHP rebuilds these at every launch. Written inside the app they would break
// its signature. Each build gets its own folder, so that a new version never starts on
// what an older one cached. Windows seals nothing, and Laravel doesn't take its
// drive letters for absolute paths here.
if (PHP_OS_FAMILY !== 'Windows') {
    $caches = $dir.'/bootstrap/cache';
    $build = substr(hash('sha256', __DIR__.trim((string) file_get_contents(__DIR__.'/VERSION')).filemtime(__DIR__.'/../vendor/autoload.php')), 0, 16);

    if (! is_dir("{$caches}/{$build}")) {
        // 0700: the cached config holds the key.
        @mkdir("{$caches}/{$build}", 0700, true);

        foreach (glob("{$caches}/*", GLOB_ONLYDIR) ?: [] as $old) {
            if (basename($old) !== $build) {
                array_map('unlink', glob("{$old}/*.php") ?: []);
                @rmdir($old);
            }
        }
    }

    foreach (['APP_CONFIG_CACHE' => 'config', 'APP_EVENTS_CACHE' => 'events', 'APP_ROUTES_CACHE' => 'routes-v7'] as $name => $cache) {
        $path = "{$caches}/{$build}/{$cache}.php";
        putenv("{$name}={$path}");
        $_ENV[$name] = $_SERVER[$name] = $path;
    }
}
