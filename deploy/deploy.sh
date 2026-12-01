#!/usr/bin/env bash
#
# Routine deploy of Gestor de cartera on cPanel (GoDaddy). Runs ON THE SERVER
# over SSH, never from a developer machine or an agent session:
#
#   cd ~/<app-folder> && bash deploy/deploy.sh
#
# Based on the cpanel-deploy skill template. Safe to run as often as needed.
# It never builds assets: the server has no Node, so public/build arrives
# compiled from main (the deploy session adds it in its own pull request).
# It contains no secrets: everything sensitive lives in the server's .env
# (chmod 600).
#
# After the site is back up, it ensures the app's cron line in the shared
# crontab (deploy/asegurar-cron.sh) and waits for the scheduler heartbeat
# (storage/app/scheduler-heartbeat, task core:latido). If either fails, the
# code goes back to the previous commit, the site stays up and the script
# exits with code 3. Migrations are forward-only: they are not rolled back.
#
# Variables:
#   PHP=/usr/local/bin/php                PHP binary, absolute: the cron line uses it (required)
#   COMPOSER_BIN="php $HOME/composer.phar"    Composer command when `composer` is not on PATH
#                                            ($HOME, not ~: the value is never tilde-expanded)
#   HEARTBEAT_WAIT=150                    Seconds to wait for the heartbeat
#
# COMPOSER_BIN, not COMPOSER: Composer reads COMPOSER as the composer.json name.

set -euo pipefail

# Always work from the project root, wherever the script is called from.
cd "$(dirname "${BASH_SOURCE[0]}")/.."

PHP="${PHP:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
HEARTBEAT_WAIT="${HEARTBEAT_WAIT:-150}"
HEARTBEAT_POLL="${HEARTBEAT_POLL:-5}"
CRON_OWNER='gestor-cartera'

# The app folder as the crontab writes it: ~/gestor-cartera, a literal ~.
# shellcheck disable=SC2088
case "$PWD/" in
    "$HOME"/*) APP_FOLDER="~${PWD#"$HOME"}" ;;
    *) APP_FOLDER="$PWD" ;;
esac

log() {
    printf '\n==> %s\n' "$1"
}

fail() {
    printf '\nERROR: %s\n' "$1" >&2
    exit 1
}

bring_up() {
    log "Bringing the application back up"
    "$PHP" artisan up || true
}

# The cron line runs with a minimal PATH, so it needs the absolute binary.
case "$PHP" in
    /*) ;;
    *) fail "PHP must be an absolute path (PHP=/usr/local/bin/php): the cron line uses it." ;;
esac

# Before touching anything: a .env copied from a development machine
# (APP_ENV=local, APP_DEBUG=true, http) must never reach production.
log "Checking the production .env"
[ -f .env ] || fail ".env is missing. Create it from .env.example first."
chmod 600 .env
bash deploy/check-env.sh .env || fail "Fix the .env values above and run the deploy again."

log "Fetching latest code"
git fetch --quiet

# Refuse to deploy a commit without compiled assets: every page would fail.
if ! git cat-file -e '@{upstream}:public/build/manifest.json' 2>/dev/null; then
    fail "The upstream branch has no public/build/manifest.json. Merge the assets pull request first."
fi

# On the first install there is no vendor/ yet, so maintenance mode is not available.
if [ -f vendor/autoload.php ]; then
    log "Entering maintenance mode"
    "$PHP" artisan down --retry=60
fi

# Whatever happens from here on, the site must not stay in maintenance mode.
trap bring_up EXIT

# Merge exactly the commit checked above: a second fetch (git pull) could
# bring a newer commit without public/build.
log "Updating to the checked commit"
PREVIOUS="$(git rev-parse HEAD)"
git merge --ff-only '@{upstream}'

log "Installing PHP dependencies"
# shellcheck disable=SC2086 # COMPOSER_BIN may be "php composer.phar" on purpose.
$COMPOSER_BIN install --no-dev --optimize-autoloader --no-interaction

log "Running database migrations"
"$PHP" artisan migrate --force

# DatabaseSeeder only runs each module's <Module>PermissionSeeder outside
# local (idempotent: it creates missing permissions and roles), so new
# permissions reach production with the code that checks them.
log "Syncing module permissions"
"$PHP" artisan db:seed --force

log "Caching config, routes, views and events"
"$PHP" artisan optimize

trap - EXIT
UP_AT="$(date +%s)"
bring_up

# Helpers for the checks after the deploy. They come after check-env.sh on
# purpose: nothing above may enter maintenance mode before the .env check.

# True once the scheduler wrote a heartbeat at or after $1 (epoch seconds),
# checking every HEARTBEAT_POLL seconds for up to HEARTBEAT_WAIT seconds.
heartbeat_since() {
    local file='storage/app/scheduler-heartbeat' deadline=$((SECONDS + HEARTBEAT_WAIT))

    while :; do
        if [ -f "$file" ] && [ "$(stat -c %Y "$file")" -ge "$1" ]; then
            printf 'Heartbeat written at %s\n' "$(cat "$file")"
            return 0
        fi
        [ "$SECONDS" -lt "$deadline" ] || return 1
        sleep "$HEARTBEAT_POLL"
    done
}

# Puts the previous commit back and keeps the site up. Exit code 3 tells
# deploy/deploy-remoto.ps1 that the deploy was rolled back.
roll_back() {
    printf '\nERROR: %s\n' "$1" >&2
    log "Rolling the code back to $PREVIOUS"
    "$PHP" artisan down --retry=60 || true
    trap bring_up EXIT
    git reset --hard "$PREVIOUS" \
        || fail "ROLLBACK FAILED at git reset: the code may not be on $PREVIOUS. Check git status on the server."
    # shellcheck disable=SC2086 # COMPOSER_BIN may be "php composer.phar" on purpose.
    $COMPOSER_BIN install --no-dev --optimize-autoloader --no-interaction \
        || fail "ROLLBACK FAILED at composer install: the code is on $PREVIOUS but vendor/ may not match it."
    "$PHP" artisan optimize \
        || fail "ROLLBACK FAILED at artisan optimize: the code is on $PREVIOUS but the caches may be stale."
    trap - EXIT
    bring_up
    printf '\nROLLED BACK: the site runs %s again. Migrations are forward-only: the ones this deploy ran stay applied.\n' "$PREVIOUS" >&2
    exit 3
}

log "Ensuring the cron line"
CRON_LINE="* * * * * cd ${APP_FOLDER} && ${PHP} artisan schedule:run >> /dev/null 2>&1"
bash deploy/asegurar-cron.sh "$CRON_OWNER" "$APP_FOLDER" "$CRON_LINE" \
    || roll_back "The cron line could not be ensured (see above)."

log "Waiting up to ${HEARTBEAT_WAIT}s for the scheduler heartbeat"
heartbeat_since "$UP_AT" \
    || roll_back "The scheduler wrote no heartbeat within ${HEARTBEAT_WAIT}s: the cron line is not running it."

log "Deploy finished"
