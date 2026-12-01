#!/usr/bin/env bash
# Boots the self-host stack (docker/docker-compose.yml) the way README → Quick
# start does — the compose file and .env.example in an empty directory, no
# clone — against ghcr.io/lineledger/lineledger:<tag>, and checks the two
# outcomes a first-time installer meets:
#
#   1. APP_KEY left blank: `up` must fail, and the app's log must say why.
#      Compose itself only reports "container ... is unhealthy" (the crash-
#      looping container's health monitor is marked unhealthy), so the log
#      line is the only place the installer learns what to do.
#   2. The documented `key:generate --show` step: every service comes up,
#      the app answers /up and /login, and each role's entrypoint finishes.
#
# Usage: .github/scripts/docker-smoke.sh <image-tag>
# The image must be built or pulled first (the compose file's pull_policy is
# `missing`, so a tag that isn't local is pulled from GHCR). SMOKE_PORT picks
# the loopback port (default 18080).
set -euo pipefail

tag="${1:?usage: docker-smoke.sh <image-tag>}"
repo="$(cd "$(dirname "$0")/../.." && pwd)"
port="${SMOKE_PORT:-18080}"
project=lineledger-smoke
work="$(mktemp -d)"

compose() { docker compose -p "$project" "$@"; }
fail() { echo "FAIL: $*" >&2; exit 1; }

# Whether SERVICE's log contains TEXT. Read into a file first: under pipefail,
# `compose logs | grep -q` fails when grep exits early and logs gets SIGPIPE.
log_has() {
    compose logs --no-color "$1" > "$work/$1.log" 2>/dev/null || true
    grep -qF "$2" "$work/$1.log"
}

cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        echo "::group::docker compose logs"
        compose logs --no-color 2>/dev/null || true
        echo "::endgroup::"
    fi
    compose down -v --remove-orphans >/dev/null 2>&1 || true
    rm -rf "$work"
    exit "$status"
}
trap cleanup EXIT

# Replace KEY's line in .env, or append it. awk rather than sed -i, which
# differs between GNU and BSD.
set_env() {
    awk -v k="$1" -v v="$2" '
        index($0, k "=") == 1 { print k "=" v; found = 1; next }
        { print }
        END { if (!found) print k "=" v }
    ' .env > .env.tmp && mv .env.tmp .env
}

cp "$repo/docker/docker-compose.yml" "$work/"
cp "$repo/docker/.env.example" "$work/.env"
cd "$work"

set_env LINELEDGER_VERSION "$tag"
set_env HTTP_PORT "127.0.0.1:$port"
set_env DB_PASSWORD "$(openssl rand -hex 16)"
set_env DB_ROOT_PASSWORD "$(openssl rand -hex 16)"

echo "--- 1. APP_KEY blank: up must fail, and the app log must say why"
grep -qx 'APP_KEY=' .env || fail ".env.example no longer ships APP_KEY blank; update this script"
if compose up -d; then
    fail "the stack started with APP_KEY blank"
fi
log_has app 'ERROR: APP_KEY is not set' \
    || fail "the app log doesn't name the missing APP_KEY"
compose down -v >/dev/null 2>&1
echo "ok: up failed, and the app log names APP_KEY"

echo "--- 2. README path: key:generate --show, then up"
key="$(compose run --rm --no-deps app php artisan key:generate --show | tr -d '\r' | tail -n 1)"
case "$key" in
    base64:*) ;;
    *) fail "key:generate --show printed '$key', not a base64: key" ;;
esac
set_env APP_KEY "$key"

compose up -d --wait --wait-timeout 300
curl -fsS -o /dev/null "http://localhost:$port/up" || fail "/up didn't answer 200"
curl -fsS -o /dev/null "http://localhost:$port/login" || fail "/login didn't answer 200"

# --wait returns once the workers are running; give one a moment to crash.
sleep 5
running=" $(compose ps --status running --services | tr '\n' ' ') "
for service in mysql app queue scheduler; do
    case "$running" in
        *" $service "*) ;;
        *) fail "$service isn't running (running:$running)" ;;
    esac
done
for role in app queue scheduler; do
    log_has "$role" "LineLedger ready (role: $role)" \
        || fail "the $role entrypoint never reported ready"
done
echo "ok: every service is up, /up and /login answer, each role is ready"
