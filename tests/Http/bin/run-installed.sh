#!/usr/bin/env bash
# Runs the HTTP checks against the installed module in one route cache mode.
#
# 1. Makes a private work folder (mode 0700) for this run only.
# 2. Builds the instance in this folder with setup.sh, then runs the HTTP suite.
# 3. On exit, also after a failure or a signal, stops the processes whose
#    command line names the work folder, then removes the folder. Other runs
#    and their folders stay as they are.
#
# The exit code is the exit code of the step that failed, 128 + the signal
# number after a signal, or 1 if the cleanup failed.
#
# Usage: tests/Http/bin/run-installed.sh <0|1> [--without-module]
#   0 runs without the route cache, 1 with it. --without-module goes to setup.sh.
#
# Environment:
#   HTTP_TEST_WORK      Parent folder of the work folder (default TMPDIR, else /tmp).
#   HTTP_TEST_PEST_PHP  PHP binary that runs Pest (default php).
#   The other variables of setup.sh. This script sets HTTP_TEST_ROOT,
#   HTTP_TEST_ROUTE_CACHE and HTTP_TEST_FIXTURES.
set -euo pipefail

case "${1:-}" in
    0 | 1) mode=$1 ;;
    *) echo "Usage: run-installed.sh <0|1> [--without-module]" >&2; exit 2 ;;
esac
shift

repo=$(cd "$(dirname "$0")/../../.." && pwd)
pest_php=${HTTP_TEST_PEST_PHP:-php}
root=$(mktemp -d "${HTTP_TEST_WORK:-${TMPDIR:-/tmp}}/bsfm-http.XXXXXX")
root=$(cd "$root" && pwd -P)
chmod 700 "$root"
step_pid=

# The PIDs of the processes whose command line names the work folder.
own_pids() {
    local proc cmdline
    for proc in /proc/[0-9]*; do
        cmdline=$(tr '\0' ' ' 2>/dev/null < "$proc/cmdline") || continue
        if [[ "$cmdline" == *"$root/"* ]]; then
            echo "${proc#/proc/}"
        fi
    done
}

stop_own_processes() {
    local pids
    pids=$(own_pids)
    [ -n "$pids" ] || return 0
    echo "Stopping $(wc -w <<< "$pids") processes of the work folder."
    # shellcheck disable=SC2086 # One PID per word.
    kill -TERM $pids 2>/dev/null || true
    for _ in $(seq 1 50); do
        [ -n "$(own_pids)" ] || return 0
        sleep 0.2
    done
    pids=$(own_pids)
    # shellcheck disable=SC2086
    [ -z "$pids" ] || kill -KILL $pids 2>/dev/null || true
    sleep 0.5
    [ -z "$(own_pids)" ]
}

cleanup() {
    local status=$?
    trap - EXIT INT TERM HUP
    set +e
    if [ -n "$step_pid" ]; then
        kill -TERM "$step_pid" 2>/dev/null
        wait "$step_pid" 2>/dev/null
    fi
    if ! stop_own_processes; then
        echo "Some processes of $root did not stop. The folder stays for inspection." >&2
        exit 1
    fi
    rm -rf -- "$root"
    if [ -e "$root" ]; then
        echo "Cannot remove the work folder $root." >&2
        exit 1
    fi
    echo "Removed the work folder. Exit code: $status."
    exit "$status"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

# Runs one step in the background, so that a signal stops the wait at once.
run_step() {
    "$@" &
    step_pid=$!
    local status=0
    wait "$step_pid" || status=$?
    step_pid=
    return "$status"
}

echo "Work folder: $root"
echo "Route cache mode: $mode"
export HTTP_TEST_ROOT=$root HTTP_TEST_ROUTE_CACHE=$mode HTTP_TEST_FIXTURES=$root/run/fixtures.json
run_step "$repo/tests/Http/bin/setup.sh" "$@"
echo "Pest PHP: $("$pest_php" -r 'echo PHP_VERSION;')"
cd "$repo"
run_step "$pest_php" vendor/bin/pest -c phpunit.http.xml --colors=never
