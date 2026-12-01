#!/usr/bin/env bash
#
# Tests for deploy/asegurar-cron.sh. They never touch a real crontab:
# `crontab` is replaced by an exported function over a temporary file, and
# HOME points to a temporary folder. Run from the repository root:
#
#   bash deploy/tests/asegurar-cron.test.sh

set -uo pipefail

script="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/asegurar-cron.sh"
line='* * * * * cd ~/gestor-cartera && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1'
want="$line # oficina:gestor-cartera"
failures=0
sandboxes=()
trap 'rm -rf "${sandboxes[@]}"' EXIT

# The shared crontab, with lines of other apps: marked (Bases SAP, Panel),
# unmarked (Agente RYR, Firmas), an office whose id starts like ours, a
# folder that only starts like ours, a commented-out copy of our line, a blank
# line and trailing whitespace. Line 4 is ours, added by hand without marker.
original="$(printf '%s\n' \
    'MAILTO=""' \
    '# Bases SAP' \
    '* * * * * cd ~/bases-sap && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1 # oficina:bases-sap' \
    "$line" \
    "# $line" \
    '* * * * * cd ~/cartera-pruebas && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1 # oficina:gestor-cartera-pruebas' \
    '*/5 * * * * cd ~/agente-ryr && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1' \
    '0 3 * * * /usr/local/bin/php ~/firmas/limpiar.php   ' \
    '* * * * * cd ~/gestor-cartera-pruebas && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1' \
    '' \
    $'30 2 * * 1\tcd ~/panel && /usr/local/bin/php artisan schedule:run # oficina:panel')"

crontab() {
    case "${1:-}" in
        -l)
            if [ -n "${FAKE_CRONTAB_READ_ERROR:-}" ]; then echo "$FAKE_CRONTAB_READ_ERROR" >&2; return 1; fi
            [ -f "$FAKE_CRONTAB" ] || { echo "no crontab for tester" >&2; return 1; }
            cat "$FAKE_CRONTAB"
            ;;
        -)
            local input
            input="$(cat)"
            # Simulates a write that mangles another app's line.
            [ -n "${FAKE_CRONTAB_CORRUPT:-}" ] && input="${input/$FAKE_CRONTAB_CORRUPT/changed}"
            printf '%s\n' "$input" > "$FAKE_CRONTAB"
            ;;
        *) cat "$1" > "$FAKE_CRONTAB" ;;
    esac
}
export -f crontab

setup() {
    HOME="$(mktemp -d)"
    sandboxes+=("$HOME")
    export HOME
    export FAKE_CRONTAB="$HOME/crontab.txt"
    unset FAKE_CRONTAB_CORRUPT FAKE_CRONTAB_READ_ERROR
    export CRON_LOCK_WAIT=2
    backups="$HOME/respaldos/crontab"
}

run() {
    output="$(bash "$script" gestor-cartera '~/gestor-cartera' "$line" 2>&1)"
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

count_backups() {
    find "$backups" -name "*_${1}.txt" 2>/dev/null | wc -l | tr -d ' '
}

# 1. The first run adopts the unmarked line in place, keeps a backup, and
#    leaves every other line byte-identical and in order.
setup
printf '%s\n' "$original" > "$FAKE_CRONTAB"
run
check 'first run succeeds' 0 "$status"
check 'first run adopts the unmarked line in place' "${original/"$line"$'\n'/"$want"$'\n'}" "$(cat "$FAKE_CRONTAB")"
check 'first run keeps one backup' 1 "$(count_backups gestor-cartera)"
check 'the backup holds the crontab as it was' "$original" "$(cat "$backups"/*_gestor-cartera.txt)"
if [ "$(uname -s)" = Linux ]; then
    check 'the backup folder is private' 700 "$(stat -c %a "$backups")"
    check 'the backup file is private' 600 "$(stat -c %a "$backups"/*_gestor-cartera.txt)"
fi

# 2. A second run changes nothing and writes no backup.
adopted="$(cat "$FAKE_CRONTAB")"
run
check 'second run succeeds' 0 "$status"
check 'second run says it was already there' 'cron: ya estaba' "$output"
check 'second run leaves the crontab as it was' "$adopted" "$(cat "$FAKE_CRONTAB")"
check 'second run writes no backup' 1 "$(count_backups gestor-cartera)"

# 3. Without a crontab, the line is the only one.
setup
run
check 'an empty crontab gets only our line' "$want" "$(cat "$FAKE_CRONTAB")"

# 4. Duplicated lines of ours collapse into one marked line.
setup
printf '%s\n' "$line" 'MAILTO=""' "$want" > "$FAKE_CRONTAB"
run
check 'duplicates collapse into one line' "$(printf '%s\n' "$want" 'MAILTO=""')" "$(cat "$FAKE_CRONTAB")"

# 5. A write that changes another line is undone and the script fails.
setup
printf '%s\n' "$original" > "$FAKE_CRONTAB"
FAKE_CRONTAB_CORRUPT='agente-ryr' run
check 'a failed check makes the script fail' 1 "$status"
check 'a failed check restores the backup' "$original" "$(cat "$FAKE_CRONTAB")"

# 6. A crontab that cannot be read is never taken for an empty one.
setup
printf '%s\n' "$original" > "$FAKE_CRONTAB"
FAKE_CRONTAB_READ_ERROR='crontab: cannot connect to the cron daemon' run
check 'an unreadable crontab makes the script fail' 1 "$status"
check 'an unreadable crontab is left alone' "$original" "$(cat "$FAKE_CRONTAB")"
check 'an unreadable crontab gets no backup' 0 "$(count_backups gestor-cartera)"

# 7. Only the last 30 backups of this office are kept; other offices' stay.
setup
mkdir -p "$backups"
for i in $(seq -w 1 32); do
    touch -d "2026-11-01 00:00:$i" "$backups/2026-11-01_0000${i}_gestor-cartera.txt"
done
for i in 1 2 3; do touch -d '2026-10-01' "$backups/2026-10-01_00000${i}_bases-sap.txt"; done
printf '%s\n' "$original" > "$FAKE_CRONTAB"
run
check 'rotation keeps 30 backups of this office' 30 "$(count_backups gestor-cartera)"
check 'rotation keeps the new backup' 1 "$(find "$backups" -name "$(date +%Y-%m-%d)_*_gestor-cartera.txt" | wc -l | tr -d ' ')"
check 'rotation drops the oldest backup' no "$( [ -e "$backups/2026-11-01_000001_gestor-cartera.txt" ] && echo yes || echo no)"
check 'rotation leaves other offices alone' 3 "$(count_backups bases-sap)"

# 8. A deploy that holds the lock makes another one fail after the wait.
setup
printf '%s\n' "$original" > "$FAKE_CRONTAB"
mkdir -p "$backups"
if command -v flock >/dev/null 2>&1; then
    exec 8>"$backups/.lock"
    flock 8
else
    mkdir "$backups/.lock.d"
fi
run
check 'a held lock makes the script fail' 1 "$status"
check 'a held lock leaves the crontab alone' "$original" "$(cat "$FAKE_CRONTAB")"
exec 8>&- 2>/dev/null || true

if [ "$failures" -eq 0 ]; then
    echo 'asegurar-cron: all tests passed'
else
    echo "asegurar-cron: $failures failed"
    exit 1
fi
