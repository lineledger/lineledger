#!/usr/bin/env bash
# Builds the desktop app from the files in this checkout:
#
#   desktop/build/build.sh mac arm64
#
# The result is in desktop/dist. It builds in a temporary copy, because the app needs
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
    rsync -a --from0 --files-from=- ./ "$work/"

cd "$work"
cp desktop/app.env .env
if [ -n "${DESKTOP_UPDATE_URL:-}" ]; then echo "DESKTOP_UPDATE_URL=$DESKTOP_UPDATE_URL" >> .env; fi
cp desktop/nativephp.php config/nativephp.php

composer remove --dev nativephp/desktop --no-update --no-interaction
composer require "nativephp/desktop:$native" --no-install --no-scripts --no-interaction
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
npm ci
npm run build
rm -rf node_modules

php artisan native:build "$os" "$arch" --no-interaction

rm -rf "$root/desktop/dist"
mkdir -p "$root/desktop/dist"
cp -R nativephp/electron/dist/. "$root/desktop/dist/"
echo "Built: $root/desktop/dist"
