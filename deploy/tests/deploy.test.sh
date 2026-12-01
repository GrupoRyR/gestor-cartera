#!/usr/bin/env bash
#
# Tests for the cron step, the heartbeat check and the rollback of
# deploy/deploy.sh. Each case builds a sandbox: a bare "origin" repository, the
# app cloned in a temporary HOME, and fake php, composer and crontab that only
# log what they are asked. Nothing reaches a server, a database or a real
# crontab. Run from the repository root:
#
#   bash deploy/tests/deploy.test.sh

set -uo pipefail

repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
failures=0
sandboxes=()
trap 'rm -rf "${sandboxes[@]}"' EXIT

crontab() {
    case "${1:-}" in
        -l)
            if [ -n "${FAKE_CRONTAB_READ_ERROR:-}" ]; then echo "$FAKE_CRONTAB_READ_ERROR" >&2; return 1; fi
            [ -f "$FAKE_CRONTAB" ] || { echo "no crontab for tester" >&2; return 1; }
            cat "$FAKE_CRONTAB"
            ;;
        -) local input; input="$(cat)"; printf '%s\n' "$input" > "$FAKE_CRONTAB" ;;
        *) cat "$1" > "$FAKE_CRONTAB" ;;
    esac
}
export -f crontab

# A sandbox where the app is one commit behind origin.
setup() {
    HOME="$(mktemp -d)"
    sandboxes+=("$HOME")
    export HOME FAKE_CRONTAB="$HOME/crontab.txt" HEARTBEAT_WAIT=2 HEARTBEAT_POLL=1
    unset FAKE_CRONTAB_READ_ERROR FAKE_HEARTBEAT
    # Line endings as on the server, whatever core.autocrlf this machine has.
    export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=core.autocrlf GIT_CONFIG_VALUE_0=false
    export GIT_AUTHOR_NAME=test GIT_AUTHOR_EMAIL=test@example.test GIT_COMMITTER_NAME=test GIT_COMMITTER_EMAIL=test@example.test

    mkdir -p "$HOME/bin" "$HOME/work/deploy" "$HOME/work/public/build"
    # The fake php logs each call; "artisan up" writes the heartbeat when the
    # scheduler is meant to run (FAKE_HEARTBEAT=1).
    cat > "$HOME/bin/php" <<'EOF'
#!/usr/bin/env bash
echo "php $*" >> "$HOME/calls.log"
if [ "$*" = 'artisan up' ] && [ "${FAKE_HEARTBEAT:-}" = 1 ]; then
    mkdir -p storage/app && date +%s > storage/app/scheduler-heartbeat
fi
EOF
    printf '#!/usr/bin/env bash\necho "composer $*" >> "$HOME/calls.log"\n' > "$HOME/bin/composer"
    chmod +x "$HOME/bin/php" "$HOME/bin/composer"

    cp "$repo/deploy/deploy.sh" "$repo/deploy/asegurar-cron.sh" "$HOME/work/deploy/"
    printf '#!/usr/bin/env bash\nexit 0\n' > "$HOME/work/deploy/check-env.sh"
    echo '{}' > "$HOME/work/public/build/manifest.json"
    printf '.env\nvendor/\nstorage/\n' > "$HOME/work/.gitignore"
    git init -q -b main "$HOME/work"
    git -C "$HOME/work" add -A && git -C "$HOME/work" commit -qm previous
    git clone -q --bare "$HOME/work" "$HOME/origin.git"
    git clone -q "$HOME/origin.git" "$HOME/gestor-cartera"
    previous="$(git -C "$HOME/gestor-cartera" rev-parse HEAD)"

    echo change > "$HOME/work/CHANGELOG"
    git -C "$HOME/work" add -A && git -C "$HOME/work" commit -qm new
    git -C "$HOME/work" push -q "$HOME/origin.git" main
    latest="$(git -C "$HOME/work" rev-parse HEAD)"

    app="$HOME/gestor-cartera"
    mkdir -p "$app/vendor" "$app/storage/app"
    : > "$app/.env"
    : > "$app/vendor/autoload.php"
}

deploy() {
    output="$(PHP="${1:-$HOME/bin/php}" COMPOSER_BIN="$HOME/bin/composer" bash "$app/deploy/deploy.sh" 2>&1)"
    status=$?
}

check() {
    if [ "$2" = "$3" ]; then
        printf 'ok   %s\n' "$1"
    else
        printf 'FAIL %s\n     expected: %q\n     actual:   %q\n' "$1" "$2" "$3"
        failures=$((failures + 1))
    fi
}

contains() {
    case "$2" in *"$3"*) printf 'ok   %s\n' "$1" ;; *) printf 'FAIL %s\n     missing: %s\n' "$1" "$3"; failures=$((failures + 1)) ;; esac
}

# 1. A PHP that is not absolute stops the deploy before anything changes.
setup
deploy php
check 'a relative PHP fails' 1 "$status"
contains 'a relative PHP is explained' "$output" 'absolute'
check 'a relative PHP leaves the code as it was' "$previous" "$(git -C "$app" rev-parse HEAD)"

# 2. Cron line and heartbeat in place: the deploy finishes on the new code.
setup
FAKE_HEARTBEAT=1 deploy
check 'a deploy with a heartbeat succeeds' 0 "$status"
check 'it runs the new code' "$latest" "$(git -C "$app" rev-parse HEAD)"
check 'it writes the marked cron line' \
    "* * * * * cd ~/gestor-cartera && $HOME/bin/php artisan schedule:run >> /dev/null 2>&1 # oficina:gestor-cartera" \
    "$(cat "$FAKE_CRONTAB")"
contains 'it reports the heartbeat' "$output" 'Heartbeat'
contains 'it finishes' "$output" 'Deploy finished'

# 3. No heartbeat after the site is up: the code goes back, the site stays up.
setup
deploy
check 'a missing heartbeat fails with the rollback code' 3 "$status"
check 'a missing heartbeat rolls the code back' "$previous" "$(git -C "$app" rev-parse HEAD)"
check 'the site is up after the rollback' 'php artisan up' "$(tail -n 1 "$HOME/calls.log")"
contains 'the rollback reinstalls the previous dependencies' "$(cat "$HOME/calls.log")" $'php artisan up\nphp artisan down --retry=60\ncomposer install'
contains 'the rollback says migrations stay' "$output" 'forward-only'

# 4. A cron step that fails rolls back without waiting for the heartbeat.
setup
FAKE_CRONTAB_READ_ERROR='crontab: cannot connect to the cron daemon' FAKE_HEARTBEAT=1 deploy
check 'a failed cron step fails with the rollback code' 3 "$status"
check 'a failed cron step rolls the code back' "$previous" "$(git -C "$app" rev-parse HEAD)"
check 'the site is up after that rollback' 'php artisan up' "$(tail -n 1 "$HOME/calls.log")"

if [ "$failures" -eq 0 ]; then
    echo 'deploy: all tests passed'
else
    echo "deploy: $failures failed"
    exit 1
fi
