<?php

/*
 * Run by build.sh in its temporary copy. NativePHP prepares the app and migrates the books
 * with a call that freezes the whole app until it is done, so no splash screen could say
 * anything and Windows would call it "not responding". This waits without freezing, and
 * tells main.js which step it is on.
 */
$electron = 'vendor/nativephp/desktop/resources/electron';
$file = "{$electron}/electron-plugin/dist/server/php.js";
$code = file_get_contents($file);

$changes = [
    ['const result = callPhpSync(', 'const result = yield callPhpAndWait(', 2],
    ["console.log('Caching view and routes...');", "app.emit('lineledger:step', 'prepare');", 1],
    ["console.log('Migrating database...');", "app.emit('lineledger:step', store.get('migrated_version') ? 'upgrade' : 'books');", 1],
    ["console.log('Starting PHP server...');", "app.emit('lineledger:step', 'open');", 1],
];

foreach ($changes as [$from, $to, $times]) {
    $code = str_replace($from, str_contains($from, 'console.log') ? "{$from} {$to}" : $to, $code, $count);

    if ($count !== $times) {
        fwrite(STDERR, "NativePHP changed: found \"{$from}\" {$count} times in {$file}, not {$times}.\n");
        exit(1);
    }
}

file_put_contents($file, $code.<<<'JS'

function callPhpAndWait(args, options, phpIniSettings) {
    return new Promise((resolve) => {
        const child = callPhp(args, options, phpIniSettings);
        let stderr = '';
        child.stdout.resume();
        child.stderr.on('data', (data) => (stderr += data));
        child.on('error', (error) => resolve({ status: 1, stderr: String(error) }));
        child.on('close', (status) => resolve({ status, stderr }));
    });
}

JS);

// The version goes in the name people see under the icon, and nowhere else: the app's own
// name decides which folder holds the books, and its file name what an update replaces.
$label = 'LineLedger '.trim(file_get_contents('desktop/VERSION'));
$file = "{$electron}/electron-builder.mjs";
$code = file_get_contents($file);
$strings = [];

foreach (['en', 'fr'] as $language) {
    $path = getcwd()."/desktop/electron/{$language}.InfoPlist.strings";
    file_put_contents($path, "\"CFBundleDisplayName\" = \"{$label}\";\n");
    $strings[] = ['from' => $path, 'to' => "{$language}.lproj/InfoPlist.strings"];
}

$changes = [
    ["shortcutName: '\${productName}',", "shortcutName: '{$label}',\n        include: join(process.env.APP_PATH, 'desktop/electron/installer.nsh'),"],
    ["\n    mac: {\n", "\n    mac: {\n        extraResources: ".json_encode($strings, JSON_UNESCAPED_SLASHES).",\n"],
    ["        extendInfo: {\n", "        extendInfo: {\n            LSHasLocalizedDisplayName: true,\n"],
];

foreach ($changes as [$from, $to]) {
    $code = str_replace($from, $to, $code, $count);

    if ($count !== 1) {
        fwrite(STDERR, "NativePHP changed: found \"{$from}\" {$count} times in {$file}, not once.\n");
        exit(1);
    }
}

file_put_contents($file, $code);

copy('desktop/electron/main.js', "{$electron}/src/main/index.js");
