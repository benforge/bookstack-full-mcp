#!/usr/bin/env bash
# Checks that tests/Http/bin/run-installed.sh gives the failure of the
# installed path to its caller, and that on exit it stops only its own
# services and removes only its own work folder.
#
# It needs the environment of tests/Http/bin/setup.sh: HTTP_TEST_BOOKSTACK,
# DB_DATABASE, DB_USERNAME, DB_PASSWORD and, if necessary, DB_HOST and DB_PORT.
# HTTP_TEST_WORK is the parent of the disposable folders (default TMPDIR, else /tmp).
#
# Usage: bash tests/Integration/run-installed.sh
set -euo pipefail

runner=tests/Http/bin/run-installed.sh
[ -x "$runner" ] || { echo "Missing executable $runner." >&2; exit 1; }

parent=$(mktemp -d "${HTTP_TEST_WORK:-${TMPDIR:-/tmp}}/run-installed-test.XXXXXX")
decoy_folder="$parent/bsfm-http.decoy"
mkdir "$decoy_folder"
echo decoy > "$decoy_folder/file"
# A process of another run. Its command line names its own folder.
php -r 'sleep(600);' -- "$decoy_folder/" &
decoy_pid=$!

finish() {
    kill "$decoy_pid" 2>/dev/null || true
    wait "$decoy_pid" 2>/dev/null || true
    rm -rf -- "$parent"
}
trap finish EXIT

# The PIDs of the processes whose command line names the folder.
pids_of() {
    local proc cmdline
    for proc in /proc/[0-9]*; do
        cmdline=$(tr '\0' ' ' 2>/dev/null < "$proc/cmdline") || continue
        if [[ "$cmdline" == *"$1/"* ]]; then
            echo "${proc#/proc/}"
        fi
    done
}

work_folder() {
    sed -n 's/^Work folder: //p' "$1"
}

check_folder() {
    [[ "$1" == "$parent"/bsfm-http.* ]] || { echo "Unexpected work folder: $1" >&2; exit 1; }
}

check_cleanup() {
    local folder=$1
    check_folder "$folder"
    [ ! -e "$folder" ] || { echo "The work folder is still there: $folder" >&2; exit 1; }
    [ -z "$(pids_of "$folder")" ] || { echo "Processes of $folder are still running." >&2; exit 1; }
    kill -0 "$decoy_pid" || { echo "The process of another run was stopped." >&2; exit 1; }
    [ "$(cat "$decoy_folder/file")" = decoy ] || { echo "The folder of another run was changed." >&2; exit 1; }
}

export HTTP_TEST_WORK=$parent

status=0
"$runner" 2 > "$parent/usage.log" 2>&1 || status=$?
[ "$status" = 2 ] || { echo "Expected exit code 2 for an unknown route cache mode, got $status." >&2; exit 1; }
echo 'Unknown route cache mode refused.'

# Without the module, every HTTP check of the installed path fails.
status=0
"$runner" 0 --without-module > "$parent/failed.log" 2>&1 || status=$?
tail -n 5 "$parent/failed.log"
[ "$status" != 0 ] || { echo 'The run passed without the module.' >&2; exit 1; }
grep -Fx 'Route cache mode: 0' "$parent/failed.log"
grep -F 'module=0 route_cache=0' "$parent/failed.log"
check_cleanup "$(work_folder "$parent/failed.log")"
echo "Failure of the installed path propagated: exit code $status."

# Stop a run while its services answer.
"$runner" 1 > "$parent/stopped.log" 2>&1 &
runner_pid=$!
for _ in $(seq 1 600); do
    if grep -qF 'Instance ready: module=1 route_cache=1' "$parent/stopped.log"; then
        break
    fi
    kill -0 "$runner_pid" 2>/dev/null || break
    sleep 0.5
done
folder=$(work_folder "$parent/stopped.log")
check_folder "$folder"
running=$(pids_of "$folder" | wc -l)
[ "$running" -ge 3 ] || { cat "$parent/stopped.log" >&2; echo "Expected the services of the run, found $running processes." >&2; exit 1; }
kill -TERM "$runner_pid"
status=0
wait "$runner_pid" || status=$?
tail -n 3 "$parent/stopped.log"
[ "$status" = 143 ] || { echo "Expected exit code 143 after SIGTERM, got $status." >&2; exit 1; }
check_cleanup "$folder"
echo "Stopped run cleaned up: $running processes stopped, exit code $status."

echo 'Installed run checks passed.'
