<?php

/*
 * Runs before Laravel boots, only inside the packaged desktop app.
 * Gives this install its own APP_KEY, kept in the user's data folder and never
 * in the app bundle. No APP_KEY ships in .env; a real environment value wins.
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
