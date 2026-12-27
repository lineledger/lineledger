#!/usr/bin/env bash
# Builds the desktop app from the files in this checkout:
#
#   desktop/build/build.sh mac arm64
#
# The result is in desktop/dist, numbered by desktop/VERSION. Without NATIVEPHP_APPLE_ID
# and the rest it is signed ad hoc: whole, but from nobody macOS knows.
#
# It builds in a temporary copy, because the app needs
# NativePHP as a normal dependency and a server must not have it: there it is
# development-only, for the tests and PHPStan.
set -euo pipefail

os=${1:?Usage: desktop/build/build.sh <mac|win> <arm64|x64>}
arch=${2:?Usage: desktop/build/build.sh <mac|win> <arm64|x64>}
root=$(cd "$(dirname "$0")/../.." && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

cd "$root"
native=$(php -r 'echo json_decode(file_get_contents("composer.json"), true)["require-dev"]["nativephp/desktop"];')

# What git knows about, so nothing private or left over gets in.
git ls-files -z --cached --others --exclude-standard -- \
    ':!tests' ':!docs' ':!docker' ':!.github' ':!phpstan*' ':!phpunit.xml' |
    while IFS= read -r -d '' file; do [ -e "$file" ] && printf '%s\0' "$file"; done |
    tar -cf - --null -T - | tar -xf - -C "$work"

cd "$work"
cp desktop/app.env .env
if [ -n "${DESKTOP_UPDATE_URL:-}" ]; then echo "DESKTOP_UPDATE_URL=$DESKTOP_UPDATE_URL" >> .env; fi
cp desktop/nativephp.php config/nativephp.php

composer remove --dev nativephp/desktop --no-update --no-interaction
composer require "nativephp/desktop:$native" --no-install --no-scripts --no-interaction
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
php desktop/electron/patch.php

if [ "$os" = mac ] && [ -z "${NATIVEPHP_APPLE_ID:-}" ]; then
    # Unsigned, a downloaded app is "damaged" and can't be opened at all.
    php -r '
        $file = "vendor/nativephp/desktop/resources/electron/electron-builder.mjs";
        $config = str_replace("\n    mac: {\n", "\n    mac: {\n        identity: \"-\",\n        hardenedRuntime: false,\n", file_get_contents($file), $count);
        if ($count !== 1) { fwrite(STDERR, "Could not set ad-hoc signing in $file\n"); exit(1); }
        file_put_contents($file, $config);
    '
fi

npm ci
npm run build
rm -rf node_modules

php artisan native:build "$os" "$arch" --no-interaction

if [ "$os" = mac ]; then
    for app in nativephp/electron/dist/mac*/*.app; do codesign --verify --deep --strict "$app"; done
fi

rm -rf "$root/desktop/dist"
mkdir -p "$root/desktop/dist"
cp -R nativephp/electron/dist/. "$root/desktop/dist/"
echo "Built: $root/desktop/dist"
