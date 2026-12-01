#!/usr/bin/env bash
#
# Ensures this app's line in the crontab that every app of the cPanel account
# shares (offices hub, investigaciones/20261201-cron-automatico.md §2-3).
# Runs ON THE SERVER, from deploy/deploy.sh:
#
#   bash deploy/asegurar-cron.sh <office> <app-folder> "<cron line without marker>"
#
# <app-folder> is written as the crontab writes it (the literal ~/gestor-cartera).
#
# - The app owns the lines ending in "# oficina:<office>", plus an unmarked
#   schedule:run line in its own folder (one added by hand), which is adopted
#   in place instead of duplicated: a double line runs the scheduler twice.
# - Before any change, the whole crontab is saved in ~/respaldos/crontab
#   (folder 700, files 600). The last 30 backups of this office are kept.
# - Idempotent: with exactly one line of ours, already as wanted, nothing is
#   written.
# - Every other line must stay byte-identical and in order; otherwise the
#   backup is restored and the script fails. A crontab that cannot be read is
#   never taken for an empty one.
# - A lock (flock, or mkdir where flock is missing) makes a second deploy
#   wait up to 120 seconds (CRON_LOCK_WAIT).

set -euo pipefail

if [ $# -ne 3 ]; then
    echo 'uso: asegurar-cron.sh <oficina> <carpeta_app> "<línea sin marca>"' >&2
    exit 2
fi

owner="$1"
folder="$2"
line="$3"
marker="# oficina:${owner}"
want="${line} ${marker}"
wait_seconds="${CRON_LOCK_WAIT:-120}"
dir="$HOME/respaldos/crontab"

mkdir -p "$dir"
chmod 700 "$dir"

if command -v flock >/dev/null 2>&1; then
    exec 9>"$dir/.lock"
    flock -w "$wait_seconds" 9 || { echo 'cron: no se pudo tomar el candado' >&2; exit 1; }
else
    waited=0
    until mkdir "$dir/.lock.d" 2>/dev/null; do
        if [ "$waited" -ge "$wait_seconds" ]; then
            echo 'cron: no se pudo tomar el candado' >&2
            exit 1
        fi
        sleep 1
        waited=$((waited + 1))
    done
    trap 'rmdir "$dir/.lock.d"' EXIT
fi

# Only "no crontab for <user>" means empty: any other read error must not
# turn into a crontab with our line alone.
if ! before="$(crontab -l 2>"$dir/.read-error")"; then
    if ! grep -qi 'no crontab' "$dir/.read-error"; then
        cat "$dir/.read-error" >&2
        echo 'cron: no se pudo leer el crontab' >&2
        exit 1
    fi
    before=''
fi

# The marker counts only at the end of the line ("# oficina:gestor-cartera-x"
# is another office), and a commented-out line is never adopted.
is_mine() {
    [[ "$1" == *" ${marker}" ]] \
        || { [[ "$1" != '#'* ]] && [[ "$1" == *"cd ${folder} "* ]] && [[ "$1" == *'schedule:run'* ]]; }
}

# The new crontab puts our line where the first line of ours was (or at the
# end); $others is every other line, as it was.
others=''
new=''
mine=0
stale=0
placed=0
if [ -n "$before" ]; then
    while IFS= read -r l || [ -n "$l" ]; do
        if is_mine "$l"; then
            mine=$((mine + 1))
            [ "$l" = "$want" ] || stale=1
            if [ "$placed" -eq 0 ]; then
                new+="$want"$'\n'
                placed=1
            fi
            continue
        fi
        others+="$l"$'\n'
        new+="$l"$'\n'
    done <<<"$before"
fi
[ "$placed" -eq 1 ] || new+="$want"$'\n'

# Exactly one line of ours, equal to the wanted one.
if [ "$mine" -eq 1 ] && [ "$stale" -eq 0 ]; then
    echo 'cron: ya estaba'
    exit 0
fi

backup="$dir/$(date +%Y-%m-%d_%H%M%S)_${owner}.txt"
if [ -n "$before" ]; then printf '%s\n' "$before" > "$backup"; else : > "$backup"; fi
chmod 600 "$backup"

printf '%s' "$new" | crontab -

after="$(crontab -l)"
after_others=''
while IFS= read -r l || [ -n "$l" ]; do
    [ "$l" = "$want" ] && continue
    after_others+="$l"$'\n'
done <<<"$after"
if [ "$after_others" != "$others" ] || [ "$(grep -cxF -- "$want" <<<"$after")" -ne 1 ]; then
    crontab "$backup"
    echo "cron: verificación falló, restaurado $backup" >&2
    exit 1
fi

# Rotation per office, so one app never deletes another app's backups.
# shellcheck disable=SC2012 # Names are date_owner.txt, without spaces.
ls -1t "$dir"/*_"${owner}".txt | tail -n +31 | xargs -r rm -f
echo "cron: línea asegurada, respaldo $backup"
