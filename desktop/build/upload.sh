#!/usr/bin/env bash
# Publishes what build.sh left in desktop/dist to https://downloads.lineledger.ca
# (the R2 bucket lineledger-desktop). Anyone can download it from then on.
#
#   desktop/build/upload.sh            shows what it would upload
#   desktop/build/upload.sh --publish  uploads it
#
# Needs rclone, and ~/.config/lineledger/r2.env, readable only by you, with an R2
# token that can write to that one bucket:
#
#   R2_ACCOUNT_ID=...
#   R2_ACCESS_KEY_ID=...
#   R2_SECRET_ACCESS_KEY=...
set -euo pipefail
cd "$(dirname "$0")/../.."

version=$(cat desktop/VERSION)
dist=desktop/dist
[ -n "$(find "$dist" -maxdepth 1 -name "LineLedger-$version-*" 2>/dev/null)" ] || { echo "No $version build in $dist. Run desktop/build/build.sh first." >&2; exit 1; }

dry=(--dry-run)
if [ "${1:-}" = --publish ]; then dry=(); fi

if [ -z "${UPLOAD_TO:-}" ]; then
    # shellcheck disable=SC1090
    . "${R2_ENV:-$HOME/.config/lineledger/r2.env}"
    export RCLONE_CONFIG_R2_TYPE=s3 RCLONE_CONFIG_R2_PROVIDER=Cloudflare RCLONE_CONFIG_R2_NO_CHECK_BUCKET=true
    export RCLONE_CONFIG_R2_ENDPOINT="https://$R2_ACCOUNT_ID.r2.cloudflarestorage.com"
    export RCLONE_CONFIG_R2_ACCESS_KEY_ID="$R2_ACCESS_KEY_ID" RCLONE_CONFIG_R2_SECRET_ACCESS_KEY="$R2_SECRET_ACCESS_KEY"
    UPLOAD_TO=r2:lineledger-desktop
fi

(cd "$dist" && shasum -a 256 $(ls "LineLedger-$version-"*.dmg "LineLedger-$version-"*.exe 2>/dev/null) > "LineLedger-$version-SHA256SUMS.txt")

# A published version never changes: a different file under the same name is refused.
rclone copy "$dist" "$UPLOAD_TO" --max-depth 1 --include "LineLedger-$version-*" --immutable --progress ${dry[@]+"${dry[@]}"}

# What installed apps read to find a new version. Last, so they never see one that
# isn't all there yet, and never cached.
rclone copy "$dist" "$UPLOAD_TO" --max-depth 1 --include "*-mac.yml" --header-upload "Cache-Control: no-cache" ${dry[@]+"${dry[@]}"}
